<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'id',
    'status',
    'cart_json',
    'total_usd',
    'total_khr',
    'queue_number',
    'payment_method',
    'qr_string',
    'bill_number',
    'expires_at',
    'currency',
    'is_sandbox',
    'payment_status',
])]
class CustomerDisplayState extends Model
{
    protected $table = 'customer_display_state';

    public $incrementing = false;

    const CREATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cart_json' => 'array',
            'total_usd' => 'decimal:2',
            'total_khr' => 'integer',
            'queue_number' => 'integer',
            'expires_at' => 'datetime',
            'is_sandbox' => 'boolean',
        ];
    }
}
