<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CustomerDisplayState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerDisplayController extends Controller
{
    private const EXCHANGE_RATE = 4100;

    /**
     * Get the current customer display state (public polling endpoint).
     */
    public function show(): JsonResponse
    {
        $state = CustomerDisplayState::find(1);

        if (! $state) {
            return response()->json($this->idleState());
        }

        return response()->json($this->format($state));
    }

    /**
     * Push the live cart and payment status to the customer display.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            // 'paid' is not allowed here: only checkout (POST /orders) sets it
            'status' => ['required', 'in:idle,ordering,awaiting_payment'],
            'cart_json' => ['nullable', 'array'],
            'cart_json.*.product_id' => ['required', 'integer'],
            'cart_json.*.name' => ['required', 'string', 'max:150'],
            'cart_json.*.quantity' => ['required', 'integer', 'min:1'],
            'cart_json.*.unit_price' => ['required', 'numeric', 'min:0'],
            'cart_json.*.options_note' => ['nullable', 'string', 'max:150'],
            'cart_json.*.image_url' => ['nullable', 'string', 'max:500'],
            'total_usd' => ['required', 'numeric', 'min:0'],
        ]);

        $totalUsd = round((float) $data['total_usd'], 2);

        DB::table('customer_display_state')->updateOrInsert(
            ['id' => 1],
            [
                'status' => $data['status'],
                'cart_json' => json_encode($data['cart_json'] ?? []),
                'total_usd' => $totalUsd,
                'total_khr' => (int) round($totalUsd * self::EXCHANGE_RATE),
                'queue_number' => null,
                'updated_at' => now(),
            ]
        );

        return $this->show();
    }

    /**
     * Reset the customer display back to idle for the next customer.
     */
    public function reset(): JsonResponse
    {
        DB::table('customer_display_state')->updateOrInsert(
            ['id' => 1],
            [
                'status' => 'idle',
                'cart_json' => null,
                'total_usd' => 0,
                'total_khr' => 0,
                'queue_number' => null,
                'updated_at' => now(),
            ]
        );

        return $this->show();
    }

    /**
     * Format a customer display record into the display response payload.
     *
     * @return array<string, mixed>
     */
    private function format(CustomerDisplayState $state): array
    {
        return [
            'status' => $state->status,
            'cart_json' => $state->cart_json ?? [],
            'total_usd' => (float) $state->total_usd,
            'total_khr' => (int) $state->total_khr,
            'queue_number' => $state->queue_number,
            'updated_at' => $state->updated_at,
        ];
    }

    /**
     * Default idle payload when no display row exists yet.
     *
     * @return array<string, mixed>
     */
    private function idleState(): array
    {
        return [
            'status' => 'idle',
            'cart_json' => [],
            'total_usd' => 0,
            'total_khr' => 0,
            'queue_number' => null,
            'updated_at' => null,
        ];
    }
}
