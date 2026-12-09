<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessGroup;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PosCartController extends Controller
{
    private function resolveActiveBusiness(Request $request): ?Business
    {
        $activeBiz = $request->attributes->get('current_business');
        if ($activeBiz instanceof Business) {
            return $activeBiz;
        }

        $user = $request->user();
        if (!$user) {
            return null;
        }

        $ownedGroupIds = BusinessGroup::where('owner_id', $user->id)
            ->where('status', 'active')
            ->pluck('id');

        return Business::where(function ($q) use ($user, $ownedGroupIds) {
            $q->where('owner_id', $user->id);
            if ($ownedGroupIds->isNotEmpty()) {
                $q->orWhereIn('business_group_id', $ownedGroupIds);
            }
        })->where('status', 'active')->orderBy('id', 'asc')->first();
    }

    private function generateOrderNo(Business $business): string
    {
        $prefix = str_pad((string) ($business->id % 1000), 3, '0', STR_PAD_LEFT) . '-' . now()->format('my');
        $count = PosOrder::where('business_id', $business->id)
            ->where('order_no', 'like', $prefix . '-%')
            ->count() + 1;

        return $prefix . '-' . str_pad((string) $count, 2, '0', STR_PAD_LEFT);
    }

    private function getProcessCounts(int $businessId): array
    {
        $rows = PosOrder::where('business_id', $businessId)
            ->where('is_deleted', false)
            ->whereIn('status', ['cart', 'pending', 'in_progress', 'completed'])
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'pending' => (int) (($rows['pending'] ?? 0) + ($rows['cart'] ?? 0)),
            'in_progress' => (int) ($rows['in_progress'] ?? 0),
            'completed' => (int) ($rows['completed'] ?? 0),
        ];
    }

    private function getActiveCart(Business $business, $user): ?PosOrder
    {
        return PosOrder::with('items')
            ->where('business_id', $business->id)
            ->where('status', 'cart')
            ->where('is_deleted', false)
            ->when($user?->id, fn ($q) => $q->where('created_by', $user->id))
            ->orderBy('updated_at', 'desc')
            ->first();
    }

    private function recalculateOrderTotals(PosOrder $order): PosOrder
    {
        $items = $order->items()->get();
        $subtotal = 0.0;
        $discount = 0.0;

        foreach ($items as $item) {
            $gross = round((float) $item->unit_price * (int) $item->qty, 2);
            $itemDiscount = round((float) $item->discount_amount, 2);
            $lineTotal = max(0.0, round($gross - $itemDiscount, 2));
            if ((float) $item->line_total !== $lineTotal) {
                $item->line_total = $lineTotal;
                $item->save();
            }
            $subtotal += $gross;
            $discount += $itemDiscount;
        }

        $netAfterItemDisc = max(0.0, round($subtotal - $discount, 2));
        $orderDiscount = min($netAfterItemDisc, max(0.0, round((float) ($order->order_discount_amount ?? 0), 2)));
        $total = max(0.0, round($netAfterItemDisc - $orderDiscount + (float) $order->tax_amount, 2));
        $order->subtotal = round($subtotal, 2);
        $order->discount_amount = round($discount, 2);
        $order->order_discount_amount = round($orderDiscount, 2);
        $order->total_amount = $total;
        $order->balance_amount = max(0.0, round($total - (float) $order->paid_amount, 2));
        $order->change_amount = max(0.0, round((float) $order->paid_amount - $total, 2));
        $order->save();

        return $order->fresh(['items']);
    }

    private function shouldAffectStock(string $transactionType): bool
    {
        return in_array($transactionType, ['sale', 'replace'], true);
    }

    /**
     * Adjust product stock_quantity by $delta (negative = deduct, positive = restore).
     * Returns null on success or an error string when stock is insufficient.
     */
    private function adjustProductStock(?string $productId, ?string $variationId, int $delta, string $transactionType = 'sale'): ?string
    {
        if ($delta === 0 || !$this->shouldAffectStock($transactionType)) {
            return null;
        }

        $targetId = $variationId ?: $productId;
        if (!$targetId) {
            return null;
        }

        $product = Product::where('id', $targetId)
            ->where('is_deleted', false)
            ->lockForUpdate()
            ->first();

        if (!$product) {
            return null;
        }

        $isManaged = $product->apply_stock_strictly === null ? true : (bool) $product->apply_stock_strictly;
        if (!$isManaged) {
            return null;
        }

        $currentStock = (int) ($product->stock_quantity ?? 0);
        if ($delta < 0) {
            $needed = abs($delta);
            if ($currentStock < $needed) {
                return $currentStock <= 0
                    ? 'Product is out of stock.'
                    : "Only {$currentStock} pcs available in stock.";
            }
        }

        $nextStock = max(0, $currentStock + $delta);
        $product->stock_quantity = $nextStock;
        $product->product_status_stock = $nextStock > 0;
        $product->save();

        return null;
    }

    private function cartPayload(Business $business, ?PosOrder $cart): array
    {
        return [
            'cart' => $cart,
            'counts' => $this->getProcessCounts($business->id),
        ];
    }

    public function getCart(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $user = $request->user();

        if ($request->boolean('park_on_load')) {
            $openCarts = PosOrder::where('business_id', $business->id)
                ->where('status', 'cart')
                ->where('is_deleted', false)
                ->when($user?->id, fn ($q) => $q->where('created_by', $user->id))
                ->get();

            foreach ($openCarts as $openCart) {
                $openCart->status = 'pending';
                $openCart->save();
            }

            return response()->json([
                'status' => true,
                'data' => $this->cartPayload($business, null),
            ]);
        }

        $cart = $this->getActiveCart($business, $user);

        return response()->json([
            'status' => true,
            'data' => $this->cartPayload($business, $cart),
        ]);
    }

    public function createOrder(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $user = $request->user();
        $cart = $this->getActiveCart($business, $user);

        if (!$cart) {
            $cart = PosOrder::create([
                'business_id' => $business->id,
                'order_no' => $this->generateOrderNo($business),
                'status' => 'cart',
                'transaction_type' => $request->input('transaction_type', 'sale'),
                'created_by' => $user?->id,
                'created_by_name' => $user?->name ?? 'Staff',
            ]);
            $cart = $cart->fresh(['items']);
        }

        return response()->json([
            'status' => true,
            'message' => 'New order created.',
            'data' => $this->cartPayload($business, $cart),
        ]);
    }

    public function addItem(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'product_id' => 'required|uuid',
            'variation_id' => 'nullable|uuid',
            'qty' => 'nullable|integer|min:1|max:9999',
            'transaction_type' => 'nullable|string|in:sale,return,replace,trade',
            'unit_price' => 'nullable|numeric|min:0',
            'product_name' => 'nullable|string|max:500',
            'sku' => 'nullable|string|max:150',
            'vat_status' => 'nullable|string|max:100',
            'imei_serial_no' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = $request->user();
        $qty = (int) ($request->input('qty', 1));
        $txType = $request->input('transaction_type', 'sale');
        $product = Product::where('id', $request->input('product_id'))
            ->where('is_deleted', false)
            ->first();

        $unitPrice = $request->filled('unit_price')
            ? (float) $request->input('unit_price')
            : (float) (($product?->sale_price > 0 ? $product->sale_price : $product?->regular_price) ?? 0);

        $productName = $product?->title ?? $request->input('product_name', 'Untitled Product');
        $sku = $product?->product_sku ?? $request->input('sku');
        $vatStatus = $request->input('vat_status', 'VAT Exempt');
        $imei = $request->input('imei_serial_no');

        $variationId = $request->input('variation_id');
        $imei = trim((string) ($request->input('imei_serial_no') ?? '')) ?: null;

        if ($imei !== null) {
            $alreadyInCart = PosOrderItem::query()
                ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
                ->where('pos_orders.business_id', $business->id)
                ->where('pos_orders.is_deleted', false)
                ->whereIn('pos_orders.status', ['cart', 'pending', 'in_progress'])
                ->where('pos_order_items.imei_serial_no', $imei)
                ->select(
                    'pos_orders.id as order_id',
                    'pos_orders.order_no',
                    'pos_orders.status as order_status',
                    'pos_order_items.product_name',
                    'pos_order_items.imei_serial_no'
                )
                ->first();

            if ($alreadyInCart) {
                return response()->json([
                    'status' => false,
                    'code' => 'SERIALIZED_ALREADY_IN_CART',
                    'message' => "Product {$imei} is already added in cart.",
                    'existing_item' => $alreadyInCart,
                ], 409);
            }
        }

        $result = DB::transaction(function () use ($business, $user, $request, $qty, $txType, $unitPrice, $productName, $sku, $vatStatus, $imei, $variationId) {
            $stockError = $this->adjustProductStock($request->input('product_id'), $variationId, -$qty, $txType);
            if ($stockError !== null) {
                return ['error' => $stockError];
            }

            $cart = $this->getActiveCart($business, $user);

            if (!$cart) {
                $cart = PosOrder::create([
                    'business_id' => $business->id,
                    'order_no' => $this->generateOrderNo($business),
                    'status' => 'cart',
                    'transaction_type' => $txType,
                    'created_by' => $user?->id,
                    'created_by_name' => $user?->name ?? 'Staff',
                ]);
            }

            $disallowDuplicate = (bool) ($business->disallow_pos_duplicate_cart ?? false);
            $existing = null;

            if ($disallowDuplicate && !$imei) {
                $existingQuery = PosOrderItem::where('pos_order_id', $cart->id)
                    ->where('product_id', $request->input('product_id'))
                    ->where('transaction_type', $txType);

                if ($variationId) {
                    $existingQuery->where('variation_id', $variationId);
                } else {
                    $existingQuery->whereNull('variation_id');
                }

                $existing = $existingQuery->whereNull('imei_serial_no')->first();
            }

            if ($existing) {
                $newQty = $existing->qty + $qty;
                $existing->qty = $newQty;
                $existing->line_total = max(0.0, round(($existing->unit_price * $newQty) - $existing->discount_amount, 2));
                $existing->save();
            } else {
                PosOrderItem::create([
                    'pos_order_id' => $cart->id,
                    'product_id' => $request->input('product_id'),
                    'variation_id' => $variationId,
                    'transaction_type' => $txType,
                    'product_name' => $productName,
                    'sku' => $sku,
                    'vat_status' => $vatStatus,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_amount' => 0.00,
                    'discount_type' => 'fixed',
                    'line_total' => round($unitPrice * $qty, 2),
                    'imei_serial_no' => $imei,
                ]);
            }

            return ['cart' => $this->recalculateOrderTotals($cart)];
        });

        if (isset($result['error'])) {
            return response()->json([
                'status' => false,
                'message' => $result['error'],
            ], 422);
        }

        return response()->json([
            'status' => true,
            'message' => 'Item added to cart.',
            'data' => $this->cartPayload($business, $result['cart']),
        ]);
    }

    public function updateItem(Request $request, string $itemId)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'qty' => 'nullable|integer|min:0|max:9999',
            'unit_price' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|string|in:fixed,percent',
            'line_total' => 'nullable|numeric|min:0',
            'imei_serial_no' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $cart = $this->getActiveCart($business, $request->user());
        if (!$cart) {
            return response()->json(['status' => false, 'message' => 'Active cart not found.'], 404);
        }

        $item = PosOrderItem::where('id', $itemId)
            ->where('pos_order_id', $cart->id)
            ->first();

        if (!$item) {
            return response()->json(['status' => false, 'message' => 'Cart item not found.'], 404);
        }

        $result = DB::transaction(function () use ($request, $cart, $item) {
            if ($request->has('qty')) {
                $newQty = (int) $request->input('qty');
                $oldQty = (int) $item->qty;
                $stockDelta = $oldQty - $newQty; // positive restores stock, negative deducts stock
                $stockError = $this->adjustProductStock(
                    $item->product_id,
                    $item->variation_id,
                    $stockDelta,
                    $item->transaction_type ?? 'sale'
                );
                if ($stockError !== null) {
                    return ['error' => $stockError];
                }
            }

            if ($request->has('qty') && (int) $request->input('qty') <= 0) {
                $item->delete();
            } else {
                $qtyChanged = $request->has('qty') && (int) $request->input('qty') !== (int) $item->qty;
                $priceChanged = $request->has('unit_price') && (float) $request->input('unit_price') !== (float) $item->unit_price;

                if ($request->has('qty')) {
                    $item->qty = (int) $request->input('qty');
                }
                if ($request->has('unit_price')) {
                    $item->unit_price = (float) $request->input('unit_price');
                }
                if (($qtyChanged || $priceChanged) && !$request->has('discount_amount') && !$request->has('line_total')) {
                    $item->discount_amount = 0.00;
                    $item->discount_type = 'fixed';
                }
                if ($request->has('discount_amount')) {
                    $item->discount_amount = (float) $request->input('discount_amount');
                }
                if ($request->has('discount_type')) {
                    $item->discount_type = $request->input('discount_type');
                }
                if ($request->has('imei_serial_no')) {
                    $item->imei_serial_no = $request->input('imei_serial_no');
                }
                if ($request->has('notes')) {
                    $item->notes = $request->input('notes');
                }
                if ($request->has('line_total')) {
                    $newTotal = max(0.0, round((float) $request->input('line_total'), 2));
                    $qty = max(1, (int) $item->qty);
                    $gross = round((float) $item->unit_price * $qty, 2);
                    if ($newTotal <= $gross) {
                        $item->discount_amount = round($gross - $newTotal, 2);
                    } else {
                        $item->unit_price = round($newTotal / $qty, 2);
                        $item->discount_amount = 0.00;
                    }
                    $item->discount_type = 'fixed';
                    $item->line_total = $newTotal;
                } else {
                    $item->line_total = max(0.0, round(($item->unit_price * $item->qty) - $item->discount_amount, 2));
                }
                $item->save();
            }

            return ['cart' => $this->recalculateOrderTotals($cart)];
        });

        if (isset($result['error'])) {
            return response()->json(['status' => false, 'message' => $result['error']], 422);
        }

        return response()->json([
            'status' => true,
            'data' => $this->cartPayload($business, $result['cart']),
        ]);
    }

    public function removeItem(Request $request, string $itemId)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $cart = $this->getActiveCart($business, $request->user());
        if (!$cart) {
            return response()->json(['status' => false, 'message' => 'Active cart not found.'], 404);
        }

        $cart = DB::transaction(function () use ($cart, $itemId) {
            $item = PosOrderItem::where('id', $itemId)
                ->where('pos_order_id', $cart->id)
                ->first();

            if ($item) {
                $this->adjustProductStock(
                    $item->product_id,
                    $item->variation_id,
                    (int) $item->qty,
                    $item->transaction_type ?? 'sale'
                );
                $item->delete();
            }

            return $this->recalculateOrderTotals($cart);
        });

        return response()->json([
            'status' => true,
            'data' => $this->cartPayload($business, $cart),
        ]);
    }

    public function clearCart(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $cart = $this->getActiveCart($business, $request->user());
        if ($cart) {
            DB::transaction(function () use ($cart) {
                foreach ($cart->items as $item) {
                    $this->adjustProductStock(
                        $item->product_id,
                        $item->variation_id,
                        (int) $item->qty,
                        $item->transaction_type ?? 'sale'
                    );
                }
                PosOrderItem::where('pos_order_id', $cart->id)->delete();
                $cart->is_deleted = true;
                $cart->save();
            });
        }

        return response()->json([
            'status' => true,
            'message' => 'Cart cleared.',
            'data' => $this->cartPayload($business, null),
        ]);
    }

    public function saveStatus(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|string|in:pending,in_progress,completed',
            'notes' => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $cart = $this->getActiveCart($business, $request->user());
        if (!$cart || $cart->items->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'Please add at least one item to cart first.'], 422);
        }

        $targetStatus = $request->input('status');
        $cart->status = $targetStatus;
        if ($request->filled('notes')) {
            $cart->notes = $request->input('notes');
        }
        if ($targetStatus === 'completed') {
            $cart->completed_at = now();
        }
        $cart->save();

        return response()->json([
            'status' => true,
            'message' => 'Order saved as ' . str_replace('_', '-', $targetStatus) . '.',
            'data' => $this->cartPayload($business, null),
        ]);
    }

    public function listOrders(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $status = $request->query('status');
        $search = trim((string) $request->query('search', ''));
        $customerName = trim((string) $request->query('customer_name', ''));
        $createdByName = trim((string) $request->query('created_by_name', ''));
        $servedByName = trim((string) $request->query('served_by_name', ''));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(5, (int) $request->query('per_page', 10)));

        $baseQuery = PosOrder::query()
            ->where('business_id', $business->id)
            ->where('is_deleted', false);

        if ($status === 'pending') {
            $baseQuery->whereIn('status', ['pending', 'cart']);
        } elseif ($status && in_array($status, ['in_progress', 'completed'], true)) {
            $baseQuery->where('status', $status);
        } else {
            $baseQuery->whereIn('status', ['cart', 'pending', 'in_progress', 'completed']);
        }

        $filterOptions = [
            'customers' => (clone $baseQuery)->whereNotNull('customer_name')->where('customer_name', '!=', '')->distinct()->orderBy('customer_name')->pluck('customer_name')->values(),
            'creators' => (clone $baseQuery)->whereNotNull('created_by_name')->where('created_by_name', '!=', '')->distinct()->orderBy('created_by_name')->pluck('created_by_name')->values(),
            'servers' => (clone $baseQuery)->whereNotNull('served_by_name')->where('served_by_name', '!=', '')->distinct()->orderBy('served_by_name')->pluck('served_by_name')->values(),
        ];

        $query = (clone $baseQuery)->with('items');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('order_no', 'ilike', "%{$search}%")
                  ->orWhere('customer_name', 'ilike', "%{$search}%")
                  ->orWhere('customer_phone', 'ilike', "%{$search}%");
            });
        }
        if ($customerName !== '') {
            $query->where('customer_name', $customerName);
        }
        if ($createdByName !== '') {
            $query->where('created_by_name', $createdByName);
        }
        if ($servedByName !== '') {
            $query->where('served_by_name', $servedByName);
        }

        $summaryRow = (clone $query)->selectRaw('
            COALESCE(SUM(total_amount), 0) as total,
            COALESCE(SUM(paid_amount), 0) as received,
            COALESCE(SUM(cash_paid), 0) as cash,
            COALESCE(SUM(card_paid), 0) as card,
            COALESCE(SUM(bank_paid), 0) as bank,
            COALESCE(SUM(GREATEST(balance_amount, 0)), 0) as balance,
            COALESCE(SUM(discount_amount + COALESCE(order_discount_amount, 0)), 0) as discount
        ')->first();

        $paginator = $query->orderBy('updated_at', 'desc')->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'status' => true,
            'data' => [
                'orders' => $paginator->items(),
                'pagination' => [
                    'total' => $paginator->total(),
                    'per_page' => $paginator->perPage(),
                    'current_page' => $paginator->currentPage(),
                    'last_page' => max(1, $paginator->lastPage()),
                    'from' => $paginator->firstItem() ?? 0,
                    'to' => $paginator->lastItem() ?? 0,
                ],
                'summary' => [
                    'total' => round((float) ($summaryRow->total ?? 0), 2),
                    'received' => round((float) ($summaryRow->received ?? 0), 2),
                    'cash' => round((float) ($summaryRow->cash ?? 0), 2),
                    'card' => round((float) ($summaryRow->card ?? 0), 2),
                    'bank' => round((float) ($summaryRow->bank ?? 0), 2),
                    'balance' => round((float) ($summaryRow->balance ?? 0), 2),
                    'discount' => round((float) ($summaryRow->discount ?? 0), 2),
                ],
                'filter_options' => $filterOptions,
                'counts' => $this->getProcessCounts($business->id),
            ],
        ]);
    }

    private function activateOrderInCart(Business $business, $user, PosOrder $order): array
    {
        DB::transaction(function () use ($business, $user, $order) {
            $currentCart = $this->getActiveCart($business, $user);
            if ($currentCart && $currentCart->id !== $order->id) {
                if ($currentCart->items->isEmpty()) {
                    $currentCart->is_deleted = true;
                    $currentCart->save();
                } else {
                    $currentCart->status = 'in_progress';
                    $currentCart->save();
                }
            }

            $order->status = 'cart';
            $order->created_by = $user?->id ?? $order->created_by;
            $order->save();
        });

        return $this->cartPayload($business, $order->fresh(['items']));
    }

    public function loadOrderToCart(Request $request, string $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $order = PosOrder::with('items')
            ->where('id', $id)
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->first();

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Order loaded into cart.',
            'data' => $this->activateOrderInCart($business, $request->user(), $order),
        ]);
    }

    public function findOrderByReceipt(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $receiptNo = trim((string) $request->query('receipt_no', ''));
        if ($receiptNo === '') {
            return response()->json(['status' => false, 'message' => 'Please enter a receipt number.'], 422);
        }

        $order = PosOrder::with('items')
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->where('status', 'completed')
            ->whereRaw('LOWER(order_no) = LOWER(?)', [$receiptNo])
            ->first();

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'No completed receipt found for this order number.'], 404);
        }

        return response()->json([
            'status' => true,
            'data' => $order,
        ]);
    }

    public function openOrderByReceipt(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'receipt_no' => 'required|string|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $receiptNo = trim((string) $request->input('receipt_no'));

        $order = PosOrder::with('items')
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereRaw('LOWER(order_no) = LOWER(?)', [$receiptNo])
            ->first();

        if (!$order) {
            return response()->json([
                'status' => false,
                'message' => 'No pending or in-progress order found for this receipt number.',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Order loaded into cart.',
            'data' => $this->activateOrderInCart($business, $request->user(), $order),
        ]);
    }

    public function deleteOrders(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'order_ids' => 'required|array|min:1',
            'order_ids.*' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $orders = PosOrder::with('items')
            ->where('business_id', $business->id)
            ->whereIn('id', $request->input('order_ids'))
            ->where('is_deleted', false)
            ->get();

        DB::transaction(function () use ($orders) {
            foreach ($orders as $order) {
                foreach ($order->items as $item) {
                    $this->adjustProductStock(
                        $item->product_id,
                        $item->variation_id,
                        (int) $item->qty,
                        $item->transaction_type ?? 'sale'
                    );
                }
                $order->is_deleted = true;
                $order->save();
            }
        });

        return response()->json([
            'status' => true,
            'message' => 'Selected orders deleted.',
            'data' => [
                'counts' => $this->getProcessCounts($business->id),
            ],
        ]);
    }

    public function reservedStock(Request $request, string $productId)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $items = PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->where('pos_orders.business_id', $business->id)
            ->where('pos_orders.is_deleted', false)
            ->whereIn('pos_orders.status', ['cart', 'pending', 'in_progress'])
            ->whereIn('pos_order_items.transaction_type', ['sale', 'replace'])
            ->where(function ($q) use ($productId) {
                $q->where('pos_order_items.product_id', $productId)
                  ->orWhere('pos_order_items.variation_id', $productId);
            })
            ->select(
                'pos_order_items.id',
                'pos_orders.id as order_id',
                'pos_orders.order_no',
                'pos_orders.status as order_status',
                'pos_orders.created_by_name as reserved_by',
                'pos_order_items.product_name',
                'pos_order_items.sku',
                'pos_order_items.imei_serial_no',
                'pos_order_items.qty'
            )
            ->orderBy('pos_orders.updated_at', 'desc')
            ->get();

        return response()->json([
            'status' => true,
            'data' => [
                'total_reserved' => (int) $items->sum('qty'),
                'items' => $items,
            ],
        ]);
    }

    public function updateOrderDiscount(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'order_discount_amount' => 'nullable|numeric|min:0',
            'grand_total' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $cart = $this->getActiveCart($business, $request->user());
        if (!$cart) {
            return response()->json(['status' => false, 'message' => 'Active cart not found.'], 404);
        }

        $cart = $this->recalculateOrderTotals($cart);
        $netBeforeOrderDisc = max(0.0, round((float) $cart->subtotal - (float) $cart->discount_amount, 2));

        if ($request->has('grand_total')) {
            $targetTotal = max(0.0, round((float) $request->input('grand_total'), 2));
            $orderDiscount = max(0.0, round($netBeforeOrderDisc - min($targetTotal, $netBeforeOrderDisc), 2));
        } else {
            $orderDiscount = min($netBeforeOrderDisc, max(0.0, round((float) $request->input('order_discount_amount', 0), 2)));
        }

        $cart->order_discount_amount = $orderDiscount;
        $cart->save();
        $cart = $this->recalculateOrderTotals($cart);

        return response()->json([
            'status' => true,
            'message' => 'Order discount updated.',
            'data' => $this->cartPayload($business, $cart),
        ]);
    }

    public function processPayment(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|string|in:pending,in_progress,completed',
            'cash_paid' => 'nullable|numeric|min:0',
            'card_paid' => 'nullable|numeric|min:0',
            'bank_paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:5000',
            'customer_name' => 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $user = $request->user();
        $cart = $this->getActiveCart($business, $user);
        if (!$cart || $cart->items->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'Please add at least one item to cart first.'], 422);
        }

        $cart = $this->recalculateOrderTotals($cart);

        $cash = round((float) $request->input('cash_paid', 0), 2);
        $card = round((float) $request->input('card_paid', 0), 2);
        $bank = round((float) $request->input('bank_paid', 0), 2);
        $received = round($cash + $card + $bank, 2);
        $grandTotal = (float) $cart->total_amount;
        $change = max(0.0, round($received - $grandTotal, 2));
        $balance = max(0.0, round($grandTotal - $received, 2));

        $targetStatus = $request->input('status');
        $cart->cash_paid = $cash;
        $cart->card_paid = $card;
        $cart->bank_paid = $bank;
        $cart->paid_amount = $received;
        $cart->change_amount = $change;
        $cart->balance_amount = $balance;
        $cart->status = $targetStatus;
        $cart->served_by = $user?->id;
        $cart->served_by_name = $user?->name ?? 'Staff';

        if ($request->filled('notes')) {
            $cart->notes = $request->input('notes');
        }
        if ($request->filled('customer_name')) {
            $cart->customer_name = $request->input('customer_name');
        }
        if ($request->filled('customer_phone')) {
            $cart->customer_phone = $request->input('customer_phone');
        }
        if ($targetStatus === 'completed') {
            $cart->completed_at = now();
        }
        $cart->save();

        return response()->json([
            'status' => true,
            'message' => $targetStatus === 'completed'
                ? 'Order completed successfully.'
                : 'Order saved as ' . str_replace('_', '-', $targetStatus) . '.',
            'data' => $this->cartPayload($business, null),
        ]);
    }

    private function ensureEndOfDayTable(): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            \Illuminate\Support\Facades\Schema::create('pos_end_of_day_closings', function ($table) {
                $table->uuid('id')->primary();
                $table->uuid('business_id')->nullable()->index();
                $table->uuid('user_id')->nullable();
                $table->string('user_name')->nullable();
                $table->date('closing_date')->index();
                $table->decimal('actual_cash', 15, 2)->default(0);
                $table->decimal('actual_card', 15, 2)->default(0);
                $table->decimal('actual_bank', 15, 2)->default(0);
                $table->decimal('expected_cash', 15, 2)->default(0);
                $table->decimal('expected_card', 15, 2)->default(0);
                $table->decimal('expected_bank', 15, 2)->default(0);
                $table->decimal('variance_total', 15, 2)->default(0);
                $table->jsonb('summary_snapshot')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    private function buildEndOfDayData($business, ?string $dateStr, ?int $tzOffsetMinutes = null): array
    {
        $closing = null;
        $lastClosing = null;
        if (\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            if ($dateStr !== null && $dateStr !== '') {
                $closing = DB::table('pos_end_of_day_closings')
                    ->where('business_id', $business->id)
                    ->whereDate('closing_date', $dateStr)
                    ->orderByDesc('created_at')
                    ->first();

                if ($closing && !empty($closing->summary_snapshot)) {
                    $decoded = json_decode($closing->summary_snapshot, true);
                    if (is_array($decoded)) {
                        $decoded['date'] = $dateStr;
                        $decoded['closing'] = $closing;
                        return $decoded;
                    }
                }
            }

            $lastClosing = DB::table('pos_end_of_day_closings')
                ->where('business_id', $business->id)
                ->orderByDesc('created_at')
                ->first();
        }

        $ordersQuery = PosOrder::with('items')
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->where('status', 'completed');

        if ($lastClosing && !empty($lastClosing->created_at)) {
            $ordersQuery->whereRaw('COALESCE(completed_at, updated_at, created_at) > ?', [
                $lastClosing->created_at,
            ]);
        }

        $orders = $ordersQuery->get();

        $receivedCash = 0.0;
        $receivedCard = 0.0;
        $receivedBank = 0.0;
        $totalSale = 0.0;
        $dueBalance = 0.0;
        $retTradeCash = 0.0;
        $retTradeCard = 0.0;
        $retTradeBank = 0.0;

        $categorySales = [];
        $productIds = [];
        foreach ($orders as $order) {
            $receivedCash += (float) ($order->cash_paid ?? 0);
            $receivedCard += (float) ($order->card_paid ?? 0);
            $receivedBank += (float) ($order->bank_paid ?? 0);
            $totalSale += (float) ($order->total_amount ?? 0);
            $dueBalance += max(0.0, (float) ($order->balance_amount ?? 0));

            foreach ($order->items as $item) {
                if ($item->product_id) {
                    $productIds[] = (string) $item->product_id;
                }
                if ($item->variation_id) {
                    $productIds[] = (string) $item->variation_id;
                }
            }
        }

        $productCategoriesById = [];
        $productIds = array_values(array_unique($productIds));
        if (!empty($productIds)) {
            $prods = \App\Models\Product::with('category')
                ->whereIn('id', $productIds)
                ->get(['id', 'category_id', 'parent_product_id']);
            foreach ($prods as $pr) {
                $catTitle = optional($pr->category)->title ?: 'Uncategorized';
                $productCategoriesById[(string) $pr->id] = $catTitle;
            }
        }

        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $tx = strtolower((string) ($item->transaction_type ?? 'sale'));
                $amt = abs((float) ($item->line_total ?? ((float) ($item->unit_price ?? 0) * (int) ($item->qty ?? 1))));
                if (in_array($tx, ['return', 'trade'], true)) {
                    // Allocate return/trade payout proportionally or to cash if unpaid
                    if ((float) ($order->card_paid ?? 0) > 0 && (float) ($order->cash_paid ?? 0) <= 0) {
                        $retTradeCard += $amt;
                    } elseif ((float) ($order->bank_paid ?? 0) > 0 && (float) ($order->cash_paid ?? 0) <= 0) {
                        $retTradeBank += $amt;
                    } else {
                        $retTradeCash += $amt;
                    }
                    continue;
                }

                $catName = $productCategoriesById[(string) ($item->variation_id ?: $item->product_id)]
                    ?? $productCategoriesById[(string) $item->product_id]
                    ?? 'Uncategorized';
                if (!isset($categorySales[$catName])) {
                    $categorySales[$catName] = ['category' => $catName, 'qty' => 0, 'amount' => 0.0];
                }
                $categorySales[$catName]['qty'] += (int) ($item->qty ?? 1);
                $categorySales[$catName]['amount'] += (float) ($item->line_total ?? ((float) ($item->unit_price ?? 0) * (int) ($item->qty ?? 1)));
            }
        }

        $expSalesCash = 0.0;
        $expSalesCard = 0.0;
        $expSalesBank = 0.0;
        $expReserveCash = 0.0;
        $expReserveCard = 0.0;
        $expReserveBank = 0.0;
        $expenseSummaryMap = [];

        if (\Illuminate\Support\Facades\Schema::hasTable('daily_expenses')) {
            $expensesQuery = \App\Models\DailyExpense::with('expenseType')
                ->where('business_id', $business->id)
                ->where('is_deleted', false);
            if ($lastClosing && !empty($lastClosing->created_at)) {
                $expensesQuery->where('created_at', '>', $lastClosing->created_at);
            }
            $expenses = $expensesQuery->get();

            foreach ($expenses as $exp) {
                $amt = (float) ($exp->amount ?? 0);
                $tx = strtolower((string) ($exp->transaction_type ?? 'cash'));
                if ($exp->in_store_payment) {
                    if ($tx === 'cash') $expSalesCash += $amt;
                    elseif ($tx === 'card') $expSalesCard += $amt;
                    elseif ($tx === 'bank') $expSalesBank += $amt;
                } else {
                    if ($tx === 'cash') $expReserveCash += $amt;
                    elseif ($tx === 'card') $expReserveCard += $amt;
                    elseif ($tx === 'bank') $expReserveBank += $amt;
                }

                $expCat = optional($exp->expenseType)->name ?: 'Expense';
                if (!isset($expenseSummaryMap[$expCat])) {
                    $expenseSummaryMap[$expCat] = ['category' => $expCat, 'amount' => 0.0];
                }
                $expenseSummaryMap[$expCat]['amount'] += $amt;
            }
        }

        $availCash = round(max(0, $receivedCash - $retTradeCash - $expSalesCash), 2);
        $availCard = round(max(0, $receivedCard - $retTradeCard - $expSalesCard), 2);
        $availBank = round(max(0, $receivedBank - $retTradeBank - $expSalesBank), 2);

        $totalSalesExp = round($expSalesCash + $expSalesCard + $expSalesBank, 2);
        $totalReserveExp = round($expReserveCash + $expReserveCard + $expReserveBank, 2);
        $totalRetTrade = round($retTradeCash + $retTradeCard + $retTradeBank, 2);

        return [
            'date' => $dateStr,
            'payment_summary' => [
                'cash' => [
                    'received' => round($receivedCash, 2),
                    'paid_ret_trade' => round($retTradeCash, 2),
                    'in_store_payment' => 0.0,
                    'expense' => round($expSalesCash, 2),
                    'available' => $availCash,
                ],
                'card' => [
                    'received' => round($receivedCard, 2),
                    'paid_ret_trade' => round($retTradeCard, 2),
                    'in_store_payment' => 0.0,
                    'expense' => round($expSalesCard, 2),
                    'available' => $availCard,
                ],
                'bank' => [
                    'received' => round($receivedBank, 2),
                    'paid_ret_trade' => round($retTradeBank, 2),
                    'in_store_payment' => 0.0,
                    'expense' => round($expSalesBank, 2),
                    'available' => $availBank,
                ],
            ],
            'summary_totals' => [
                'total_sale' => round($totalSale, 2),
                'orders_count' => $orders->count(),
                'received' => round($receivedCash + $receivedCard + $receivedBank, 2),
                'due_balance' => round($dueBalance, 2),
                'grand_total' => round($totalSale + $dueBalance, 2),
                'total_payments' => round($totalSalesExp + $totalReserveExp + $totalRetTrade, 2),
                'payments_from_sales' => [
                    'total' => round($totalSalesExp + $totalRetTrade, 2),
                    'cash' => round($expSalesCash + $retTradeCash, 2),
                    'card' => round($expSalesCard + $retTradeCard, 2),
                    'bank' => round($expSalesBank + $retTradeBank, 2),
                ],
                'payments_from_reserve' => [
                    'total' => $totalReserveExp,
                    'cash' => round($expReserveCash, 2),
                    'card' => round($expReserveCard, 2),
                    'bank' => round($expReserveBank, 2),
                ],
                'total_expense' => [
                    'total' => round($totalSalesExp + $totalReserveExp, 2),
                    'sales' => ['cash' => round($expSalesCash, 2), 'card' => round($expSalesCard, 2), 'bank' => round($expSalesBank, 2)],
                    'reserve' => ['cash' => round($expReserveCash, 2), 'card' => round($expReserveCard, 2), 'bank' => round($expReserveBank, 2)],
                ],
                'total_returns_trade' => $totalRetTrade,
            ],
            'sales_summary' => array_values($categorySales),
            'expense_summary' => array_values($expenseSummaryMap),
            'closing' => $closing,
        ];
    }

    public function getEndOfDay(Request $request)
    {
        $user = $request->user();
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Business not found.'], 404);
        }

        $dateRaw = trim((string) $request->query('date', ''));
        $dateStr = null;
        if ($dateRaw !== '' && strtolower($dateRaw) !== 'all') {
            try {
                $dateStr = \Carbon\Carbon::parse($dateRaw)->toDateString();
            } catch (\Throwable $e) {
                $dateStr = null;
            }
        }

        $tzOffsetRaw = $request->query('tz_offset', null);
        $tzOffsetMinutes = is_numeric($tzOffsetRaw) ? (int) $tzOffsetRaw : null;

        return response()->json([
            'status' => true,
            'data' => array_merge($this->buildEndOfDayData($business, $dateStr, $tzOffsetMinutes), [
                'user_name' => $user?->name ?? 'Staff',
            ]),
        ]);
    }

    public function submitEndOfDay(Request $request)
    {
        $user = $request->user();
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Business not found.'], 404);
        }

        $request->validate([
            'closing_date' => 'required|date',
            'actual_cash' => 'required|numeric',
            'actual_card' => 'required|numeric',
            'actual_bank' => 'required|numeric',
            'notes' => 'nullable|string',
        ]);

        $this->ensureEndOfDayTable();

        $dateStr = \Carbon\Carbon::parse($request->input('closing_date'))->toDateString();
        $tzOffsetRaw = $request->input('tz_offset', null);
        $tzOffsetMinutes = is_numeric($tzOffsetRaw) ? (int) $tzOffsetRaw : null;
        $snapshot = $this->buildEndOfDayData($business, null, $tzOffsetMinutes);

        $expectedCash = (float) ($snapshot['payment_summary']['cash']['available'] ?? 0);
        $expectedCard = (float) ($snapshot['payment_summary']['card']['available'] ?? 0);
        $expectedBank = (float) ($snapshot['payment_summary']['bank']['available'] ?? 0);

        $actualCash = round((float) $request->input('actual_cash', 0), 2);
        $actualCard = round((float) $request->input('actual_card', 0), 2);
        $actualBank = round((float) $request->input('actual_bank', 0), 2);
        $varianceTotal = round(($actualCash - $expectedCash) + ($actualCard - $expectedCard) + ($actualBank - $expectedBank), 2);

        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('pos_end_of_day_closings')->insert([
            'id' => $id,
            'business_id' => $business->id,
            'user_id' => $user?->id,
            'user_name' => $user?->name ?? 'Staff',
            'closing_date' => $dateStr,
            'actual_cash' => $actualCash,
            'actual_card' => $actualCard,
            'actual_bank' => $actualBank,
            'expected_cash' => $expectedCash,
            'expected_card' => $expectedCard,
            'expected_bank' => $expectedBank,
            'variance_total' => $varianceTotal,
            'summary_snapshot' => json_encode($snapshot),
            'notes' => $request->input('notes'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'End of Day closing submitted successfully.',
            'data' => $this->buildEndOfDayData($business, $dateStr, $tzOffsetMinutes),
        ]);
    }
}
