<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('allows public polling of the customer display state with idle fallback', function () {
    $this->getJson('/api/v1/customer-display')
        ->assertOk()
        ->assertJsonPath('status', 'idle')
        ->assertJsonPath('cart_json', [])
        ->assertJsonPath('total_usd', 0)
        ->assertJsonPath('total_khr', 0);
});

it('requires authentication to update or reset the customer display', function () {
    $this->putJson('/api/v1/customer-display', [])->assertUnauthorized();
    $this->postJson('/api/v1/customer-display/reset')->assertUnauthorized();
});

it('updates and resets the customer display state and rejects paid status directly', function () {
    Sanctum::actingAs(User::factory()->cashier()->create());

    $this->putJson('/api/v1/customer-display', [
        'status' => 'paid',
        'total_usd' => 5.00,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);

    $this->putJson('/api/v1/customer-display', [
        'status' => 'ordering',
        'cart_json' => [
            [
                'product_id' => 1,
                'name' => 'Iced Latte',
                'quantity' => 2,
                'unit_price' => 3.25,
                'options_note' => '50% Sugar',
            ],
        ],
        'total_usd' => 6.50,
    ])->assertOk()
        ->assertJsonPath('status', 'ordering')
        ->assertJsonPath('total_usd', 6.5)
        ->assertJsonPath('total_khr', 26650)
        ->assertJsonCount(1, 'cart_json');

    $this->postJson('/api/v1/customer-display/reset')
        ->assertOk()
        ->assertJsonPath('status', 'idle')
        ->assertJsonPath('cart_json', [])
        ->assertJsonPath('total_khr', 0);
});

it('stores and returns KHQR payment details on the customer display and clears them on reset', function () {
    Sanctum::actingAs(User::factory()->cashier()->create());

    $qrString = '00020101021229370016bakong@dev0103USD54046.506304ABCD';
    $expiresAt = now()->addMinutes(5)->toIso8601String();

    $this->putJson('/api/v1/customer-display', [
        'status' => 'awaiting_payment',
        'cart_json' => [
            [
                'product_id' => 1,
                'name' => 'Iced Latte',
                'quantity' => 2,
                'unit_price' => 3.25,
            ],
        ],
        'total_usd' => 6.50,
        'payment_method' => 'khqr',
        'qr_string' => $qrString,
        'bill_number' => 'RT-TEST-001',
        'expires_at' => $expiresAt,
        'currency' => 'USD',
        'is_sandbox' => true,
        'payment_status' => 'pending',
    ])->assertOk()
        ->assertJsonPath('status', 'awaiting_payment')
        ->assertJsonPath('payment_method', 'khqr')
        ->assertJsonPath('qr_string', $qrString)
        ->assertJsonPath('bill_number', 'RT-TEST-001')
        ->assertJsonPath('currency', 'USD')
        ->assertJsonPath('is_sandbox', true)
        ->assertJsonPath('payment_status', 'pending');

    $this->getJson('/api/v1/customer-display')
        ->assertOk()
        ->assertJsonPath('qr_string', $qrString)
        ->assertJsonPath('payment_method', 'khqr');

    $this->postJson('/api/v1/customer-display/reset')
        ->assertOk()
        ->assertJsonPath('qr_string', null)
        ->assertJsonPath('payment_method', null)
        ->assertJsonPath('bill_number', null)
        ->assertJsonPath('is_sandbox', false)
        ->assertJsonPath('payment_status', null);
});
