<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Generates EMVCo / NBC Bakong KHQR dynamic payloads and verifies
 * transactions against the Bakong Open API (server-side only).
 *
 * Official docs:
 * - https://api-bakong.nbc.gov.kh/document
 * - https://bakong.nbc.gov.kh/en/download/QR%20Payment%20Integration.pdf
 */
class BakongKhqrService
{
    public function isLive(): bool
    {
        return (bool) config('bakong.enabled', false)
            && filled(config('bakong.api_token'));
    }

    public function isSandboxAllowed(): bool
    {
        return ! $this->isLive() && (bool) config('bakong.sandbox_mode', true);
    }

    public function providerName(): string
    {
        return $this->isLive() ? 'bakong' : 'sandbox';
    }

    public function exchangeRate(): int
    {
        return max(1, (int) config('bakong.exchange_rate_khr', 4100));
    }

    public function ttlSeconds(): int
    {
        return max(60, (int) config('bakong.qr_ttl_seconds', 300));
    }

    /**
     * Build a dynamic EMVCo-compliant KHQR payload string.
     */
    public function generateQrString(
        float $amountUsd,
        int $amountKhr,
        string $currency,
        string $billNumber
    ): string {
        $currency = strtoupper($currency) === 'KHR' ? 'KHR' : 'USD';
        $currencyCode = $currency === 'KHR' ? '116' : '840';
        $formattedAmount = $currency === 'KHR'
            ? (string) max(0, $amountKhr)
            : number_format($amountUsd, 2, '.', '');

        $merchantAccountId = substr(trim((string) config('bakong.merchant_account_id', 'roast_till@dev')), 0, 32);
        $merchantName = substr(trim((string) config('bakong.merchant_name', 'Roast & Till Coffee')), 0, 25);
        $merchantCity = substr(trim((string) config('bakong.merchant_city', 'Phnom Penh')), 0, 15);
        $cleanBillNumber = substr(preg_replace('/[^A-Za-z0-9\-_]/', '', $billNumber) ?: $billNumber, 0, 25);

        // Tag 29: Merchant Account Information (Bakong)
        $merchantInfo = $this->tlv('00', $merchantAccountId);

        // Tag 62: Additional Data Field Template
        $additionalData = $this->tlv('01', $cleanBillNumber)
            .$this->tlv('07', 'POS01');

        // Tag 99: Timestamp (milliseconds) used by Bakong KHQR
        $timestampMs = (string) (int) round(microtime(true) * 1000);
        $timestampField = $this->tlv('00', $timestampMs);

        $payloadWithoutCrc =
            $this->tlv('00', '01')              // Payload Format Indicator
            .$this->tlv('01', '12')             // Dynamic QR (Point of Initiation Method)
            .$this->tlv('29', $merchantInfo)    // Merchant Account Information
            .$this->tlv('52', '5999')           // Merchant Category Code
            .$this->tlv('53', $currencyCode)    // Transaction Currency (840=USD, 116=KHR)
            .$this->tlv('54', $formattedAmount) // Transaction Amount
            .$this->tlv('58', 'KH')             // Country Code
            .$this->tlv('59', $merchantName)    // Merchant Name
            .$this->tlv('60', $merchantCity)    // Merchant City
            .$this->tlv('62', $additionalData)  // Additional Data Field
            .$this->tlv('99', $timestampField)  // Creation Timestamp
            .'6304';                            // CRC tag + length placeholder

        $crc = $this->crc16Ccitt($payloadWithoutCrc);

        return $payloadWithoutCrc.$crc;
    }

    /**
     * Check transaction status against the Bakong Open API by MD5 hash.
     *
     * @return array{
     *   status: 'pending'|'paid'|'failed',
     *   transaction_hash?: string|null,
     *   external_ref?: string|null,
     *   from_account_id?: string|null,
     *   to_account_id?: string|null,
     *   raw?: array<string, mixed>,
     *   message?: string
     * }
     */
    public function verifyWithBakong(Payment $payment): array
    {
        if (! $this->isLive()) {
            return [
                'status' => 'pending',
                'message' => 'Bakong live API credentials are not configured (sandbox mode).',
            ];
        }

        $baseUrl = rtrim((string) config('bakong.api_base_url', 'https://api-bakong.nbc.gov.kh/v1'), '/');
        $token = (string) config('bakong.api_token');

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(10)
            ->post("{$baseUrl}/check_transaction_by_md5", [
                'md5' => $payment->md5_hash,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Bakong verification API returned HTTP '.$response->status().'.');
        }

        /** @var array<string, mixed> $body */
        $body = $response->json() ?? [];
        $responseCode = $body['responseCode'] ?? null;

        // Bakong returns responseCode 0 with `data` when paid, 1 when not found yet
        if ($responseCode !== 0 || ! is_array($body['data'] ?? null)) {
            return [
                'status' => 'pending',
                'raw' => $body,
                'message' => is_string($body['responseMessage'] ?? null)
                    ? $body['responseMessage']
                    : 'Payment not yet confirmed by Bakong.',
            ];
        }

        /** @var array<string, mixed> $tx */
        $tx = $body['data'];

        // Validate currency
        $expectedCurrency = strtoupper($payment->currency);
        $actualCurrency = strtoupper((string) ($tx['currency'] ?? $expectedCurrency));
        if ($actualCurrency !== $expectedCurrency) {
            return [
                'status' => 'failed',
                'raw' => $body,
                'message' => "Currency mismatch: expected {$expectedCurrency}, got {$actualCurrency}.",
            ];
        }

        // Validate amount
        $expectedAmount = $expectedCurrency === 'KHR'
            ? (float) $payment->amount_khr
            : (float) $payment->amount;
        $actualAmount = (float) ($tx['amount'] ?? 0);
        if (abs($actualAmount - $expectedAmount) > 0.01) {
            return [
                'status' => 'failed',
                'raw' => $body,
                'message' => "Amount mismatch: expected {$expectedAmount}, got {$actualAmount}.",
            ];
        }

        // Validate merchant account when present
        $expectedMerchant = trim((string) config('bakong.merchant_account_id', ''));
        $actualMerchant = trim((string) ($tx['toAccountId'] ?? ''));
        if ($expectedMerchant !== '' && $actualMerchant !== '' && strcasecmp($expectedMerchant, $actualMerchant) !== 0) {
            return [
                'status' => 'failed',
                'raw' => $body,
                'message' => 'Recipient Bakong account does not match merchant configuration.',
            ];
        }

        return [
            'status' => 'paid',
            'transaction_hash' => isset($tx['hash']) ? (string) $tx['hash'] : null,
            'external_ref' => isset($tx['externalRef']) ? (string) $tx['externalRef'] : null,
            'from_account_id' => isset($tx['fromAccountId']) ? (string) $tx['fromAccountId'] : null,
            'to_account_id' => $actualMerchant !== '' ? $actualMerchant : null,
            'raw' => $body,
        ];
    }

    private function tlv(string $tag, string $value): string
    {
        $length = str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT);

        return $tag.$length.$value;
    }

    /**
     * Compute CRC-16/CCITT-FALSE (poly 0x1021, init 0xFFFF).
     */
    private function crc16Ccitt(string $data): string
    {
        $crc = 0xFFFF;
        $length = strlen($data);

        for ($i = 0; $i < $length; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                if (($crc & 0x8000) !== 0) {
                    $crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
                } else {
                    $crc = ($crc << 1) & 0xFFFF;
                }
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }
}
