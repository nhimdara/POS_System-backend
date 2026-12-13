<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\BakongKhqrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaymentController extends Controller
{
    public function __construct(private readonly BakongKhqrService $bakong) {}

    /**
     * Return safe (non-secret) KHQR configuration metadata for the POS UI.
     */
    public function config(): JsonResponse
    {
        return response()->json([
            'provider' => $this->bakong->providerName(),
            'live' => $this->bakong->isLive(),
            'sandbox_mode' => $this->bakong->isSandboxAllowed(),
            'merchant_name' => (string) config('bakong.merchant_name', 'Roast & Till Coffee'),
            'merchant_city' => (string) config('bakong.merchant_city', 'Phnom Penh'),
            'default_currency' => strtoupper((string) config('bakong.default_currency', 'USD')),
            'exchange_rate_khr' => $this->bakong->exchangeRate(),
            'qr_ttl_seconds' => $this->bakong->ttlSeconds(),
        ]);
    }

    /**
     * Create a dynamic KHQR payment session calculated strictly from DB prices.
     */
    public function storeKhqr(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'in:USD,KHR,usd,khr'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $currency = strtoupper((string) ($data['currency'] ?? config('bakong.default_currency', 'USD')));

        $quantitiesByProduct = [];
        foreach ($data['items'] as $line) {
            $pid = (int) $line['product_id'];
            $quantitiesByProduct[$pid] = ($quantitiesByProduct[$pid] ?? 0) + (int) $line['quantity'];
        }

        $products = Product::whereIn('id', array_keys($quantitiesByProduct))->get()->keyBy('id');

        foreach ($quantitiesByProduct as $pid => $qty) {
            $product = $products->get($pid);
            if (! $product || ! $product->is_active) {
                throw ValidationException::withMessages(['items' => "Product #{$pid} is not available."]);
            }
            if ($product->stock_qty < $qty) {
                throw ValidationException::withMessages([
                    'items' => "Not enough stock for {$product->name} (available: {$product->stock_qty}).",
                ]);
            }
        }

        $subtotal = 0.0;
        foreach ($data['items'] as $line) {
            $product = $products->get((int) $line['product_id']);
            if (! $product) {
                continue;
            }
            $subtotal += round(((float) $product->price) * ((int) $line['quantity']), 2);
        }

        $subtotal = round($subtotal, 2);
        $discount = round((float) ($data['discount_amount'] ?? 0), 2);
        if ($discount > $subtotal) {
            throw ValidationException::withMessages(['discount_amount' => 'Discount cannot exceed the subtotal.']);
        }

        $totalUsd = round($subtotal - $discount, 2);
        if ($totalUsd <= 0) {
            throw ValidationException::withMessages(['items' => 'KHQR payment amount must be greater than zero.']);
        }

        $totalKhr = (int) round($totalUsd * $this->bakong->exchangeRate());
        $billNumber = 'RT-'.now()->format('YmdHis').'-'.strtoupper(Str::random(5));

        $qrString = $this->bakong->generateQrString($totalUsd, $totalKhr, $currency, $billNumber);
        $md5Hash = md5($qrString);

        $payment = Payment::create([
            'order_id' => null,
            'created_by' => $user->id,
            'bill_number' => $billNumber,
            'payment_method' => 'khqr',
            'provider' => $this->bakong->providerName(),
            'currency' => $currency,
            'amount' => $totalUsd,
            'amount_khr' => $totalKhr,
            'qr_string' => $qrString,
            'md5_hash' => $md5Hash,
            'status' => 'pending',
            'expires_at' => now()->addSeconds($this->bakong->ttlSeconds()),
            'metadata' => [
                'merchant_name' => (string) config('bakong.merchant_name', 'Roast & Till Coffee'),
                'merchant_city' => (string) config('bakong.merchant_city', 'Phnom Penh'),
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
            ],
        ]);

        return response()->json($this->format($payment), 201);
    }

    /**
     * Show a payment session and expire it automatically if past expires_at.
     */
    public function show(Payment $payment): JsonResponse
    {
        if ($payment->isExpired()) {
            $payment->update(['status' => 'expired']);
        }

        return response()->json($this->format($payment->fresh() ?? $payment));
    }

    /**
     * Verify payment status against Bakong Open API (server-side, idempotent).
     */
    public function checkStatus(Payment $payment): JsonResponse
    {
        $locked = DB::transaction(function () use ($payment): array {
            $current = Payment::lockForUpdate()->findOrFail($payment->id);

            if ($current->status === 'paid') {
                return ['payment' => $current, 'already_paid' => true, 'message' => 'Payment already verified.'];
            }

            if (in_array($current->status, ['cancelled', 'refunded', 'failed'], true)) {
                return ['payment' => $current, 'already_paid' => false, 'message' => "Payment is {$current->status}."];
            }

            if ($current->isExpired()) {
                $current->update(['status' => 'expired']);

                return ['payment' => $current, 'already_paid' => false, 'message' => 'Payment QR has expired.'];
            }

            return ['payment' => $current, 'needs_verify' => true];
        });

        if (! ($locked['needs_verify'] ?? false)) {
            return response()->json(array_merge(
                $this->format($locked['payment']),
                ['message' => $locked['message'] ?? null]
            ));
        }

        /** @var Payment $current */
        $current = $locked['payment'];

        if (! $this->bakong->isLive()) {
            return response()->json(array_merge(
                $this->format($current),
                [
                    'message' => $this->bakong->isSandboxAllowed()
                        ? 'Awaiting confirmation. Live Bakong credentials are not configured — use Sandbox Test Mode to simulate.'
                        : 'Live Bakong API credentials are not configured.',
                ]
            ));
        }

        try {
            $result = $this->bakong->verifyWithBakong($current);
        } catch (Throwable $e) {
            return response()->json(array_merge(
                $this->format($current),
                ['message' => 'Could not reach Bakong verification service. Please retry.']
            ), 502);
        }

        if ($result['status'] === 'paid') {
            $updated = DB::transaction(function () use ($current, $result): Payment {
                $fresh = Payment::lockForUpdate()->findOrFail($current->id);
                if ($fresh->status === 'paid') {
                    return $fresh;
                }

                $metadata = is_array($fresh->metadata) ? $fresh->metadata : [];
                $metadata['bakong_verification'] = [
                    'from_account_id' => $result['from_account_id'] ?? null,
                    'to_account_id' => $result['to_account_id'] ?? null,
                    'verified_at' => now()->toIso8601String(),
                ];

                $fresh->update([
                    'status' => 'paid',
                    'transaction_hash' => $result['transaction_hash'] ?? ('BAKONG-'.$fresh->md5_hash),
                    'external_ref' => $result['external_ref'] ?? $fresh->bill_number,
                    'paid_at' => now(),
                    'metadata' => $metadata,
                ]);

                return $fresh;
            });

            return response()->json(array_merge(
                $this->format($updated),
                ['message' => 'Payment verified with Bakong.']
            ));
        }

        if ($result['status'] === 'failed') {
            $current->update([
                'status' => 'failed',
                'metadata' => array_merge(
                    is_array($current->metadata) ? $current->metadata : [],
                    ['failure_reason' => $result['message'] ?? 'Verification mismatch.']
                ),
            ]);

            return response()->json(array_merge(
                $this->format($current),
                ['message' => $result['message'] ?? 'Payment verification failed.']
            ), 422);
        }

        return response()->json(array_merge(
            $this->format($current),
            ['message' => $result['message'] ?? 'Waiting for customer payment.']
        ));
    }

    /**
     * Cancel a pending KHQR payment session.
     */
    public function cancel(Payment $payment): JsonResponse
    {
        $updated = DB::transaction(function () use ($payment): Payment {
            $current = Payment::lockForUpdate()->findOrFail($payment->id);

            if (in_array($current->status, ['pending', 'processing'], true)) {
                $current->update(['status' => 'cancelled']);
            }

            return $current;
        });

        return response()->json($this->format($updated));
    }

    /**
     * Explicitly simulate a paid confirmation ONLY when live Bakong is disabled
     * and BAKONG_SANDBOX_MODE=true. Blocked with 403 in live production mode.
     */
    public function sandboxConfirm(Payment $payment): JsonResponse
    {
        if (! $this->bakong->isSandboxAllowed()) {
            return response()->json([
                'message' => 'Sandbox payment confirmation is disabled in live mode.',
            ], 403);
        }

        $updated = DB::transaction(function () use ($payment): Payment {
            $current = Payment::lockForUpdate()->findOrFail($payment->id);

            if ($current->status === 'paid') {
                return $current;
            }

            if ($current->isExpired()) {
                $current->update(['status' => 'expired']);

                return $current;
            }

            if ($current->status !== 'pending') {
                return $current;
            }

            $metadata = is_array($current->metadata) ? $current->metadata : [];
            $metadata['sandbox_simulated'] = true;
            $metadata['simulated_at'] = now()->toIso8601String();

            $current->update([
                'status' => 'paid',
                'provider' => 'sandbox',
                'transaction_hash' => 'SBX-'.strtoupper(Str::random(20)),
                'external_ref' => 'SIM-'.$current->bill_number,
                'paid_at' => now(),
                'metadata' => $metadata,
            ]);

            return $current;
        });

        if ($updated->status === 'expired') {
            return response()->json(array_merge(
                $this->format($updated),
                ['message' => 'Payment QR has expired. Generate a new QR code.']
            ), 409);
        }

        return response()->json(array_merge(
            $this->format($updated),
            ['message' => 'Sandbox payment simulated (NOT a real Bakong transaction).']
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function format(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'order_id' => $payment->order_id,
            'bill_number' => $payment->bill_number,
            'payment_method' => $payment->payment_method,
            'provider' => $payment->provider,
            'is_sandbox' => $payment->provider !== 'bakong',
            'currency' => $payment->currency,
            'amount' => (float) $payment->amount,
            'amount_khr' => (int) $payment->amount_khr,
            'qr_string' => $payment->qr_string,
            'md5_hash' => $payment->md5_hash,
            'transaction_hash' => $payment->transaction_hash,
            'external_ref' => $payment->external_ref,
            'status' => $payment->status,
            'expires_at' => $payment->expires_at->toIso8601String(),
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'merchant_name' => (string) ($payment->metadata['merchant_name'] ?? config('bakong.merchant_name', 'Roast & Till Coffee')),
            'merchant_city' => (string) ($payment->metadata['merchant_city'] ?? config('bakong.merchant_city', 'Phnom Penh')),
        ];
    }
}
