<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    private const EXCHANGE_RATE = 4100;

    /**
     * Create and complete a new POS checkout order.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.options_note' => ['nullable', 'string', 'max:150'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,khqr'],
            'payment_id' => ['nullable', 'integer', 'exists:payments,id'],
            'cash_tendered' => ['required_if:payment_method,cash', 'nullable', 'numeric', 'min:0'],
        ]);

        /** @var User $cashier */
        $cashier = $request->user();

        $order = DB::transaction(function () use ($data, $cashier): Order {
            // 0. Idempotency: if a KHQR payment_id is already linked to an order, return it
            $lockedPayment = null;
            if (! empty($data['payment_id'])) {
                $lockedPayment = Payment::lockForUpdate()->findOrFail((int) $data['payment_id']);
                if ($lockedPayment->order_id !== null) {
                    return Order::findOrFail($lockedPayment->order_id);
                }
                if ($lockedPayment->status !== 'paid') {
                    throw ValidationException::withMessages([
                        'payment_id' => "Payment is not confirmed yet (status: {$lockedPayment->status}).",
                    ]);
                }
            }

            // 1. Serialize checkouts so two cashiers never get the same queue number
            DB::table('customer_display_state')->where('id', 1)->lockForUpdate()->first();

            // 2. Lock all ordered products (sorted by id to avoid deadlocks)
            $quantitiesByProduct = [];
            foreach ($data['items'] as $line) {
                $pid = (int) $line['product_id'];
                $quantitiesByProduct[$pid] = ($quantitiesByProduct[$pid] ?? 0) + (int) $line['quantity'];
            }

            $ids = array_keys($quantitiesByProduct);
            sort($ids);
            $products = Product::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            // 3. Validate existence, is_active, stock (total qty per product,
            //    because "Latte Large" + "Latte Small" share the same stock)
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

            // 4. Price everything from the DB, never trust prices from the client
            $orderItems = [];
            $subtotal = 0.0;
            foreach ($data['items'] as $line) {
                $product = $products->get((int) $line['product_id']);
                if (! $product) {
                    continue;
                }

                $qty = (int) $line['quantity'];
                $unitPrice = (float) $product->price;
                $lineTotal = round($unitPrice * $qty, 2);
                $subtotal += $lineTotal;

                $orderItems[] = [
                    'product_id' => $product->id,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'options_note' => $line['options_note'] ?? null,
                    'line_total' => $lineTotal,
                ];
            }

            $subtotal = round($subtotal, 2);
            $discount = round((float) ($data['discount_amount'] ?? 0), 2);
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount_amount' => 'Discount cannot exceed the subtotal.']);
            }

            $total = round($subtotal - $discount, 2);
            $totalKhr = (int) round($total * self::EXCHANGE_RATE);

            // 5. Payment
            if ($data['payment_method'] === 'cash') {
                $tendered = round((float) $data['cash_tendered'], 2);
                if ($tendered < $total) {
                    throw ValidationException::withMessages(['cash_tendered' => 'Cash given is less than the total.']);
                }
                $change = round($tendered - $total, 2);
            } else {
                if (config('bakong.enabled', false) && ! $lockedPayment) {
                    throw ValidationException::withMessages([
                        'payment_id' => 'A verified Bakong KHQR payment is required when live KHQR mode is enabled.',
                    ]);
                }
                if ($lockedPayment && abs((float) $lockedPayment->amount - $total) > 0.01) {
                    throw ValidationException::withMessages([
                        'payment_id' => 'Verified payment amount does not match the order total.',
                    ]);
                }
                $tendered = null;
                $change = 0.0;
            }

            // 6. Daily queue number (safe because of the lock in step 1)
            $maxQueue = Order::whereDate('created_at', today())->max('queue_number');
            $queue = (is_numeric($maxQueue) ? (int) $maxQueue : 0) + 1;
            $orderNumber = 'ORD-'.now()->format('Ymd').'-'.str_pad((string) $queue, 3, '0', STR_PAD_LEFT);

            // 7. Save order + items
            $order = Order::create([
                'order_number' => $orderNumber,
                'queue_number' => $queue,
                'user_id' => $cashier->id,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'total_amount' => $total,
                'exchange_rate' => self::EXCHANGE_RATE,
                'total_khr' => $totalKhr,
                'payment_method' => $data['payment_method'],
                'cash_tendered' => $tendered,
                'change_due' => $change,
                'status' => 'completed',
            ]);
            $order->items()->createMany($orderItems);

            // 7b. Link verified payment record to this order (idempotent)
            if ($lockedPayment) {
                $lockedPayment->update(['order_id' => $order->id]);
            }

            // 8. Deduct stock
            foreach ($quantitiesByProduct as $pid => $qty) {
                $products->get($pid)?->decrement('stock_qty', $qty);
            }

            // 9. Tell the customer screen the order is paid
            DB::table('customer_display_state')->where('id', 1)->update([
                'status' => 'paid',
                'total_usd' => $total,
                'total_khr' => $totalKhr,
                'queue_number' => $queue,
                'payment_method' => $data['payment_method'],
                'qr_string' => null,
                'bill_number' => null,
                'expires_at' => null,
                'currency' => 'USD',
                'is_sandbox' => false,
                'payment_status' => 'paid',
                'updated_at' => now(),
            ]);

            return $order;
        });

        return response()->json($order->load('user', 'items.product', 'payment'), 201);
    }

    /**
     * List orders with optional date, status, payment method, staff, and search filters.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Order::with('user')->latest();

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->string('from')->toString());
        }

        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->string('to')->toString());
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->string('payment_method')->toString());
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
            $query->where(function ($w) use ($search): void {
                $w->where('order_number', 'like', "%{$search}%");
                if (ctype_digit($search)) {
                    $w->orWhere('queue_number', (int) $search);
                }
            });
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return response()->json($query->paginate($perPage));
    }

    /**
     * Show a single order receipt with staff and item details.
     */
    public function show(Order $order): JsonResponse
    {
        return response()->json($order->load('user', 'items.product', 'payment'));
    }

    /**
     * Void a completed order and restore product stock (Admin only).
     */
    public function void(Order $order): JsonResponse
    {
        return DB::transaction(function () use ($order): JsonResponse {
            // Re-fetch with a lock so two voids cannot run at once
            $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->status === 'voided') {
                return response()->json(['message' => 'Order is already voided.'], 409);
            }

            foreach ($lockedOrder->items()->orderBy('product_id')->get() as $item) {
                Product::whereKey($item->product_id)->increment('stock_qty', $item->quantity);
            }

            $lockedOrder->update(['status' => 'voided']);
            $lockedOrder->payment()->where('status', 'paid')->update(['status' => 'refunded']);

            return response()->json($lockedOrder->load('user', 'items.product', 'payment'));
        });
    }
}
