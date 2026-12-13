<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $order_id
 * @property int|null $created_by
 * @property string $bill_number
 * @property string $payment_method
 * @property string $provider
 * @property string $currency
 * @property string $amount
 * @property int $amount_khr
 * @property string $qr_string
 * @property string $md5_hash
 * @property string|null $transaction_hash
 * @property string|null $external_ref
 * @property string $status
 * @property Carbon $expires_at
 * @property Carbon|null $paid_at
 * @property array<string, mixed>|null $metadata
 */
#[Fillable([
    'order_id',
    'created_by',
    'bill_number',
    'payment_method',
    'provider',
    'currency',
    'amount',
    'amount_khr',
    'qr_string',
    'md5_hash',
    'transaction_hash',
    'external_ref',
    'status',
    'expires_at',
    'paid_at',
    'metadata',
])]
class Payment extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'amount_khr' => 'integer',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isExpired(): bool
    {
        return $this->status === 'pending' && $this->expires_at->isPast();
    }
}
