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
use Illuminate\Support\Str;

class PosCartController extends Controller
{
    private function resolveUserName($user, ?Business $business = null): string
    {
        if ($user) {
            $full = trim((string) ($user->name ?? ''));
            if ($full !== '') {
                return $full;
            }
            $firstLast = trim(trim((string) ($user->first_name ?? '')) . ' ' . trim((string) ($user->last_name ?? '')));
            if ($firstLast !== '') {
                return $firstLast;
            }
            if (!empty($user->username)) {
                return (string) $user->username;
            }
            if (!empty($user->email)) {
                return (string) $user->email;
            }
        }
        if ($business && !empty($business->name)) {
            return (string) $business->name;
        }
        return 'Staff';
    }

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

    private function getLastEndOfDayClosingAt(int $businessId): ?string
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            return null;
        }
        $last = DB::table('pos_end_of_day_closings')
            ->where('business_id', (string) $businessId)
            ->orderByDesc('created_at')
            ->value('created_at');
        return $last ? (string) $last : null;
    }

    private function getProcessCounts(int $businessId): array
    {
        $this->ensureOrderOriginStatusColumn();

        $pendingCount = PosOrder::where('business_id', $businessId)
            ->where('is_deleted', false)
            ->where(function ($q) {
                $q->where('status', 'pending')
                    ->orWhere(function ($cq) {
                        $cq->where('status', 'cart')
                            ->where(function ($oq) {
                                $oq->whereNull('origin_status')
                                    ->orWhere('origin_status', '!=', 'in_progress');
                            });
                    });
            })
            ->count();

        $inProgressCount = PosOrder::where('business_id', $businessId)
            ->where('is_deleted', false)
            ->where(function ($q) {
                $q->where('status', 'in_progress')
                    ->orWhere(function ($cq) {
                        $cq->where('status', 'cart')
                            ->where('origin_status', 'in_progress');
                    });
            })
            ->count();

        $completedQuery = PosOrder::where('business_id', $businessId)
            ->where('is_deleted', false)
            ->where('status', 'completed');

        $lastClosingAt = $this->getLastEndOfDayClosingAt($businessId);
        if ($lastClosingAt) {
            $completedQuery->whereRaw('COALESCE(completed_at, updated_at, created_at) > ?', [$lastClosingAt]);
        }

        return [
            'pending' => (int) $pendingCount,
            'in_progress' => (int) $inProgressCount,
            'completed' => (int) $completedQuery->count(),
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
        if ($cart) {
            if (!$cart->relationLoaded('items')) {
                $cart->load('items');
            }
            $productIds = $cart->items
                ->map(fn ($it) => $it->variation_id ?: $it->product_id)
                ->filter()
                ->unique()
                ->values()
                ->all();

            if (!empty($productIds)) {
                $poRowsByProduct = DB::table('purchase_order_items')
                    ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                    ->where('purchase_orders.is_deleted', false)
                    ->whereIn('purchase_order_items.product_id', $productIds)
                    ->orderByDesc('purchase_order_items.created_at')
                    ->get([
                        'purchase_order_items.product_id',
                        'purchase_order_items.product_name',
                        'purchase_order_items.pack_price',
                        'purchase_order_items.unit_cost',
                        'purchase_order_items.quantity',
                        'purchase_order_items.received_quantity',
                        'purchase_order_items.received_at',
                        'purchase_orders.status as po_status',
                    ])
                    ->groupBy(fn ($r) => (string) $r->product_id);

                $productsById = Product::whereIn('id', $productIds)
                    ->get(['id', 'stock_quantity'])
                    ->keyBy(fn ($p) => (string) $p->id);

                foreach ($cart->items as $it) {
                    $pid = (string) ($it->variation_id ?: $it->product_id);
                    $poRows = $poRowsByProduct->get($pid, collect());
                    if ($poRows->isNotEmpty()) {
                        $grouped = [];
                        foreach ($poRows as $r) {
                            $title = $r->product_name ?: $it->product_name;
                            $pack = round((float) ($r->pack_price ?? $r->unit_cost ?? 0), 2);
                            $isCompletedPo = ($r->received_at !== null || ($r->po_status ?? '') === 'completed');
                            $qty = $isCompletedPo
                                ? max(0, (int) ($r->received_quantity ?? 0))
                                : (($r->received_quantity !== null && (int) $r->received_quantity > 0)
                                    ? (int) $r->received_quantity
                                    : (int) ($r->quantity ?? 0));
                            if ($qty <= 0) {
                                continue;
                            }
                            $key = $title . '||' . number_format($pack, 2, '.', '');
                            if (!isset($grouped[$key])) {
                                $grouped[$key] = [
                                    'title' => $title,
                                    'pack_price' => $pack,
                                    'quantity' => 0,
                                ];
                            }
                            $grouped[$key]['quantity'] += $qty;
                        }
                        usort($grouped, fn ($a, $b) => $b['pack_price'] <=> $a['pack_price']);
                        $invItems = array_values($grouped);
                    } else {
                        $prod = $productsById->get($pid);
                        $invItems = [[
                            'title' => $it->product_name,
                            'pack_price' => 0.0,
                            'quantity' => (int) ($prod->stock_quantity ?? 0),
                        ]];
                    }
                    $it->setAttribute('inventory_items', $invItems);
                }
            }
            if ($cart->customer_id) {
                $custObj = \App\Models\PosCustomer::find($cart->customer_id);
                $cart->setAttribute('customer_email', $custObj?->email);
                $cart->setAttribute('customer', $custObj);
            }
        }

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
                'created_by_name' => $this->resolveUserName($user, $business),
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
                    'created_by_name' => $this->resolveUserName($user, $business),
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

        $this->ensureOrderOriginStatusColumn();
        $targetStatus = $request->input('status');
        $cart->status = $targetStatus;
        $cart->origin_status = $targetStatus;
        if ($request->has('process_stage_id')) {
            $cart->process_stage_id = $request->input('process_stage_id') ?: null;
        }
        if ($request->has('process_stage_name')) {
            $cart->process_stage_name = $request->input('process_stage_name') ?: null;
        }
        if ($request->has('order_type_id')) {
            $cart->order_type_id = $request->input('order_type_id') ?: null;
        }
        if ($request->has('order_type_name')) {
            $cart->order_type_name = $request->input('order_type_name') ?: null;
        }
        if ($request->has('notes')) {
            $cart->notes = $request->input('notes') ?: null;
        }
        if ($targetStatus === 'completed') {
            if ($cart->balance_amount > 0 && empty($cart->customer_id) && empty($cart->customer_name)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please Add customer details to complete order on credit!',
                ], 422);
            }
            $cart->completed_at = now();
            $this->deductPurchaseOrderStock($cart);
        }

        $initialRemark = trim((string) $request->input('remarks', ''));
        $initialPaid = round((float) ($cart->cash_paid ?? 0) + (float) ($cart->card_paid ?? 0) + (float) ($cart->bank_paid ?? 0), 2);
        if ($initialPaid > 0 || $initialRemark !== '') {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'payment_logs')) {
                DB::statement('ALTER TABLE pos_orders ADD COLUMN IF NOT EXISTS payment_logs JSONB NULL');
            }
            $existingLogs = is_array($cart->payment_logs ?? null) ? $cart->payment_logs : [];
            $existingLogs[] = [
                'id' => (string) Str::uuid(),
                'date' => now()->toIso8601String(),
                'cash_paid' => round((float) ($cart->cash_paid ?? 0), 2),
                'card_paid' => round((float) ($cart->card_paid ?? 0), 2),
                'bank_paid' => round((float) ($cart->bank_paid ?? 0), 2),
                'amount' => $initialPaid,
                'remarks' => $initialRemark,
            ];
            $cart->payment_logs = $existingLogs;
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
        $customerNames = array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) $request->query('customer_names', [])), fn ($v) => $v !== ''));
        $createdByNames = array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) $request->query('created_by_names', [])), fn ($v) => $v !== ''));
        $servedByNames = array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) $request->query('served_by_names', [])), fn ($v) => $v !== ''));
        if ($customerName !== '' && !in_array($customerName, $customerNames, true)) {
            $customerNames[] = $customerName;
        }
        if ($createdByName !== '' && !in_array($createdByName, $createdByNames, true)) {
            $createdByNames[] = $createdByName;
        }
        if ($servedByName !== '' && !in_array($servedByName, $servedByNames, true)) {
            $servedByNames[] = $servedByName;
        }
        $processStageId = trim((string) $request->query('process_stage_id', ''));
        $orderTypeId = trim((string) $request->query('order_type_id', ''));
        $orderTypeIdsRaw = trim((string) $request->query('order_type_ids', ''));
        $transactionType = strtolower(trim((string) $request->query('transaction_type', '')));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(5, (int) $request->query('per_page', 10)));

        $baseQuery = PosOrder::query()
            ->where('business_id', $business->id)
            ->where('is_deleted', false);

        $includeClosed = filter_var($request->query('include_closed', false), FILTER_VALIDATE_BOOLEAN);

        $this->ensureOrderOriginStatusColumn();
        if ($status === 'pending') {
            $baseQuery->where(function ($q) {
                $q->where('status', 'pending')
                    ->orWhere(function ($cq) {
                        $cq->where('status', 'cart')
                            ->where(function ($oq) {
                                $oq->whereNull('origin_status')
                                    ->orWhere('origin_status', '!=', 'in_progress');
                            });
                    });
            });
        } elseif ($status === 'in_progress') {
            $baseQuery->where(function ($q) {
                $q->where('status', 'in_progress')
                    ->orWhere(function ($cq) {
                        $cq->where('status', 'cart')
                            ->where('origin_status', 'in_progress');
                    });
            });
        } elseif ($status === 'completed') {
            $baseQuery->where('status', 'completed');
            if (!$includeClosed) {
                $lastClosingAt = $this->getLastEndOfDayClosingAt((int) $business->id);
                if ($lastClosingAt) {
                    $baseQuery->whereRaw('COALESCE(completed_at, updated_at, created_at) > ?', [$lastClosingAt]);
                }
            }
        }

        if ($request->boolean('credit_only', false)) {
            $baseQuery->where('balance_amount', '>', 0);
        } else {
            $baseQuery->whereIn('status', ['cart', 'pending', 'in_progress', 'completed']);
        }

        $bizName = $business->name ?? 'Store';
        $orderCustomers = (clone $baseQuery)
            ->whereNotNull('customer_name')
            ->where('customer_name', '!=', '')
            ->distinct()
            ->pluck('customer_name');
        $posCustomers = \Illuminate\Support\Facades\Schema::hasTable('pos_customers')
            ? \App\Models\PosCustomer::where('business_id', $business->id)
                ->where('is_deleted', false)
                ->whereNotNull('full_name')
                ->where('full_name', '!=', '')
                ->pluck('full_name')
            : collect();
        $filterOptions = [
            'customers' => $orderCustomers->merge($posCustomers)->map(fn ($v) => trim((string) $v))->filter()->unique()->sort()->values(),
            'creators' => (clone $baseQuery)->whereNotNull('created_by_name')->where('created_by_name', '!=', '')->distinct()->pluck('created_by_name')->map(fn ($v) => $v === 'Staff' ? $bizName : $v)->unique()->sort()->values(),
            'servers' => (clone $baseQuery)->whereNotNull('served_by_name')->where('served_by_name', '!=', '')->distinct()->pluck('served_by_name')->map(fn ($v) => $v === 'Staff' ? $bizName : $v)->unique()->sort()->values(),
        ];

        $query = (clone $baseQuery)->with(['items', 'customer']);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('order_no', 'ilike', "%{$search}%")
                  ->orWhere('customer_name', 'ilike', "%{$search}%")
                  ->orWhere('customer_phone', 'ilike', "%{$search}%");
            });
        }
        if (!empty($customerNames)) {
            $query->whereIn('customer_name', $customerNames);
        }
        if (!empty($createdByNames)) {
            $includesBiz = in_array($bizName, $createdByNames, true);
            $query->where(function ($q) use ($createdByNames, $includesBiz) {
                $q->whereIn('created_by_name', $createdByNames);
                if ($includesBiz) {
                    $q->orWhere('created_by_name', 'Staff')
                      ->orWhereNull('created_by_name')
                      ->orWhere('created_by_name', '');
                }
            });
        }
        if (!empty($servedByNames)) {
            $includesBiz = in_array($bizName, $servedByNames, true);
            $query->where(function ($q) use ($servedByNames, $includesBiz) {
                $q->whereIn('served_by_name', $servedByNames);
                if ($includesBiz) {
                    $q->orWhere('served_by_name', 'Staff');
                }
            });
        }
        if ($processStageId !== '') {
            $query->where('process_stage_id', $processStageId);
        }
        if ($orderTypeId !== '') {
            $query->where('order_type_id', $orderTypeId);
        } elseif ($orderTypeIdsRaw !== '') {
            $ids = array_values(array_filter(array_map('trim', explode(',', $orderTypeIdsRaw)), fn ($v) => $v !== ''));
            if (!empty($ids)) {
                $query->whereIn('order_type_id', $ids);
            }
        }
        if ($transactionType !== '') {
            $query->where('transaction_type', $transactionType);
        }
        if ($dateFrom !== '') {
            $query->whereRaw('DATE(COALESCE(completed_at, updated_at, created_at)) >= ?', [$dateFrom]);
        }
        if ($dateTo !== '') {
            $query->whereRaw('DATE(COALESCE(completed_at, updated_at, created_at)) <= ?', [$dateTo]);
        }

        if ($transactionType === 'return') {
            $summaryRow = (clone $query)->selectRaw('
                COALESCE(SUM(total_amount), 0) as total,
                COALESCE(SUM(paid_amount), 0) as received,
                COALESCE(SUM(cash_paid), 0) as cash,
                COALESCE(SUM(card_paid), 0) as card,
                COALESCE(SUM(bank_paid), 0) as bank,
                0 as balance,
                COALESCE(SUM(discount_amount + COALESCE(order_discount_amount, 0)), 0) as discount
            ')->first();
        } else {
            $summaryRow = (clone $query)->selectRaw("
                COALESCE(SUM(CASE WHEN transaction_type = 'return' THEN 0 ELSE LEAST(total_amount, paid_amount + GREATEST(balance_amount, 0)) END), 0) as total,
                COALESCE(SUM(CASE WHEN transaction_type = 'return' THEN 0 ELSE paid_amount END), 0) as received,
                COALESCE(SUM(CASE WHEN transaction_type = 'return' THEN 0 ELSE cash_paid END), 0) as cash,
                COALESCE(SUM(CASE WHEN transaction_type = 'return' THEN 0 ELSE card_paid END), 0) as card,
                COALESCE(SUM(CASE WHEN transaction_type = 'return' THEN 0 ELSE bank_paid END), 0) as bank,
                COALESCE(SUM(CASE WHEN transaction_type = 'return' THEN 0 ELSE GREATEST(balance_amount, 0) END), 0) as balance,
                COALESCE(SUM(CASE WHEN transaction_type = 'return' THEN 0 ELSE discount_amount + COALESCE(order_discount_amount, 0) END), 0) as discount
            ")->first();
        }

        $lastClosingAt = \Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')
            ? DB::table('pos_end_of_day_closings')
                ->where('business_id', $business->id)
                ->max('created_at')
            : null;
        $lastClosingTs = $lastClosingAt ? strtotime((string) $lastClosingAt) : null;

        $paginator = $status === 'completed'
            ? $query->orderByRaw('COALESCE(completed_at, updated_at, created_at) DESC')->paginate($perPage, ['*'], 'page', $page)
            : $query->orderBy('updated_at', 'desc')->paginate($perPage, ['*'], 'page', $page);
        $customerBalanceSnapshots = [];
        $hasLedgerTable = \Illuminate\Support\Facades\Schema::hasTable('pos_customer_ledger_entries');

        $orders = $paginator->getCollection()->map(function ($o) use ($bizName, $lastClosingTs, $business, $hasLedgerTable, &$customerBalanceSnapshots) {
            if (empty($o->created_by_name) || $o->created_by_name === 'Staff') {
                $o->created_by_name = $bizName;
            }
            if ($o->served_by_name === 'Staff') {
                $o->served_by_name = $bizName;
            }
            $orderRefTime = $o->completed_at ?: $o->updated_at ?: $o->created_at;
            $o->is_closing_submitted = (bool) (
                $lastClosingTs &&
                $orderRefTime &&
                strtotime((string) $orderRefTime) <= $lastClosingTs
            );

            return $o;
        })->values();

        self::attachCustomerBalanceSnapshots($orders, (string) $business->id);
        self::attachOrderItemStock($orders);

        return response()->json([
            'status' => true,
            'data' => [
                'orders' => $orders,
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

    private function ensureOrderOriginStatusColumn(): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'origin_status')) {
            \Illuminate\Support\Facades\Schema::table('pos_orders', function ($table) {
                $table->string('origin_status', 32)->nullable();
            });
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'process_stage_id')) {
            \Illuminate\Support\Facades\Schema::table('pos_orders', function ($table) {
                $table->string('process_stage_id', 64)->nullable();
                $table->string('process_stage_name', 150)->nullable();
            });
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'order_type_id')) {
            \Illuminate\Support\Facades\Schema::table('pos_orders', function ($table) {
                $table->string('order_type_id', 64)->nullable();
                $table->string('order_type_name', 150)->nullable();
            });
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'documents')) {
            \Illuminate\Support\Facades\Schema::table('pos_orders', function ($table) {
                $table->json('documents')->nullable();
            });
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'in_store_payment')) {
            \Illuminate\Support\Facades\Schema::table('pos_orders', function ($table) {
                $table->boolean('in_store_payment')->default(true);
            });
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'parent_order_id')) {
            \Illuminate\Support\Facades\Schema::table('pos_orders', function ($table) {
                $table->string('parent_order_id', 64)->nullable();
            });
        }
    }

    private function activateOrderInCart(Business $business, $user, PosOrder $order): array
    {
        $this->ensureOrderOriginStatusColumn();
        DB::transaction(function () use ($business, $user, $order) {
            $currentCart = $this->getActiveCart($business, $user);
            if ($currentCart && $currentCart->id !== $order->id) {
                if ($currentCart->items->isEmpty()) {
                    $currentCart->is_deleted = true;
                    $currentCart->save();
                } else {
                    $currentCart->status = 'in_progress';
                    $currentCart->origin_status = 'in_progress';
                    $currentCart->save();
                }
            }

            if ($order->status !== 'cart') {
                $order->origin_status = $order->status;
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

        $this->ensureOrderOriginStatusColumn();

        $receiptNo = trim((string) $request->query('receipt_no', ''));
        if ($receiptNo === '') {
            return response()->json(['status' => false, 'message' => 'Please enter a receipt number.'], 422);
        }

        $order = PosOrder::with(['items', 'customer'])
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->where('status', 'completed')
            ->whereRaw('LOWER(order_no) = LOWER(?)', [$receiptNo])
            ->first();

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'No completed receipt found for this order number.'], 404);
        }

        $returnOrders = PosOrder::with(['items', 'customer'])
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->where('transaction_type', 'return')
            ->where('parent_order_id', $order->id)
            ->orderBy('created_at', 'desc')
            ->get();

        $order->setAttribute('return_orders', $returnOrders);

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

    public function updateOrderType(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'order_type_id' => 'nullable|string|max:64',
            'order_type_name' => 'nullable|string|max:150',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $this->ensureOrderOriginStatusColumn();
        $cart = $this->getActiveCart($business, $request->user());
        if (!$cart) {
            return response()->json(['status' => false, 'message' => 'Active cart not found.'], 404);
        }

        $cart->order_type_id = $request->input('order_type_id') ?: null;
        $cart->order_type_name = $request->input('order_type_name') ?: null;
        $cart->save();

        return response()->json([
            'status' => true,
            'message' => 'Order type updated.',
            'data' => $this->cartPayload($business, $cart),
        ]);
    }

    public function updateOrderPayment(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'cash_paid' => 'nullable|numeric|min:0',
            'card_paid' => 'nullable|numeric|min:0',
            'bank_paid' => 'nullable|numeric|min:0',
            'order_discount_amount' => 'nullable|numeric|min:0',
            'order_discount_type' => 'nullable|in:flat,percent',
            'remarks' => 'nullable|string|max:500',
            'delete_log_id' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $order = PosOrder::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            $lastClosingAt = DB::table('pos_end_of_day_closings')
                ->where('business_id', $business->id)
                ->max('created_at');
            $orderRefTime = $order->completed_at ?: $order->updated_at ?: $order->created_at;
            if ($lastClosingAt && $orderRefTime && strtotime((string) $orderRefTime) <= strtotime((string) $lastClosingAt)) {
                return response()->json([
                    'status' => false,
                    'message' => 'A payment cannot be changed after its daily closing has been submitted.',
                ], 422);
            }
        }

        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'payment_logs')) {
            DB::statement('ALTER TABLE pos_orders ADD COLUMN IF NOT EXISTS payment_logs JSONB NULL');
        }

        $txResult = DB::transaction(function () use ($request, $order) {
            if ($request->has('items') && is_array($request->input('items'))) {
                foreach ($request->input('items') as $itData) {
                    $itemId = $itData['id'] ?? null;
                    if (!$itemId) {
                        continue;
                    }
                    $orderItem = $order->items()->where('id', $itemId)->first();
                    if ($orderItem) {
                        $oldQty = max(1, (int) ($orderItem->qty ?? 1));
                        $q = max(1, (int) ($itData['qty'] ?? $oldQty));
                        $qtyDiff = $q - $oldQty;
                        if ($qtyDiff !== 0) {
                            $stockErr = $this->adjustProductStock(
                                $orderItem->product_id,
                                $orderItem->variation_id,
                                -$qtyDiff,
                                (string) ($orderItem->transaction_type ?? 'sale')
                            );
                            if ($stockErr !== null) {
                                return ['error' => $stockErr];
                            }
                        }

                        $p = max(0.0, round((float) ($itData['unit_price'] ?? $orderItem->unit_price ?? 0), 2));
                        $d = max(0.0, round((float) ($itData['discount_amount'] ?? $itData['discount'] ?? $orderItem->discount_amount ?? 0), 2));
                        $lt = max(0.0, round((float) ($itData['line_total'] ?? max(0, $p * $q - $d)), 2));
                        $orderItem->qty = $q;
                        $orderItem->unit_price = $p;
                        $orderItem->discount_amount = $d;
                        $orderItem->line_total = $lt;
                        $orderItem->save();
                    }
                }
                $order->load('items');
                $newSub = 0.0;
                $newItemDisc = 0.0;
                foreach ($order->items as $oi) {
                    $newSub += round((float) ($oi->unit_price ?? 0) * (int) ($oi->qty ?? 1), 2);
                    $newItemDisc += round((float) ($oi->discount_amount ?? 0), 2);
                }
                $order->subtotal = round($newSub, 2);
                $order->discount_amount = round($newItemDisc, 2);
                $order->total_amount = max(0.0, round($newSub - $newItemDisc - (float) ($order->order_discount_amount ?? 0), 2));
            }

            if ($request->has('order_discount_amount')) {
                $netAfterItemDisc = max(0.0, round((float) ($order->subtotal ?? 0) - (float) ($order->discount_amount ?? 0), 2));
                $newOrderDisc = min($netAfterItemDisc, max(0.0, round((float) $request->input('order_discount_amount', 0), 2)));
                $order->order_discount_amount = $newOrderDisc;
                $order->total_amount = max(0.0, round($netAfterItemDisc - $newOrderDisc, 2));
            }

            $oldCash = round((float) ($order->cash_paid ?? 0), 2);
            $oldCard = round((float) ($order->card_paid ?? 0), 2);
            $oldBank = round((float) ($order->bank_paid ?? 0), 2);
            $oldTotal = round($oldCash + $oldCard + $oldBank, 2);

            $logs = is_array($order->payment_logs ?? null) ? $order->payment_logs : [];
            if (empty($logs) && $oldTotal > 0) {
                $seedDate = $order->completed_at ?: $order->updated_at ?: $order->created_at ?: now();
                $logs[] = [
                    'id' => (string) Str::uuid(),
                    'date' => is_object($seedDate) && method_exists($seedDate, 'toIso8601String')
                        ? $seedDate->toIso8601String()
                        : (string) $seedDate,
                    'cash_paid' => $oldCash,
                    'card_paid' => $oldCard,
                    'bank_paid' => $oldBank,
                    'amount' => $oldTotal,
                    'remarks' => '',
                ];
            }

            $deleteLogId = trim((string) $request->input('delete_log_id', ''));
            if ($deleteLogId !== '') {
                $logs = array_values(array_filter($logs, fn ($entry) => (string) ($entry['id'] ?? '') !== $deleteLogId));
                $cash = 0.0;
                $card = 0.0;
                $bank = 0.0;
                foreach ($logs as $entry) {
                    $cash += (float) ($entry['cash_paid'] ?? 0);
                    $card += (float) ($entry['card_paid'] ?? 0);
                    $bank += (float) ($entry['bank_paid'] ?? 0);
                }
                $cash = round($cash, 2);
                $card = round($card, 2);
                $bank = round($bank, 2);
                $received = round($cash + $card + $bank, 2);
            } else {
                $cash = round((float) $request->input('cash_paid', 0), 2);
                $card = round((float) $request->input('card_paid', 0), 2);
                $bank = round((float) $request->input('bank_paid', 0), 2);
                $received = round($cash + $card + $bank, 2);

                $addedCash = max(0.0, round($cash - $oldCash, 2));
                $addedCard = max(0.0, round($card - $oldCard, 2));
                $addedBank = max(0.0, round($bank - $oldBank, 2));
                $addedTotal = round($addedCash + $addedCard + $addedBank, 2);
                $remarks = trim((string) $request->input('remarks', ''));

                if ($addedTotal > 0) {
                    $logs[] = [
                        'id' => (string) Str::uuid(),
                        'date' => now()->toIso8601String(),
                        'cash_paid' => $addedCash,
                        'card_paid' => $addedCard,
                        'bank_paid' => $addedBank,
                        'amount' => $addedTotal,
                        'remarks' => $remarks,
                    ];
                }
            }

            $saleTotal = max(0.0, round((float) ($order->total_amount ?? 0), 2));

            if ($received > $saleTotal + 0.001) {
                return ['error' => 'Total payment cannot exceed the sale total.'];
            }

            $order->cash_paid = $cash;
            $order->card_paid = $card;
            $order->bank_paid = $bank;
            $order->paid_amount = $received;
            $order->balance_amount = max(0.0, round($saleTotal - $received, 2));
            $order->change_amount = 0.0;
            $order->payment_logs = $logs;
            $order->save();

            return ['error' => null];
        });

        if (!empty($txResult['error'])) {
            return response()->json([
                'status' => false,
                'message' => $txResult['error'],
            ], 422);
        }

        $freshOrder = $order->fresh(['items', 'customer']);
        self::attachOrderItemStock(collect([$freshOrder]));

        return response()->json([
            'status' => true,
            'message' => 'Payment updated successfully.',
            'data' => $freshOrder,
        ]);
    }

    public function addItemsToOrder(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required',
            'items.*.qty' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $order = PosOrder::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            $lastClosingAt = DB::table('pos_end_of_day_closings')
                ->where('business_id', $business->id)
                ->max('created_at');
            $orderRefTime = $order->completed_at ?: $order->updated_at ?: $order->created_at;
            if ($lastClosingAt && $orderRefTime && strtotime((string) $orderRefTime) <= strtotime((string) $lastClosingAt)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Items cannot be added after daily closing has been submitted.',
                ], 422);
            }
        }

        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'payment_logs')) {
            DB::statement('ALTER TABLE pos_orders ADD COLUMN IF NOT EXISTS payment_logs JSONB NULL');
        }

        $txResult = DB::transaction(function () use ($request, $order) {
            foreach ($request->input('items', []) as $itData) {
                $txType = in_array($itData['transaction_type'] ?? 'sale', ['sale', 'return', 'trade_in', 'replace'], true)
                    ? $itData['transaction_type']
                    : 'sale';
                $qty = max(1, (int) ($itData['qty'] ?? 1));
                $unitPrice = max(0.0, round((float) ($itData['unit_price'] ?? 0), 2));
                $discount = max(0.0, round((float) ($itData['discount_amount'] ?? 0), 2));
                $gross = round($unitPrice * $qty, 2);
                $discount = min($gross, $discount);
                $lineTotal = max(0.0, round($gross - $discount, 2));

                $productId = $itData['product_id'] ?? null;
                $variationId = $itData['variation_id'] ?? null;

                if ($txType === 'sale' || $txType === 'replace') {
                    $stockErr = $this->adjustProductStock($productId, $variationId, -$qty, 'sale');
                    if ($stockErr !== null) {
                        return ['error' => $stockErr];
                    }
                } elseif ($txType === 'return') {
                    $this->adjustProductStock($productId, $variationId, $qty, 'sale');
                }

                PosOrderItem::create([
                    'pos_order_id' => $order->id,
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'transaction_type' => $txType,
                    'product_name' => (string) ($itData['product_name'] ?? 'Item'),
                    'sku' => $itData['sku'] ?? null,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_amount' => $discount,
                    'discount_type' => 'flat',
                    'line_total' => $lineTotal,
                    'imei_serial_no' => !empty($itData['imei_serial_no']) ? trim((string) $itData['imei_serial_no']) : null,
                    'notes' => !empty($itData['notes']) ? trim((string) $itData['notes']) : null,
                ]);
            }

            $this->recalculateMixedOrderTotals($order);

            return ['error' => null];
        });

        if (!empty($txResult['error'])) {
            return response()->json([
                'status' => false,
                'message' => $txResult['error'],
            ], 422);
        }

        $freshOrder = $order->fresh(['items', 'customer']);
        self::attachOrderItemStock(collect([$freshOrder]));

        return response()->json([
            'status' => true,
            'message' => 'Items added to order successfully.',
            'data' => $freshOrder,
        ]);
    }

    public function sendReceiptEmail(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'email' => 'required|email|max:255',
            'receipt_url' => 'nullable|string|max:1000',
            'customer_id' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $order = PosOrder::with(['items', 'customer'])
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        $toEmail = trim((string) $request->input('email'));
        $receiptUrl = trim((string) $request->input('receipt_url', ''));
        $bizName = $business->business_name ?? $business->name ?? 'Store';
        $orderNo = $order->order_no ?: $order->id;
        $totalFormatted = number_format((float) ($order->total_amount ?? 0), 2);
        $paidFormatted = number_format((float) ($order->paid_amount ?? 0), 2);
        $balanceFormatted = number_format((float) ($order->balance_amount ?? 0), 2);

        $itemsHtml = '';
        foreach ($order->items as $it) {
            $name = e((string) ($it->product_name ?? 'Item'));
            $qty = (int) ($it->qty ?? 1);
            $lineTotal = number_format((float) ($it->line_total ?? 0), 2);
            $itemsHtml .= "<tr><td style='padding:6px 0;border-bottom:1px solid #e2e8f0;'>{$name} x {$qty}</td><td style='padding:6px 0;border-bottom:1px solid #e2e8f0;text-align:right;'>{$lineTotal}</td></tr>";
        }

        $linkHtml = $receiptUrl !== ''
            ? "<p style='margin-top:16px;'><a href='" . e($receiptUrl) . "' style='display:inline-block;padding:10px 18px;background:#0f172a;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:600;'>View Full Receipt</a></p>"
            : '';

        $html = "
            <div style='font-family:Segoe UI,Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;border-radius:12px;color:#0f172a;'>
                <h2 style='margin:0 0 6px;'>" . e($bizName) . "</h2>
                <p style='margin:0 0 16px;color:#64748b;font-size:13px;'>Receipt #" . e($orderNo) . "</p>
                <table style='width:100%;border-collapse:collapse;font-size:13px;'>
                    {$itemsHtml}
                    <tr><td style='padding:8px 0;font-weight:700;'>Total</td><td style='padding:8px 0;text-align:right;font-weight:700;'>{$totalFormatted}</td></tr>
                    <tr><td style='padding:4px 0;color:#475569;'>Paid</td><td style='padding:4px 0;text-align:right;'>{$paidFormatted}</td></tr>
                    <tr><td style='padding:4px 0;color:#b91c1c;'>Balance</td><td style='padding:4px 0;text-align:right;color:#b91c1c;'>{$balanceFormatted}</td></tr>
                </table>
                {$linkHtml}
                <p style='margin-top:18px;font-size:12px;color:#64748b;'>Thank you for your order!</p>
            </div>
        ";

        try {
            \Illuminate\Support\Facades\Mail::html($html, function ($message) use ($toEmail, $bizName, $orderNo) {
                $message->to($toEmail)
                    ->subject("Receipt #{$orderNo} - {$bizName}");
            });
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to send email: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'status' => true,
            'message' => "Receipt emailed to {$toEmail}.",
        ]);
    }

    public function voidCreditOrder(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:500',
            'cash_refund' => 'nullable|numeric|min:0',
            'card_refund' => 'nullable|numeric|min:0',
            'bank_refund' => 'nullable|numeric|min:0',
            'gift_card_refund' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $order = PosOrder::with(['items', 'customer'])
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            $lastClosingAt = DB::table('pos_end_of_day_closings')
                ->where('business_id', $business->id)
                ->max('created_at');
            $orderRefTime = $order->completed_at ?: $order->updated_at ?: $order->created_at;
            if ($lastClosingAt && $orderRefTime && strtotime((string) $orderRefTime) <= strtotime((string) $lastClosingAt)) {
                return response()->json([
                    'status' => false,
                    'message' => 'A credit order cannot be voided after its daily closing has been submitted.',
                ], 422);
            }
        }

        $received = round((float) ($order->paid_amount ?? ((float) ($order->cash_paid ?? 0) + (float) ($order->card_paid ?? 0) + (float) ($order->bank_paid ?? 0))), 2);
        $cashRefund = round((float) $request->input('cash_refund', 0), 2);
        $cardRefund = round((float) $request->input('card_refund', 0), 2);
        $bankRefund = round((float) $request->input('bank_refund', 0), 2);
        $giftCardRefund = round((float) $request->input('gift_card_refund', 0), 2);
        $refundSum = round($cashRefund + $cardRefund + $bankRefund + $giftCardRefund, 2);

        if ($received > 0 && abs($refundSum - $received) > 0.01) {
            return response()->json([
                'status' => false,
                'message' => 'Refund breakdown must equal the total amount received.',
            ], 422);
        }

        $reason = trim((string) $request->input('reason'));
        $user = $request->user();
        $staffName = $this->resolveUserName($user, $business);

        $returnOrder = DB::transaction(function () use ($order, $business, $received, $cashRefund, $cardRefund, $bankRefund, $reason, $user, $staffName) {
            foreach ($order->items as $item) {
                $qty = max(1, (int) ($item->qty ?? 1));
                $txType = (string) ($item->transaction_type ?? 'sale');
                if ($txType === 'sale' || $txType === 'replace') {
                    $this->adjustProductStock($item->product_id, $item->variation_id, $qty, 'sale');
                    $this->restorePurchaseOrderStock($item->product_id, $item->variation_id, $qty, $item->imei_serial_no);
                } elseif ($txType === 'return') {
                    $this->adjustProductStock($item->product_id, $item->variation_id, -$qty, 'sale');
                }
            }

            $origTotal = round((float) ($order->total_amount ?? 0), 2);
            $createdReturn = PosOrder::create([
                'business_id' => $business->id,
                'parent_order_id' => $order->id,
                'order_no' => $this->generateOrderNo($business),
                'status' => 'completed',
                'origin_status' => 'completed',
                'transaction_type' => 'return',
                'customer_id' => $order->customer_id,
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'subtotal' => $origTotal,
                'discount_amount' => 0,
                'order_discount_amount' => 0,
                'tax_amount' => 0,
                'total_amount' => $origTotal,
                'paid_amount' => $received,
                'balance_amount' => 0,
                'cash_paid' => $cashRefund,
                'card_paid' => $cardRefund,
                'bank_paid' => $bankRefund,
                'change_amount' => 0,
                'notes' => "Void credit order #{$order->order_no}: {$reason}",
                'created_by' => $user?->id,
                'created_by_name' => $staffName,
                'served_by' => $user?->id,
                'served_by_name' => $staffName,
                'completed_at' => now(),
                'is_deleted' => false,
            ]);

            if ($order->items->isNotEmpty()) {
                foreach ($order->items as $item) {
                    PosOrderItem::create([
                        'pos_order_id' => $createdReturn->id,
                        'product_id' => $item->product_id,
                        'variation_id' => $item->variation_id,
                        'transaction_type' => 'return',
                        'product_name' => $item->product_name,
                        'sku' => $item->sku,
                        'qty' => max(1, (int) ($item->qty ?? 1)),
                        'unit_price' => (float) ($item->unit_price ?? 0),
                        'discount_amount' => (float) ($item->discount_amount ?? 0),
                        'discount_type' => $item->discount_type ?? 'flat',
                        'line_total' => (float) ($item->line_total ?? 0),
                        'imei_serial_no' => $item->imei_serial_no,
                        'notes' => $reason,
                    ]);
                }
            } else {
                PosOrderItem::create([
                    'pos_order_id' => $createdReturn->id,
                    'product_id' => null,
                    'variation_id' => null,
                    'transaction_type' => 'return',
                    'product_name' => "Void credit order #{$order->order_no}",
                    'sku' => null,
                    'qty' => 1,
                    'unit_price' => $origTotal,
                    'discount_amount' => 0,
                    'discount_type' => 'flat',
                    'line_total' => $origTotal,
                    'notes' => $reason,
                ]);
            }

            $order->balance_amount = 0;
            $order->notes = trim(($order->notes ? $order->notes . "\n" : '') . "Voided: {$reason}");
            $order->save();

            return $createdReturn;
        });

        return response()->json([
            'status' => true,
            'message' => 'Credit order voided successfully.',
            'data' => [
                'voided_order_id' => $order->id,
                'return_order' => $returnOrder,
            ],
        ]);
    }

    public function toggleReturnInStorePayment(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureOrderOriginStatusColumn();

        $order = PosOrder::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        $nextValue = $request->has('in_store_payment')
            ? filter_var($request->input('in_store_payment'), FILTER_VALIDATE_BOOLEAN)
            : !((bool) ($order->in_store_payment ?? true));

        $order->timestamps = false;
        $order->in_store_payment = $nextValue;
        $order->save();

        return response()->json([
            'status' => true,
            'message' => $nextValue
                ? 'In-store payment deduction enabled.'
                : 'In-store payment deduction removed.',
            'data' => [
                'id' => $order->id,
                'in_store_payment' => (bool) $order->in_store_payment,
            ],
        ]);
    }

    public function createReturnOrder(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureOrderOriginStatusColumn();

        $order = PosOrder::with(['items', 'customer'])
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Sale order not found.'], 404);
        }

        $requestedItems = $request->input('items', []);
        if (!is_array($requestedItems) || empty($requestedItems)) {
            return response()->json(['status' => false, 'message' => 'Please select at least one item to return.'], 422);
        }

        $cashRefund = max(0, round((float) $request->input('cash_refund', 0), 2));
        $cardRefund = max(0, round((float) $request->input('card_refund', 0), 2));
        $bankRefund = max(0, round((float) $request->input('bank_refund', 0), 2));
        $paidTotal = round($cashRefund + $cardRefund + $bankRefund, 2);
        $inStorePayment = $request->has('in_store_payment')
            ? filter_var($request->input('in_store_payment'), FILTER_VALIDATE_BOOLEAN)
            : true;

        $customerId = $request->input('customer_id') ?: $order->customer_id;
        $customerName = $order->customer_name;
        $customerPhone = $order->customer_phone;
        if ($customerId && (string) $customerId !== (string) $order->customer_id) {
            $cust = \App\Models\PosCustomer::find($customerId);
            if ($cust) {
                $customerName = $cust->full_name ?: $customerName;
                $customerPhone = $cust->mobile_number
                    ? trim(($cust->mobile_code ?? '') . ' ' . $cust->mobile_number)
                    : $customerPhone;
            }
        }

        $user = $request->user();
        $staffName = $user
            ? (trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? 'Staff'))
            : 'Staff';

        $origItemsById = $order->items->keyBy('id');
        $returnLines = [];
        $subtotal = 0.0;
        $discountTotal = 0.0;

        foreach ($requestedItems as $reqItem) {
            $origId = $reqItem['order_item_id'] ?? null;
            $qty = max(1, (int) ($reqItem['qty'] ?? 1));
            $orig = $origId ? $origItemsById->get($origId) : null;
            if (!$orig) {
                continue;
            }
            $maxQty = max(1, (int) ($orig->qty ?? 1));
            if ($qty > $maxQty) {
                $qty = $maxQty;
            }

            $unitPrice = (float) ($orig->unit_price ?? 0);
            $origDiscPerUnit = ((float) ($orig->discount_amount ?? 0)) / $maxQty;
            $lineDisc = round($origDiscPerUnit * $qty, 2);
            $lineGross = round($unitPrice * $qty, 2);
            $lineNet = round(max(0, $lineGross - $lineDisc), 2);

            $subtotal += $lineNet;
            $discountTotal += $lineDisc;

            $returnLines[] = [
                'orig' => $orig,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'discount_amount' => $lineDisc,
                'line_total' => $lineNet,
            ];
        }

        if (empty($returnLines)) {
            return response()->json(['status' => false, 'message' => 'No valid items selected for return.'], 422);
        }

        $subtotal = round($subtotal, 2);
        $discountTotal = round($discountTotal, 2);

        $returnOrder = DB::transaction(function () use (
            $business,
            $order,
            $user,
            $staffName,
            $customerId,
            $customerName,
            $customerPhone,
            $subtotal,
            $discountTotal,
            $paidTotal,
            $cashRefund,
            $cardRefund,
            $bankRefund,
            $inStorePayment,
            $returnLines
        ) {
            $created = PosOrder::create([
                'business_id' => $business->id,
                'parent_order_id' => $order->id,
                'order_no' => $this->generateOrderNo($business),
                'status' => 'completed',
                'origin_status' => 'completed',
                'transaction_type' => 'return',
                'in_store_payment' => $inStorePayment,
                'customer_id' => $customerId,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'subtotal' => $subtotal,
                'discount_amount' => $discountTotal,
                'order_discount_amount' => 0,
                'tax_amount' => 0,
                'total_amount' => $subtotal,
                'paid_amount' => $paidTotal,
                'balance_amount' => 0,
                'cash_paid' => $cashRefund,
                'card_paid' => $cardRefund,
                'bank_paid' => $bankRefund,
                'change_amount' => 0,
                'notes' => 'Return Order Successful',
                'created_by' => $user?->id,
                'created_by_name' => $staffName,
                'served_by' => $user?->id,
                'served_by_name' => $staffName,
                'completed_at' => now(),
                'is_deleted' => false,
            ]);

            foreach ($returnLines as $line) {
                $orig = $line['orig'];
                PosOrderItem::create([
                    'pos_order_id' => $created->id,
                    'product_id' => $orig->product_id,
                    'variation_id' => $orig->variation_id,
                    'product_name' => $orig->product_name,
                    'product_type' => $orig->product_type,
                    'transaction_type' => 'return',
                    'imei_serial_no' => $orig->imei_serial_no,
                    'description' => $orig->description,
                    'qty' => $line['qty'],
                    'unit_price' => $line['unit_price'],
                    'discount_amount' => $line['discount_amount'],
                    'line_total' => $line['line_total'],
                ]);

                $this->adjustProductStock(
                    $orig->product_id,
                    $orig->variation_id,
                    (int) $line['qty'],
                    'sale'
                );
                $this->restorePurchaseOrderStock(
                    $orig->product_id,
                    $orig->variation_id,
                    (int) $line['qty'],
                    $orig->imei_serial_no
                );
            }

            return $created->load(['items', 'customer']);
        });

        return response()->json([
            'status' => true,
            'message' => 'Return order created successfully.',
            'data' => $returnOrder,
        ]);
    }

    public function removeOrderItem(Request $request, $id, $itemId)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $order = PosOrder::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            $lastClosingAt = DB::table('pos_end_of_day_closings')
                ->where('business_id', $business->id)
                ->max('created_at');
            $orderRefTime = $order->completed_at ?: $order->updated_at ?: $order->created_at;
            if ($lastClosingAt && $orderRefTime && strtotime((string) $orderRefTime) <= strtotime((string) $lastClosingAt)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Items cannot be removed after daily closing has been submitted.',
                ], 422);
            }
        }

        $txResult = DB::transaction(function () use ($order, $itemId) {
            $itemCount = $order->items()->count();
            if ($itemCount <= 1) {
                return ['error' => 'Cannot remove the last item from an order.'];
            }

            $item = $order->items()->where('id', $itemId)->first();
            if (!$item) {
                return ['error' => 'Order item not found.'];
            }

            $qty = max(1, (int) ($item->qty ?? 1));
            $txType = (string) ($item->transaction_type ?? 'sale');
            if ($txType === 'sale' || $txType === 'replace') {
                $this->adjustProductStock($item->product_id, $item->variation_id, $qty, 'sale');
            } elseif ($txType === 'return') {
                $this->adjustProductStock($item->product_id, $item->variation_id, -$qty, 'sale');
            }

            $item->delete();
            $this->recalculateMixedOrderTotals($order);

            return ['error' => null];
        });

        if (!empty($txResult['error'])) {
            return response()->json([
                'status' => false,
                'message' => $txResult['error'],
            ], 422);
        }

        $freshOrder = $order->fresh(['items', 'customer']);
        self::attachOrderItemStock(collect([$freshOrder]));

        return response()->json([
            'status' => true,
            'message' => 'Item removed from order successfully.',
            'data' => $freshOrder,
        ]);
    }

    public function getPublicReceipt(Request $request, $identifier)
    {
        $identifier = trim((string) $identifier);
        if ($identifier === '') {
            return response()->json(['status' => false, 'message' => 'Receipt identifier is required.'], 422);
        }

        $isUuid = \Illuminate\Support\Str::isUuid($identifier);
        $findInCurrentSchema = function () use ($identifier, $isUuid) {
            $q = PosOrder::with(['items', 'customer'])->where('is_deleted', false);
            $q->where(function ($sub) use ($identifier, $isUuid) {
                $sub->where('order_no', $identifier);
                if ($isUuid) {
                    $sub->orWhere('id', $identifier);
                }
            });
            return $q->first();
        };

        $order = $findInCurrentSchema();

        if (!$order) {
            try {
                $schemas = DB::table('information_schema.tables')
                    ->where('table_name', 'pos_orders')
                    ->pluck('table_schema')
                    ->unique()
                    ->values();
                foreach ($schemas as $schema) {
                    if (!preg_match('/^[a-zA-Z0-9_]+$/', (string) $schema)) {
                        continue;
                    }
                    DB::statement("SET search_path TO {$schema}, public");
                    $order = $findInCurrentSchema();
                    if ($order) {
                        break;
                    }
                }
            } catch (\Throwable $e) {
                // Keep resilient
            }
        }

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Receipt not found.'], 404);
        }

        $business = null;
        if (!empty($order->business_id)) {
            $business = \App\Models\Business::find($order->business_id);
        }

        return response()->json([
            'status' => true,
            'data' => [
                'order' => $order,
                'business' => $business ? [
                    'id' => $business->id,
                    'name' => $business->business_name ?? $business->name,
                    'business_name' => $business->business_name ?? $business->name,
                    'address' => $business->address,
                    'post_code' => $business->post_code ?? $business->postcode ?? $business->zip_code ?? null,
                    'postcode' => $business->post_code ?? $business->postcode ?? $business->zip_code ?? null,
                    'phone' => $business->phone ?? $business->tel ?? $business->mobile_number ?? null,
                    'mobile_country_code' => $business->mobile_country_code ?? null,
                    'mobile_no' => $business->mobile_no ?? null,
                    'currency' => $business->currency ?? null,
                    'timezone' => $business->timezone ?? null,
                ] : null,
            ],
        ]);
    }

    private function recalculateMixedOrderTotals(PosOrder $order): void
    {
        $order->load('items');
        $newSub = 0.0;
        $newItemDisc = 0.0;
        $netTotal = 0.0;
        foreach ($order->items as $oi) {
            $oiGross = round((float) ($oi->unit_price ?? 0) * (int) ($oi->qty ?? 1), 2);
            $oiDisc = round((float) ($oi->discount_amount ?? 0), 2);
            $oiLine = round((float) ($oi->line_total ?? max(0, $oiGross - $oiDisc)), 2);
            if (in_array($oi->transaction_type, ['return', 'trade_in'], true)) {
                $netTotal -= $oiLine;
            } else {
                $newSub += $oiGross;
                $newItemDisc += $oiDisc;
                $netTotal += $oiLine;
            }
        }

        $order->subtotal = round($newSub, 2);
        $order->discount_amount = round($newItemDisc, 2);
        $saleTotal = max(0.0, round($netTotal - (float) ($order->order_discount_amount ?? 0), 2));
        $order->total_amount = $saleTotal;
        $paid = round((float) ($order->paid_amount ?? 0), 2);
        $order->balance_amount = max(0.0, round($saleTotal - $paid, 2));
        $order->change_amount = max(0.0, round($paid - $saleTotal, 2));
        $order->save();
    }

    public function uploadOrderDocuments(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureOrderOriginStatusColumn();

        $order = PosOrder::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'files' => 'required|array|min:1',
            'files.*' => 'file|mimes:jpg,jpeg,png,webp,gif,pdf|max:10240',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $existing = is_array($order->documents) ? $order->documents : [];
        foreach ($request->file('files', []) as $file) {
            $path = $file->store('pos_documents', 'public');
            $existing[] = [
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'name' => $file->getClientOriginalName(),
                'path' => $path,
                'url' => asset('storage/' . $path),
                'mime_type' => $file->getClientMimeType(),
                'created_at' => now()->toIso8601String(),
            ];
        }

        $order->documents = array_values($existing);
        $order->save();

        return response()->json([
            'status' => true,
            'message' => 'Documents uploaded successfully.',
            'data' => $order->fresh('items'),
        ]);
    }

    public function deleteOrderDocument(Request $request, $id, $docId)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureOrderOriginStatusColumn();

        $order = PosOrder::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$order) {
            return response()->json(['status' => false, 'message' => 'Order not found.'], 404);
        }

        $existing = is_array($order->documents) ? $order->documents : [];
        $remaining = [];
        foreach ($existing as $doc) {
            if ((string) ($doc['id'] ?? '') === (string) $docId) {
                if (!empty($doc['path'])) {
                    \Illuminate\Support\Facades\Storage::disk('public')->delete($doc['path']);
                }
                continue;
            }
            $remaining[] = $doc;
        }

        $order->documents = array_values($remaining);
        $order->save();

        return response()->json([
            'status' => true,
            'message' => 'Document deleted.',
            'data' => $order->fresh('items'),
        ]);
    }

    private function restorePurchaseOrderStock(?string $productId, ?string $variationId, int $qty, ?string $imeiSerialNo = null): void
    {
        $targetProductId = (string) ($variationId ?: $productId);
        if ($targetProductId === '' || $qty <= 0) {
            return;
        }

        $rawSerial = trim((string) ($imeiSerialNo ?? ''));
        if ($rawSerial !== '') {
            $cleanSerial = preg_replace('/^(IMEI No|Serial No)\s*:\s*/i', '', $rawSerial);
            $matchedRow = DB::table('purchase_order_items')
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                ->where('purchase_orders.is_deleted', false)
                ->where('purchase_orders.status', 'completed')
                ->where('purchase_order_items.product_id', $targetProductId)
                ->where('purchase_order_items.imei_serial_no', 'ilike', "%{$cleanSerial}%")
                ->orderBy('purchase_order_items.created_at', 'desc')
                ->select('purchase_order_items.id', 'purchase_order_items.received_quantity', 'purchase_order_items.quantity')
                ->first();

            if ($matchedRow) {
                $maxQty = max(1, (int) ($matchedRow->quantity ?? 1));
                $nextReceived = min($maxQty, max(0, (int) ($matchedRow->received_quantity ?? 0)) + $qty);
                DB::table('purchase_order_items')
                    ->where('id', $matchedRow->id)
                    ->update([
                        'received_quantity' => $nextReceived,
                        'updated_at' => now(),
                    ]);
                return;
            }
        }

        $latestRow = DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_orders.is_deleted', false)
            ->where('purchase_orders.status', 'completed')
            ->where('purchase_order_items.product_id', $targetProductId)
            ->orderBy('purchase_order_items.created_at', 'desc')
            ->select('purchase_order_items.id', 'purchase_order_items.received_quantity', 'purchase_order_items.quantity')
            ->first();

        if ($latestRow) {
            $maxQty = max(1, (int) ($latestRow->quantity ?? 1));
            $nextReceived = min($maxQty, max(0, (int) ($latestRow->received_quantity ?? 0)) + $qty);
            DB::table('purchase_order_items')
                ->where('id', $latestRow->id)
                ->update([
                    'received_quantity' => $nextReceived,
                    'updated_at' => now(),
                ]);
        }
    }

    private function deductPurchaseOrderStock(PosOrder $order): void
    {
        $items = $order->items()->get();
        foreach ($items as $it) {
            if (!$this->shouldAffectStock((string) ($it->transaction_type ?? 'sale'))) {
                continue;
            }
            $targetProductId = (string) ($it->variation_id ?: $it->product_id);
            $toDeduct = max(0, (int) $it->qty);
            if ($targetProductId === '' || $toDeduct <= 0) {
                continue;
            }

            $rawSerial = trim((string) ($it->imei_serial_no ?? ''));
            if ($rawSerial !== '') {
                $cleanSerial = preg_replace('/^(IMEI No|Serial No)\s*:\s*/i', '', $rawSerial);
                $matchedRow = DB::table('purchase_order_items')
                    ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                    ->where('purchase_orders.is_deleted', false)
                    ->where('purchase_orders.status', 'completed')
                    ->where('purchase_order_items.product_id', $targetProductId)
                    ->where('purchase_order_items.received_quantity', '>', 0)
                    ->where('purchase_order_items.imei_serial_no', 'ilike', "%{$cleanSerial}%")
                    ->orderBy('purchase_order_items.created_at', 'asc')
                    ->select('purchase_order_items.id', 'purchase_order_items.received_quantity')
                    ->first();

                if ($matchedRow) {
                    $take = min((int) $matchedRow->received_quantity, $toDeduct);
                    DB::table('purchase_order_items')
                        ->where('id', $matchedRow->id)
                        ->update([
                            'received_quantity' => max(0, (int) $matchedRow->received_quantity - $take),
                            'updated_at' => now(),
                        ]);
                    $toDeduct -= $take;
                }
            }

            if ($toDeduct <= 0) {
                continue;
            }

            $poRows = DB::table('purchase_order_items')
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                ->where('purchase_orders.is_deleted', false)
                ->where('purchase_orders.status', 'completed')
                ->where('purchase_order_items.product_id', $targetProductId)
                ->where('purchase_order_items.received_quantity', '>', 0)
                ->orderBy('purchase_order_items.created_at', 'asc')
                ->select('purchase_order_items.id', 'purchase_order_items.received_quantity')
                ->get();

            foreach ($poRows as $poRow) {
                if ($toDeduct <= 0) {
                    break;
                }
                $avail = (int) $poRow->received_quantity;
                $take = min($avail, $toDeduct);
                if ($take > 0) {
                    DB::table('purchase_order_items')
                        ->where('id', $poRow->id)
                        ->update([
                            'received_quantity' => max(0, $avail - $take),
                            'updated_at' => now(),
                        ]);
                    $toDeduct -= $take;
                }
            }
        }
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

        $this->ensureOrderOriginStatusColumn();
        $targetStatus = $request->input('status');
        $cart->cash_paid = $cash;
        $cart->card_paid = $card;
        $cart->bank_paid = $bank;
        $cart->paid_amount = $received;
        $cart->change_amount = $change;
        $cart->balance_amount = $balance;
        $cart->status = $targetStatus;
        $cart->origin_status = $targetStatus;
        if ($request->has('process_stage_id')) {
            $cart->process_stage_id = $request->input('process_stage_id') ?: null;
        }
        if ($request->has('process_stage_name')) {
            $cart->process_stage_name = $request->input('process_stage_name') ?: null;
        }
        if ($request->has('order_type_id')) {
            $cart->order_type_id = $request->input('order_type_id') ?: null;
        }
        if ($request->has('order_type_name')) {
            $cart->order_type_name = $request->input('order_type_name') ?: null;
        }
        $cart->served_by = $user?->id;
        $cart->served_by_name = $this->resolveUserName($user, $business);

        if ($request->has('notes')) {
            $cart->notes = $request->input('notes') ?: null;
        }
        if ($request->filled('customer_name')) {
            $custNameInput = trim((string) $request->input('customer_name'));
            $cart->customer_name = $custNameInput;
            $matchedCust = \App\Models\PosCustomer::where('business_id', $business->id)
                ->where('is_deleted', false)
                ->whereRaw('LOWER(TRIM(full_name)) = LOWER(TRIM(?))', [$custNameInput])
                ->first();
            if ($matchedCust) {
                $cart->customer_id = $matchedCust->id;
            }
        } elseif ($request->has('customer_name') && $request->input('customer_name') === null) {
            $cart->customer_id = null;
            $cart->customer_name = null;
            $cart->customer_phone = null;
        }
        if ($request->filled('customer_phone')) {
            $cart->customer_phone = $request->input('customer_phone');
        }
        if ($targetStatus === 'completed') {
            if ($cart->balance_amount > 0 && empty($cart->customer_id) && empty($cart->customer_name)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please Add customer details to complete order on credit!',
                ], 422);
            }
            $cart->completed_at = now();
            $this->deductPurchaseOrderStock($cart);
        }

        $initialRemark = trim((string) $request->input('remarks', ''));
        $initialPaid = round((float) ($cart->cash_paid ?? 0) + (float) ($cart->card_paid ?? 0) + (float) ($cart->bank_paid ?? 0), 2);
        if ($initialPaid > 0 || $initialRemark !== '') {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'payment_logs')) {
                DB::statement('ALTER TABLE pos_orders ADD COLUMN IF NOT EXISTS payment_logs JSONB NULL');
            }
            $existingLogs = is_array($cart->payment_logs ?? null) ? $cart->payment_logs : [];
            $existingLogs[] = [
                'id' => (string) Str::uuid(),
                'date' => now()->toIso8601String(),
                'cash_paid' => round((float) ($cart->cash_paid ?? 0), 2),
                'card_paid' => round((float) ($cart->card_paid ?? 0), 2),
                'bank_paid' => round((float) ($cart->bank_paid ?? 0), 2),
                'amount' => $initialPaid,
                'remarks' => $initialRemark,
            ];
            $cart->payment_logs = $existingLogs;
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
                $table->string('business_id', 64)->nullable()->index();
                $table->string('user_id', 64)->nullable();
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
                $table->string('business_closing_id', 64)->nullable()->index();
                $table->timestamps();
            });
            return;
        }

        if (!\Illuminate\Support\Facades\Schema::hasColumn('pos_end_of_day_closings', 'business_closing_id')) {
            \Illuminate\Support\Facades\Schema::table('pos_end_of_day_closings', function ($table) {
                $table->string('business_closing_id', 64)->nullable()->index();
            });
        }

        // Migrate legacy uuid columns to varchar(64) so integer business_id / user_id values work cleanly
        try {
            $colType = DB::table('information_schema.columns')
                ->where('table_name', 'pos_end_of_day_closings')
                ->where('column_name', 'business_id')
                ->value('data_type');
            if ($colType === 'uuid') {
                DB::statement('ALTER TABLE pos_end_of_day_closings ALTER COLUMN business_id TYPE VARCHAR(64) USING business_id::text');
                DB::statement('ALTER TABLE pos_end_of_day_closings ALTER COLUMN user_id TYPE VARCHAR(64) USING user_id::text');
            }
        } catch (\Throwable $e) {
            // Ignore if already converted or non-pgsql driver
        }
    }

    private function buildEndOfDayData($business, ?string $dateStr, ?int $tzOffsetMinutes = null): array
    {
        $submittedClosings = [];
        $lastClosing = null;
        if (\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            $this->ensureEndOfDayTable();
            if ($dateStr !== null && $dateStr !== '') {
                $rows = DB::table('pos_end_of_day_closings')
                    ->where('business_id', (string) $business->id)
                    ->whereDate('closing_date', $dateStr)
                    ->orderBy('created_at', 'asc')
                    ->get();

                foreach ($rows as $idx => $row) {
                    $decoded = !empty($row->summary_snapshot) ? json_decode($row->summary_snapshot, true) : null;
                    $submittedClosings[] = [
                        'id' => $row->id,
                        'closing_number' => $idx + 1,
                        'user_name' => $row->user_name ?? 'Staff',
                        'closing_date' => $row->closing_date,
                        'created_at' => $row->created_at ? \Carbon\Carbon::parse($row->created_at, config('app.timezone', 'UTC'))->toIso8601String() : null,
                        'actual_cash' => (float) ($row->actual_cash ?? 0),
                        'actual_card' => (float) ($row->actual_card ?? 0),
                        'actual_bank' => (float) ($row->actual_bank ?? 0),
                        'expected_cash' => (float) ($row->expected_cash ?? 0),
                        'expected_card' => (float) ($row->expected_card ?? 0),
                        'expected_bank' => (float) ($row->expected_bank ?? 0),
                        'variance_total' => (float) ($row->variance_total ?? 0),
                        'snapshot' => is_array($decoded) ? $decoded : null,
                    ];
                }
            }

            $lastClosing = DB::table('pos_end_of_day_closings')
                ->where('business_id', (string) $business->id)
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
        $itemDiscountTotal = 0.0;
        $orderDiscountTotal = 0.0;
        $retTradeCash = 0.0;
        $retTradeCard = 0.0;
        $retTradeBank = 0.0;

        $categorySales = [];
        $serializedItems = [];
        $productIds = [];
        foreach ($orders as $order) {
            $receivedCash += (float) ($order->cash_paid ?? 0);
            $receivedCard += (float) ($order->card_paid ?? 0);
            $receivedBank += (float) ($order->bank_paid ?? 0);
            $totalSale += (float) ($order->total_amount ?? 0);
            $dueBalance += max(0.0, (float) ($order->balance_amount ?? 0));
            $orderDiscountTotal += (float) ($order->order_discount_amount ?? 0);

            $orderItemDisc = 0.0;
            foreach ($order->items as $item) {
                $orderItemDisc += (float) ($item->discount ?? 0);
                if ($item->product_id) {
                    $productIds[] = (string) $item->product_id;
                }
                if ($item->variation_id) {
                    $productIds[] = (string) $item->variation_id;
                }
            }
            $itemDiscountTotal += ($order->discount_amount !== null) ? (float) $order->discount_amount : $orderItemDisc;
        }

        $productCategoriesById = [];
        $productIsSerializedById = [];
        $productIds = array_values(array_unique($productIds));
        if (!empty($productIds)) {
            $prods = \App\Models\Product::with('category')
                ->whereIn('id', $productIds)
                ->get(['id', 'category_id', 'parent_product_id', 'is_serialized']);
            foreach ($prods as $pr) {
                $catTitle = optional($pr->category)->title ?: 'Uncategorized';
                $productCategoriesById[(string) $pr->id] = $catTitle;
                $productIsSerializedById[(string) $pr->id] = (bool) ($pr->is_serialized ?? false);
            }
        }

        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $isProdSerialized = $productIsSerializedById[(string) ($item->variation_id ?: $item->product_id)]
                    ?? $productIsSerializedById[(string) $item->product_id]
                    ?? false;
                if ($isProdSerialized && !empty($item->imei_serial_no)) {
                    $serializedItems[] = [
                        'name' => $item->product_name ?: 'Item',
                        'imei_serial_no' => (string) $item->imei_serial_no,
                        'price' => round((float) ($item->line_total ?? ((float) ($item->unit_price ?? 0) * (int) ($item->qty ?? 1))), 2),
                    ];
                }
                $tx = strtolower((string) ($item->transaction_type ?? 'sale'));
                $amt = abs((float) ($item->line_total ?? ((float) ($item->unit_price ?? 0) * (int) ($item->qty ?? 1))));
                if (in_array($tx, ['return', 'trade'], true)) {
                    if ($tx === 'return' && $order->in_store_payment === false) {
                        continue;
                    }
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

        $inStoreCash = 0.0;
        $inStoreCard = 0.0;
        $inStoreBank = 0.0;
        $reserveSupCash = 0.0;
        $reserveSupCard = 0.0;
        $reserveSupBank = 0.0;
        $supplierSalesItems = [];
        $supplierReserveItems = [];

        if (\Illuminate\Support\Facades\Schema::hasTable('supplier_ledgers')) {
            $ownerId = $this->activeBusinessId() ?: (string) ($business->owner_id ?? '');
            if ($ownerId !== '') {
                $supLedgerQuery = $this->scopeTenantBusiness(
                    \App\Models\SupplierLedger::with('supplier')
                        ->where('business_id', $ownerId)
                        ->where('transaction_type', 'payment')
                        ->where('is_deleted', false),
                    'supplier_ledgers'
                );
                if ($lastClosing && !empty($lastClosing->created_at)) {
                    $supLedgerQuery->where('created_at', '>', $lastClosing->created_at);
                }
                $supPayments = $supLedgerQuery->get();

                foreach ($supPayments as $sp) {
                    $amt = (float) ($sp->payment_amount ?? 0);
                    if ($amt <= 0) {
                        continue;
                    }
                    $ptype = strtolower(trim((string) ($sp->payment_type ?? 'cash')));
                    $supName = optional($sp->supplier)->supplier_name
                        ?: (optional($sp->supplier)->full_name ?: 'Supplier');
                    $supKey = (string) ($sp->supplier_id ?: $supName);

                    if ($sp->use_pos_balance) {
                        if (str_contains($ptype, 'card')) {
                            $inStoreCard += $amt;
                        } elseif (str_contains($ptype, 'bank')) {
                            $inStoreBank += $amt;
                        } else {
                            $inStoreCash += $amt;
                        }
                        if (!isset($supplierSalesItems[$supKey])) {
                            $supplierSalesItems[$supKey] = ['name' => $supName, 'amount' => 0.0];
                        }
                        $supplierSalesItems[$supKey]['amount'] = round($supplierSalesItems[$supKey]['amount'] + $amt, 2);
                    } else {
                        if (str_contains($ptype, 'card')) {
                            $reserveSupCard += $amt;
                        } elseif (str_contains($ptype, 'bank')) {
                            $reserveSupBank += $amt;
                        } else {
                            $reserveSupCash += $amt;
                        }
                        if (!isset($supplierReserveItems[$supKey])) {
                            $supplierReserveItems[$supKey] = ['name' => $supName, 'amount' => 0.0];
                        }
                        $supplierReserveItems[$supKey]['amount'] = round($supplierReserveItems[$supKey]['amount'] + $amt, 2);
                    }
                }
            }
        }

        $availCash = round($receivedCash - $retTradeCash - $inStoreCash - $expSalesCash, 2);
        $availCard = round($receivedCard - $retTradeCard - $inStoreCard - $expSalesCard, 2);
        $availBank = round($receivedBank - $retTradeBank - $inStoreBank - $expSalesBank, 2);

        $totalSalesExp = round($expSalesCash + $expSalesCard + $expSalesBank, 2);
        $totalReserveExp = round($expReserveCash + $expReserveCard + $expReserveBank, 2);
        $totalRetTrade = round($retTradeCash + $retTradeCard + $retTradeBank, 2);
        $totalInStore = round($inStoreCash + $inStoreCard + $inStoreBank, 2);
        $totalReserveSup = round($reserveSupCash + $reserveSupCard + $reserveSupBank, 2);
        $totalSupplierPayments = round($totalInStore + $totalReserveSup, 2);

        return [
            'date' => $dateStr,
            'payment_summary' => [
                'cash' => [
                    'received' => round($receivedCash, 2),
                    'paid_ret_trade' => round($retTradeCash, 2),
                    'in_store_payment' => round($inStoreCash, 2),
                    'expense' => round($expSalesCash, 2),
                    'available' => $availCash,
                ],
                'card' => [
                    'received' => round($receivedCard, 2),
                    'paid_ret_trade' => round($retTradeCard, 2),
                    'in_store_payment' => round($inStoreCard, 2),
                    'expense' => round($expSalesCard, 2),
                    'available' => $availCard,
                ],
                'bank' => [
                    'received' => round($receivedBank, 2),
                    'paid_ret_trade' => round($retTradeBank, 2),
                    'in_store_payment' => round($inStoreBank, 2),
                    'expense' => round($expSalesBank, 2),
                    'available' => $availBank,
                ],
            ],
            'summary_totals' => [
                'total_sale' => round($totalSale, 2),
                'orders_count' => $orders->count(),
                'received' => round($receivedCash + $receivedCard + $receivedBank, 2),
                'due_balance' => round($dueBalance, 2),
                'item_discount' => round($itemDiscountTotal, 2),
                'order_discount' => round($orderDiscountTotal, 2),
                'grand_total' => round($totalSale + $dueBalance, 2),
                'total_payments' => round($totalSalesExp + $totalReserveExp + $totalRetTrade + $totalSupplierPayments, 2),
                'payments_from_sales' => [
                    'total' => round($totalSalesExp + $totalRetTrade + $totalInStore, 2),
                    'cash' => round($expSalesCash + $retTradeCash + $inStoreCash, 2),
                    'card' => round($expSalesCard + $retTradeCard + $inStoreCard, 2),
                    'bank' => round($expSalesBank + $retTradeBank + $inStoreBank, 2),
                ],
                'payments_from_reserve' => [
                    'total' => round($totalReserveExp + $totalReserveSup, 2),
                    'cash' => round($expReserveCash + $reserveSupCash, 2),
                    'card' => round($expReserveCard + $reserveSupCard, 2),
                    'bank' => round($expReserveBank + $reserveSupBank, 2),
                ],
                'supplier_payments' => [
                    'total' => $totalSupplierPayments,
                    'from_sales_total' => $totalInStore,
                    'from_reserve_total' => $totalReserveSup,
                    'from_sales' => array_values($supplierSalesItems),
                    'from_reserve' => array_values($supplierReserveItems),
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
            'serialized_items' => $serializedItems,
            'submitted_closings' => $submittedClosings,
            'business_name' => $business->name ?? 'Store',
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
                'user_name' => $this->resolveUserName($user, $business),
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

        $staffName = $this->resolveUserName($user, $business);
        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('pos_end_of_day_closings')->insert([
            'id' => $id,
            'business_id' => (string) $business->id,
            'user_id' => $user ? (string) $user->id : null,
            'user_name' => $staffName,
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
            'data' => array_merge($this->buildEndOfDayData($business, $dateStr, $tzOffsetMinutes), [
                'user_name' => $user?->name ?? 'Staff',
            ]),
        ]);
    }

    public function undoEndOfDay(Request $request, string $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Business not found.'], 404);
        }

        if (!\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            return response()->json(['status' => false, 'message' => 'Closing table not found.'], 404);
        }

        $deleted = DB::table('pos_end_of_day_closings')
            ->where('id', $id)
            ->where('business_id', (string) $business->id)
            ->delete();

        if (!$deleted) {
            return response()->json(['status' => false, 'message' => 'Closing record not found.'], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Closing undone successfully.',
        ]);
    }

    private function ensureBusinessClosingTable(): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('pos_business_closings')) {
            \Illuminate\Support\Facades\Schema::create('pos_business_closings', function ($table) {
                $table->uuid('id')->primary();
                $table->string('business_id', 64)->nullable()->index();
                $table->string('user_id', 64)->nullable();
                $table->string('user_name')->nullable();
                $table->string('closing_month', 7)->index();
                $table->decimal('actual_cash', 15, 2)->default(0);
                $table->decimal('actual_card', 15, 2)->default(0);
                $table->decimal('actual_bank', 15, 2)->default(0);
                $table->decimal('expected_cash', 15, 2)->default(0);
                $table->decimal('expected_card', 15, 2)->default(0);
                $table->decimal('expected_bank', 15, 2)->default(0);
                $table->decimal('variance_total', 15, 2)->default(0);
                $table->jsonb('summary_snapshot')->nullable();
                $table->timestamps();
            });
        }
    }

    private function aggregateDailyClosings($dailyRows): array
    {
        $ps = [
            'cash' => ['received' => 0.0, 'paid_ret_trade' => 0.0, 'in_store_payment' => 0.0, 'expense' => 0.0, 'available' => 0.0, 'actual' => 0.0],
            'card' => ['received' => 0.0, 'paid_ret_trade' => 0.0, 'in_store_payment' => 0.0, 'expense' => 0.0, 'available' => 0.0, 'actual' => 0.0],
            'bank' => ['received' => 0.0, 'paid_ret_trade' => 0.0, 'in_store_payment' => 0.0, 'expense' => 0.0, 'available' => 0.0, 'actual' => 0.0],
        ];

        $totalSale = 0.0;
        $ordersCount = 0;
        $receivedTotal = 0.0;
        $dueBalance = 0.0;
        $itemDiscount = 0.0;
        $orderDiscount = 0.0;
        $grandTotal = 0.0;
        $totalPayments = 0.0;
        $payFromSales = ['total' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'bank' => 0.0];
        $payFromReserve = ['total' => 0.0, 'cash' => 0.0, 'card' => 0.0, 'bank' => 0.0];
        $expTotal = ['total' => 0.0, 'sales' => ['cash' => 0.0, 'card' => 0.0, 'bank' => 0.0], 'reserve' => ['cash' => 0.0, 'card' => 0.0, 'bank' => 0.0]];
        $supTotal = 0.0;
        $supFromSalesTotal = 0.0;
        $supFromReserveTotal = 0.0;
        $supSalesMap = [];
        $supReserveMap = [];
        $totalRetTrade = 0.0;

        $salesMap = [];
        $expenseMap = [];
        $serializedItems = [];
        $dailyClosings = [];

        foreach ($dailyRows as $idx => $row) {
            $snap = !empty($row->summary_snapshot) ? json_decode($row->summary_snapshot, true) : [];
            $rps = $snap['payment_summary'] ?? [];
            $rst = $snap['summary_totals'] ?? [];

            foreach (['cash', 'card', 'bank'] as $k) {
                $ps[$k]['received'] += (float) ($rps[$k]['received'] ?? 0);
                $ps[$k]['paid_ret_trade'] += (float) ($rps[$k]['paid_ret_trade'] ?? 0);
                $ps[$k]['in_store_payment'] += (float) ($rps[$k]['in_store_payment'] ?? 0);
                $ps[$k]['expense'] += (float) ($rps[$k]['expense'] ?? 0);
                $ps[$k]['available'] += (float) ($rps[$k]['available'] ?? 0);
            }
            $ps['cash']['actual'] += (float) ($row->actual_cash ?? 0);
            $ps['card']['actual'] += (float) ($row->actual_card ?? 0);
            $ps['bank']['actual'] += (float) ($row->actual_bank ?? 0);

            $totalSale += (float) ($rst['total_sale'] ?? 0);
            $ordersCount += (int) ($rst['orders_count'] ?? 0);
            $receivedTotal += (float) ($rst['received'] ?? 0);
            $dueBalance += (float) ($rst['due_balance'] ?? 0);
            $itemDiscount += (float) ($rst['item_discount'] ?? 0);
            $orderDiscount += (float) ($rst['order_discount'] ?? 0);
            $grandTotal += (float) ($rst['grand_total'] ?? 0);
            $totalPayments += (float) ($rst['total_payments'] ?? 0);
            $totalRetTrade += (float) ($rst['total_returns_trade'] ?? 0);

            foreach (['total', 'cash', 'card', 'bank'] as $k) {
                $payFromSales[$k] += (float) ($rst['payments_from_sales'][$k] ?? 0);
                $payFromReserve[$k] += (float) ($rst['payments_from_reserve'][$k] ?? 0);
            }
            $expTotal['total'] += (float) ($rst['total_expense']['total'] ?? 0);
            foreach (['cash', 'card', 'bank'] as $k) {
                $expTotal['sales'][$k] += (float) ($rst['total_expense']['sales'][$k] ?? 0);
                $expTotal['reserve'][$k] += (float) ($rst['total_expense']['reserve'][$k] ?? 0);
            }

            $rstSup = $rst['supplier_payments'] ?? [];
            $supTotal += (float) ($rstSup['total'] ?? 0);
            $supFromSalesTotal += (float) ($rstSup['from_sales_total'] ?? 0);
            $supFromReserveTotal += (float) ($rstSup['from_reserve_total'] ?? 0);
            foreach (($rstSup['from_sales'] ?? []) as $spItem) {
                $sName = (string) ($spItem['name'] ?? 'Supplier');
                if (!isset($supSalesMap[$sName])) {
                    $supSalesMap[$sName] = ['name' => $sName, 'amount' => 0.0];
                }
                $supSalesMap[$sName]['amount'] = round($supSalesMap[$sName]['amount'] + (float) ($spItem['amount'] ?? 0), 2);
            }
            foreach (($rstSup['from_reserve'] ?? []) as $spItem) {
                $sName = (string) ($spItem['name'] ?? 'Supplier');
                if (!isset($supReserveMap[$sName])) {
                    $supReserveMap[$sName] = ['name' => $sName, 'amount' => 0.0];
                }
                $supReserveMap[$sName]['amount'] = round($supReserveMap[$sName]['amount'] + (float) ($spItem['amount'] ?? 0), 2);
            }

            foreach (($snap['sales_summary'] ?? []) as $s) {
                $cat = $s['category'] ?? 'Uncategorized';
                if (!isset($salesMap[$cat])) {
                    $salesMap[$cat] = ['category' => $cat, 'qty' => 0, 'amount' => 0.0];
                }
                $salesMap[$cat]['qty'] += (int) ($s['qty'] ?? 0);
                $salesMap[$cat]['amount'] += (float) ($s['amount'] ?? 0);
            }

            foreach (($snap['expense_summary'] ?? []) as $ex) {
                $cat = $ex['category'] ?? 'Expense';
                if (!isset($expenseMap[$cat])) {
                    $expenseMap[$cat] = ['category' => $cat, 'amount' => 0.0];
                }
                $expenseMap[$cat]['amount'] += (float) ($ex['amount'] ?? 0);
            }

            foreach (($snap['serialized_items'] ?? []) as $si) {
                $serializedItems[] = $si;
            }

            $rowCalc = (float) ($rps['cash']['received'] ?? 0) + (float) ($rps['card']['received'] ?? 0) + (float) ($rps['bank']['received'] ?? 0);
            $rowRet = (float) ($rps['cash']['paid_ret_trade'] ?? 0) + (float) ($rps['card']['paid_ret_trade'] ?? 0) + (float) ($rps['bank']['paid_ret_trade'] ?? 0);
            $rowIn = (float) ($rps['cash']['in_store_payment'] ?? 0) + (float) ($rps['card']['in_store_payment'] ?? 0) + (float) ($rps['bank']['in_store_payment'] ?? 0);
            $rowExp = (float) ($rps['cash']['expense'] ?? 0) + (float) ($rps['card']['expense'] ?? 0) + (float) ($rps['bank']['expense'] ?? 0);
            $rowAvail = (float) ($row->expected_cash ?? 0) + (float) ($row->expected_card ?? 0) + (float) ($row->expected_bank ?? 0);
            $rowAct = (float) ($row->actual_cash ?? 0) + (float) ($row->actual_card ?? 0) + (float) ($row->actual_bank ?? 0);

            $dailyClosings[] = [
                'sr_no' => $idx + 1,
                'id' => $row->id,
                'date' => $row->created_at ? \Carbon\Carbon::parse($row->created_at, config('app.timezone', 'UTC'))->toIso8601String() : null,
                'closing_date' => $row->closing_date,
                'user_name' => $row->user_name ?? 'Staff',
                'calculated' => round($rowCalc, 2),
                'paid_ret_trade' => round($rowRet, 2),
                'in_store_pay' => round($rowIn, 2),
                'total_expense' => round($rowExp, 2),
                'total' => round($rowAvail, 2),
                'actual' => round($rowAct, 2),
                'variance' => round($rowAct - $rowAvail, 2),
                'balance' => round((float) ($rst['due_balance'] ?? 0), 2),
                'snapshot' => $snap,
            ];
        }

        return [
            'payment_summary' => $ps,
            'summary_totals' => [
                'total_sale' => round($totalSale, 2),
                'orders_count' => $ordersCount,
                'received' => round($receivedTotal, 2),
                'due_balance' => round($dueBalance, 2),
                'item_discount' => round($itemDiscount, 2),
                'order_discount' => round($orderDiscount, 2),
                'grand_total' => round($grandTotal, 2),
                'total_payments' => round($totalPayments, 2),
                'payments_from_sales' => array_map(fn ($v) => round($v, 2), $payFromSales),
                'payments_from_reserve' => array_map(fn ($v) => round($v, 2), $payFromReserve),
                'supplier_payments' => [
                    'total' => round($supTotal, 2),
                    'from_sales_total' => round($supFromSalesTotal, 2),
                    'from_reserve_total' => round($supFromReserveTotal, 2),
                    'from_sales' => array_values($supSalesMap),
                    'from_reserve' => array_values($supReserveMap),
                ],
                'total_expense' => [
                    'total' => round($expTotal['total'], 2),
                    'sales' => array_map(fn ($v) => round($v, 2), $expTotal['sales']),
                    'reserve' => array_map(fn ($v) => round($v, 2), $expTotal['reserve']),
                ],
                'total_returns_trade' => round($totalRetTrade, 2),
            ],
            'daily_closings' => $dailyClosings,
            'sales_summary' => array_values($salesMap),
            'expense_summary' => array_values($expenseMap),
            'serialized_items' => $serializedItems,
        ];
    }

    private function buildBusinessClosingData(Business $business, string $monthStr): array
    {
        $this->ensureEndOfDayTable();
        $this->ensureBusinessClosingTable();

        $startOfMonth = \Carbon\Carbon::createFromFormat('Y-m', $monthStr)->startOfMonth()->toDateString();
        $endOfMonth = \Carbon\Carbon::createFromFormat('Y-m', $monthStr)->endOfMonth()->toDateString();

        $allMonthRows = DB::table('pos_end_of_day_closings')
            ->where('business_id', (string) $business->id)
            ->whereDate('closing_date', '>=', $startOfMonth)
            ->whereDate('closing_date', '<=', $endOfMonth)
            ->orderBy('created_at', 'asc')
            ->get();

        $pendingRows = $allMonthRows->filter(fn ($r) => empty($r->business_closing_id))->values();

        $submittedBusinessClosings = DB::table('pos_business_closings')
            ->where('business_id', (string) $business->id)
            ->where('closing_month', $monthStr)
            ->orderBy('created_at', 'asc')
            ->get()
            ->map(function ($row, $idx) {
                $decoded = !empty($row->summary_snapshot) ? json_decode($row->summary_snapshot, true) : null;
                return [
                    'id' => $row->id,
                    'closing_number' => $idx + 1,
                    'user_name' => $row->user_name ?? 'Staff',
                    'closing_month' => $row->closing_month,
                    'created_at' => $row->created_at ? \Carbon\Carbon::parse($row->created_at, config('app.timezone', 'UTC'))->toIso8601String() : null,
                    'actual_cash' => (float) ($row->actual_cash ?? 0),
                    'actual_card' => (float) ($row->actual_card ?? 0),
                    'actual_bank' => (float) ($row->actual_bank ?? 0),
                    'expected_cash' => (float) ($row->expected_cash ?? 0),
                    'expected_card' => (float) ($row->expected_card ?? 0),
                    'expected_bank' => (float) ($row->expected_bank ?? 0),
                    'variance_total' => (float) ($row->variance_total ?? 0),
                    'snapshot' => is_array($decoded) ? $decoded : null,
                ];
            })
            ->values()
            ->all();

        $currentAgg = $this->aggregateDailyClosings($pendingRows);
        $totalAgg = $this->aggregateDailyClosings($allMonthRows);

        return array_merge([
            'month' => $monthStr,
            'business_name' => $business->name ?? 'Store',
            'submitted_business_closings' => $submittedBusinessClosings,
            'total_business_closing' => $totalAgg,
        ], $currentAgg);
    }

    public function getBusinessClosing(Request $request)
    {
        $user = $request->user();
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Business not found.'], 404);
        }

        $monthRaw = trim((string) $request->query('month', date('Y-m')));
        try {
            $monthStr = \Carbon\Carbon::createFromFormat('Y-m', $monthRaw)->format('Y-m');
        } catch (\Throwable $e) {
            $monthStr = date('Y-m');
        }

        return response()->json([
            'status' => true,
            'data' => array_merge($this->buildBusinessClosingData($business, $monthStr), [
                'user_name' => $user?->name ?? 'Staff',
            ]),
        ]);
    }

    public function submitBusinessClosing(Request $request)
    {
        $user = $request->user();
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Business not found.'], 404);
        }

        $request->validate([
            'closing_month' => 'required|string|size:7',
        ]);

        $monthStr = $request->input('closing_month');
        $snapshot = $this->buildBusinessClosingData($business, $monthStr);
        $dailyIds = array_values(array_filter(array_map(fn ($d) => $d['id'] ?? null, $snapshot['daily_closings'] ?? [])));
        if (empty($dailyIds)) {
            return response()->json([
                'status' => false,
                'message' => 'No pending daily closings to submit.',
            ], 422);
        }

        $ps = $snapshot['payment_summary'] ?? [];

        $expectedCash = (float) ($ps['cash']['available'] ?? 0);
        $expectedCard = (float) ($ps['card']['available'] ?? 0);
        $expectedBank = (float) ($ps['bank']['available'] ?? 0);
        $actualCash = (float) ($ps['cash']['actual'] ?? $expectedCash);
        $actualCard = (float) ($ps['card']['actual'] ?? $expectedCard);
        $actualBank = (float) ($ps['bank']['actual'] ?? $expectedBank);

        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('pos_business_closings')->insert([
            'id' => $id,
            'business_id' => (string) $business->id,
            'user_id' => $user ? (string) $user->id : null,
            'user_name' => $user?->name ?? 'Staff',
            'closing_month' => $monthStr,
            'actual_cash' => round($actualCash, 2),
            'actual_card' => round($actualCard, 2),
            'actual_bank' => round($actualBank, 2),
            'expected_cash' => round($expectedCash, 2),
            'expected_card' => round($expectedCard, 2),
            'expected_bank' => round($expectedBank, 2),
            'variance_total' => round(($actualCash - $expectedCash) + ($actualCard - $expectedCard) + ($actualBank - $expectedBank), 2),
            'summary_snapshot' => json_encode($snapshot),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('pos_end_of_day_closings')
            ->where('business_id', (string) $business->id)
            ->whereIn('id', $dailyIds)
            ->update(['business_closing_id' => $id]);

        return response()->json([
            'status' => true,
            'message' => 'Business closing submitted successfully.',
            'data' => array_merge($this->buildBusinessClosingData($business, $monthStr), [
                'user_name' => $user?->name ?? 'Staff',
            ]),
        ]);
    }

    public function undoBusinessClosing(Request $request, string $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Business not found.'], 404);
        }

        $this->ensureEndOfDayTable();
        $this->ensureBusinessClosingTable();
        $deleted = DB::table('pos_business_closings')
            ->where('id', $id)
            ->where('business_id', (string) $business->id)
            ->delete();

        if (!$deleted) {
            return response()->json(['status' => false, 'message' => 'Business closing record not found.'], 404);
        }

        DB::table('pos_end_of_day_closings')
            ->where('business_id', (string) $business->id)
            ->where('business_closing_id', $id)
            ->update(['business_closing_id' => null]);

        return response()->json([
            'status' => true,
            'message' => 'Business closing undone successfully.',
        ]);
    }

    public function getOrderPaymentLogs(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Business not found.'], 404);
        }

        $lastClosing = null;
        if (\Illuminate\Support\Facades\Schema::hasTable('pos_end_of_day_closings')) {
            $lastClosing = DB::table('pos_end_of_day_closings')
                ->where('business_id', (string) $business->id)
                ->orderByDesc('created_at')
                ->first();
        }

        $ordersQuery = PosOrder::with(['items', 'customer'])
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->where('status', 'completed')
            ->whereRaw('(COALESCE(cash_paid, 0) + COALESCE(card_paid, 0) + COALESCE(bank_paid, 0)) > 0');

        if ($lastClosing && !empty($lastClosing->created_at)) {
            $ordersQuery->whereRaw('COALESCE(completed_at, updated_at, created_at) > ?', [
                $lastClosing->created_at,
            ]);
        }

        $orders = $ordersQuery
            ->orderByRaw('COALESCE(completed_at, updated_at, created_at) DESC')
            ->get();

        self::attachCustomerBalanceSnapshots($orders, (string) $business->id);

        $cashReceived = 0.0;
        $cardReceived = 0.0;
        $bankReceived = 0.0;
        $giftCardReceived = 0.0;
        $newSaleReceived = 0.0;
        $creditTopUpReceived = 0.0;

        foreach ($orders as $order) {
            $c = round((float) ($order->cash_paid ?? 0), 2);
            $cd = round((float) ($order->card_paid ?? 0), 2);
            $b = round((float) ($order->bank_paid ?? 0), 2);
            $g = round((float) ($order->gift_card_paid ?? 0), 2);
            $rowTotal = round($c + $cd + $b + $g, 2);

            $cashReceived += $c;
            $cardReceived += $cd;
            $bankReceived += $b;
            $giftCardReceived += $g;
            $newSaleReceived += $rowTotal;
        }

        $totalReceived = round($cashReceived + $cardReceived + $bankReceived + $giftCardReceived, 2);

        return response()->json([
            'status' => true,
            'summary' => [
                'total' => ['received' => $totalReceived, 'paid_out' => 0.0, 'available' => $totalReceived],
                'new_sale' => ['received' => round($newSaleReceived, 2), 'paid_out' => 0.0, 'available' => round($newSaleReceived, 2)],
                'credit_top_up' => ['received' => round($creditTopUpReceived, 2), 'paid_out' => 0.0, 'available' => round($creditTopUpReceived, 2)],
                'cash' => ['received' => round($cashReceived, 2), 'paid_out' => 0.0, 'available' => round($cashReceived, 2)],
                'card' => ['received' => round($cardReceived, 2), 'paid_out' => 0.0, 'available' => round($cardReceived, 2)],
                'bank' => ['received' => round($bankReceived, 2), 'paid_out' => 0.0, 'available' => round($bankReceived, 2)],
                'gift_card' => ['received' => round($giftCardReceived, 2), 'paid_out' => 0.0, 'available' => round($giftCardReceived, 2)],
            ],
            'data' => $orders,
        ]);
    }

    public static function attachCustomerBalanceSnapshots($orders, string $businessId): void
    {
        $hasLedgerTable = \Illuminate\Support\Facades\Schema::hasTable('pos_customer_ledger_entries');
        $customerBalanceSnapshots = [];

        foreach ($orders as $o) {
            if (!$o || $o->status !== 'completed' || !$o->customer || !$o->customer->manage_balance) {
                continue;
            }
            $cid = (string) $o->customer->id;
            if (!isset($customerBalanceSnapshots[$cid])) {
                $custOrders = PosOrder::where('business_id', $businessId)
                    ->where('is_deleted', false)
                    ->where('status', 'completed')
                    ->where('customer_id', $cid)
                    ->get(['id', 'total_amount', 'paid_amount', 'completed_at', 'updated_at', 'created_at']);

                $timeline = [];
                foreach ($custOrders as $co) {
                    $t = (string) ($co->completed_at ?: $co->updated_at ?: $co->created_at);
                    $timeline[] = [
                        'kind' => 'order',
                        'order_id' => (string) $co->id,
                        'delta' => round((float) ($co->total_amount ?? 0) - (float) ($co->paid_amount ?? 0), 2),
                        'ts' => strtotime($t) ?: 0,
                        'seq' => 0,
                    ];
                }

                if ($hasLedgerTable) {
                    $manualRows = DB::table('pos_customer_ledger_entries')
                        ->where('business_id', $businessId)
                        ->where('customer_id', $cid)
                        ->where('is_deleted', false)
                        ->orderBy('created_at', 'asc')
                        ->get(['entry_type', 'amount', 'transaction_date', 'created_at']);

                    foreach ($manualRows as $idx => $mr) {
                        $ca = (string) ($mr->created_at ?: now()->toDateTimeString());
                        $cd = date('Y-m-d', strtotime($ca) ?: time());
                        $td = !empty($mr->transaction_date) ? (string) $mr->transaction_date : $cd;
                        $tsStr = $td === $cd ? $ca : ($td . ' ' . date('H:i:s', strtotime($ca) ?: time()));
                        $amt = round((float) ($mr->amount ?? 0), 2);
                        $timeline[] = [
                            'kind' => 'manual',
                            'order_id' => null,
                            'delta' => $mr->entry_type === 'balance' ? $amt : -$amt,
                            'ts' => strtotime($tsStr) ?: 0,
                            'seq' => 10 + $idx,
                        ];
                    }
                }

                usort($timeline, fn ($a, $b) => $a['ts'] === $b['ts'] ? ($a['seq'] <=> $b['seq']) : ($a['ts'] <=> $b['ts']));

                $run = 0.0;
                $map = [];
                foreach ($timeline as $ev) {
                    $prev = $run;
                    $run = round($run + $ev['delta'], 2);
                    if ($ev['kind'] === 'order' && $ev['order_id']) {
                        $map[$ev['order_id']] = ['prev' => $prev, 'new' => $run];
                    }
                }
                $customerBalanceSnapshots[$cid] = $map;
            }

            $snap = $customerBalanceSnapshots[$cid][(string) $o->id] ?? null;
            if ($snap) {
                $o->setAttribute('previous_balance', $snap['prev']);
                $o->setAttribute('new_balance', $snap['new']);
            }
        }
    }

    public static function attachOrderItemStock($orders): void
    {
        $productIds = [];
        foreach ($orders as $o) {
            if (!$o || !$o->items) continue;
            foreach ($o->items as $it) {
                $pid = $it->variation_id ?: $it->product_id;
                if ($pid) $productIds[] = (string) $pid;
            }
        }
        $productIds = array_values(array_unique($productIds));
        if (empty($productIds)) return;

        $productsById = Product::whereIn('id', $productIds)
            ->get(['id', 'stock_quantity', 'apply_stock_strictly', 'is_serialized'])
            ->keyBy(fn ($p) => (string) $p->id);

        foreach ($orders as $o) {
            if (!$o || !$o->items) continue;
            foreach ($o->items as $it) {
                $pid = (string) ($it->variation_id ?: $it->product_id ?: '');
                $prod = $pid !== '' ? ($productsById[$pid] ?? null) : null;
                if ($prod) {
                    $it->setAttribute('stock', (int) ($prod->stock_quantity ?? 0));
                    $it->setAttribute('apply_stock_strictly', $prod->apply_stock_strictly === null ? true : (bool) $prod->apply_stock_strictly);
                    $it->setAttribute('is_serialized', (bool) ($prod->is_serialized ?? false));
                }
            }
        }
    }
}
