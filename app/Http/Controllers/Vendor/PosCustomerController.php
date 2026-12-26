<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessGroup;
use App\Models\PosCustomer;
use App\Models\PosOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PosCustomerController extends Controller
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

        $query = Business::where(function ($q) use ($user, $ownedGroupIds) {
            $q->where('owner_id', $user->id);
            if ($ownedGroupIds->isNotEmpty()) {
                $q->orWhereIn('business_group_id', $ownedGroupIds);
            }
        });

        $businessId = $request->header('X-Business-Id') ?: $request->input('business_id');
        if ($businessId) {
            $biz = (clone $query)->where('id', $businessId)->first();
            if ($biz) {
                return $biz;
            }
        }

        return $query->orderByDesc('is_default')->first();
    }

    private function ensureTable(): void
    {
        if (!Schema::hasTable('pos_customers')) {
            Schema::create('pos_customers', function ($table) {
                $table->string('id', 36)->primary();
                $table->string('business_id', 64)->index();
                $table->string('full_name', 150);
                $table->string('mobile_code', 16)->default('+44');
                $table->string('mobile_number', 50)->nullable();
                $table->string('email', 150)->nullable();
                $table->string('dob', 30)->nullable();
                $table->string('company', 150)->nullable();
                $table->string('address', 255)->nullable();
                $table->string('id_type', 50)->nullable();
                $table->string('id_number', 100)->nullable();
                $table->string('id_front_path', 255)->nullable();
                $table->string('id_front_url', 500)->nullable();
                $table->string('id_back_path', 255)->nullable();
                $table->string('id_back_url', 500)->nullable();
                $table->boolean('manage_balance')->default(false);
                $table->decimal('balance', 12, 2)->default(0);
                $table->decimal('balance_limit', 12, 2)->default(0);
                $table->boolean('hide_receipt_balance')->default(false);
                $table->string('assigned_to_id', 64)->nullable();
                $table->string('assigned_to_name', 150)->nullable();
                $table->string('created_by', 64)->nullable();
                $table->boolean('is_deleted')->default(false);
                $table->timestamps();
            });
        }
    }

    public function index(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();

        $search = trim((string) $request->query('search', ''));
        $searchBy = trim((string) $request->query('search_by', 'name'));
        $perPage = max(1, min(100, (int) $request->query('per_page', 10)));
        $page = max(1, (int) $request->query('page', 1));

        $baseQuery = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false);

        $totalBalance = round((float) (clone $baseQuery)->sum('balance'), 2);

        $query = clone $baseQuery;
        if ($search !== '') {
            $like = '%' . $search . '%';
            if ($searchBy === 'all') {
                $query->where(function ($q) use ($like) {
                    $q->where('full_name', 'ilike', $like)
                      ->orWhere('email', 'ilike', $like)
                      ->orWhere('mobile_number', 'ilike', $like)
                      ->orWhereRaw("CONCAT(COALESCE(mobile_code, ''), ' ', COALESCE(mobile_number, '')) ILIKE ?", [$like]);
                });
            } elseif ($searchBy === 'phone') {
                $query->where(function ($q) use ($like) {
                    $q->where('mobile_number', 'ilike', $like)
                      ->orWhereRaw("CONCAT(COALESCE(mobile_code, ''), ' ', COALESCE(mobile_number, '')) ILIKE ?", [$like]);
                });
            } elseif ($searchBy === 'id_number') {
                $query->where('id_number', 'ilike', $like);
            } else {
                $query->where('full_name', 'ilike', $like);
            }
        }

        $paginator = $query->orderByDesc('created_at')->paginate($perPage, ['*'], 'page', $page);

        $staffOptions = [];
        $ownerName = $business->business_name ?: $business->name ?: ($request->user()?->name ?: 'Vendor');
        $staffOptions[] = [
            'id' => (string) ($request->user()?->id ?? 'owner'),
            'name' => $ownerName,
        ];
        if (Schema::hasTable('business_staff')) {
            $staffRows = DB::table('business_staff')
                ->where('business_id', $business->id)
                ->where('is_active', true)
                ->get(['id', 'name']);
            foreach ($staffRows as $s) {
                $staffOptions[] = [
                    'id' => (string) $s->id,
                    'name' => $s->name,
                ];
            }
        }

        $customerCollection = $paginator->getCollection();
        $custIds = $customerCollection->pluck('id')->filter()->values()->all();
        $custNames = $customerCollection->pluck('full_name')->filter()->values()->all();

        $orderCustIds = !empty($custIds)
            ? PosOrder::where('business_id', $business->id)
                ->where('is_deleted', false)
                ->where('status', 'completed')
                ->whereIn('customer_id', $custIds)
                ->distinct()
                ->pluck('customer_id')
                ->flip()
                ->all()
            : [];

        $orderCustNames = !empty($custNames)
            ? PosOrder::where('business_id', $business->id)
                ->where('is_deleted', false)
                ->where('status', 'completed')
                ->whereNull('customer_id')
                ->whereIn('customer_name', $custNames)
                ->distinct()
                ->pluck('customer_name')
                ->flip()
                ->all()
            : [];

        $ledgerCustIds = (!empty($custIds) && Schema::hasTable('pos_customer_ledger_entries'))
            ? DB::table('pos_customer_ledger_entries')
                ->where('business_id', $business->id)
                ->where('is_deleted', false)
                ->whereIn('customer_id', $custIds)
                ->distinct()
                ->pluck('customer_id')
                ->flip()
                ->all()
            : [];

        $customersWithFlags = $customerCollection->map(function ($c) use ($orderCustIds, $orderCustNames, $ledgerCustIds) {
            $hasRecords = isset($orderCustIds[$c->id])
                || (!empty($c->full_name) && isset($orderCustNames[$c->full_name]))
                || isset($ledgerCustIds[$c->id]);
            $c->setAttribute('has_records', $hasRecords);
            $c->setAttribute('can_delete', !$hasRecords && (float) $c->balance == 0);
            return $c;
        })->values();

        return response()->json([
            'status' => true,
            'data' => [
                'customers' => $customersWithFlags,
                'total_balance' => $totalBalance,
                'staff_options' => $staffOptions,
                'pagination' => [
                    'total' => $paginator->total(),
                    'per_page' => $paginator->perPage(),
                    'current_page' => $paginator->currentPage(),
                    'last_page' => max(1, $paginator->lastPage()),
                    'from' => $paginator->firstItem() ?? 0,
                    'to' => $paginator->lastItem() ?? 0,
                ],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();

        $validator = Validator::make($request->all(), [
            'full_name' => 'required|string|max:150',
            'mobile_code' => 'nullable|string|max:16',
            'mobile_number' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:150',
            'dob' => 'nullable|string|max:30',
            'company' => 'nullable|string|max:150',
            'address' => 'nullable|string|max:255',
            'id_type' => 'nullable|string|max:50',
            'id_number' => 'nullable|string|max:100',
            'manage_balance' => 'nullable',
            'balance_limit' => 'nullable|numeric|min:0',
            'hide_receipt_balance' => 'nullable',
            'assigned_to_id' => 'nullable|string|max:64',
            'assigned_to_name' => 'nullable|string|max:150',
            'id_front' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
            'id_back' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $idFrontPath = trim((string) $request->input('id_front_path', '')) ?: null;
        $idFrontUrl = trim((string) $request->input('id_front_url', '')) ?: null;
        if ($request->hasFile('id_front')) {
            $idFrontPath = $request->file('id_front')->store('pos_customer_ids', 'public');
            $idFrontUrl = asset('storage/' . $idFrontPath);
        }

        $idBackPath = trim((string) $request->input('id_back_path', '')) ?: null;
        $idBackUrl = trim((string) $request->input('id_back_url', '')) ?: null;
        if ($request->hasFile('id_back')) {
            $idBackPath = $request->file('id_back')->store('pos_customer_ids', 'public');
            $idBackUrl = asset('storage/' . $idBackPath);
        }

        $manageBalance = filter_var($request->input('manage_balance', false), FILTER_VALIDATE_BOOLEAN);
        $hideReceiptBalance = filter_var($request->input('hide_receipt_balance', false), FILTER_VALIDATE_BOOLEAN);

        $customer = PosCustomer::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'full_name' => trim($request->input('full_name')),
            'mobile_code' => trim((string) $request->input('mobile_code', '+44')) ?: '+44',
            'mobile_number' => trim((string) $request->input('mobile_number', '')) ?: null,
            'email' => trim((string) $request->input('email', '')) ?: null,
            'dob' => trim((string) $request->input('dob', '')) ?: null,
            'company' => trim((string) $request->input('company', '')) ?: null,
            'address' => trim((string) $request->input('address', '')) ?: null,
            'id_type' => ($request->input('id_type') && $request->input('id_type') !== 'None') ? $request->input('id_type') : null,
            'id_number' => trim((string) $request->input('id_number', '')) ?: null,
            'id_front_path' => $idFrontPath,
            'id_front_url' => $idFrontUrl,
            'id_back_path' => $idBackPath,
            'id_back_url' => $idBackUrl,
            'manage_balance' => $manageBalance,
            'balance' => 0,
            'balance_limit' => $manageBalance ? max(0, round((float) $request->input('balance_limit', 0), 2)) : 0,
            'hide_receipt_balance' => $manageBalance && $hideReceiptBalance,
            'assigned_to_id' => $request->input('assigned_to_id') ?: null,
            'assigned_to_name' => $request->input('assigned_to_name') ?: null,
            'created_by' => $request->user()?->id,
            'is_deleted' => false,
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Customer created successfully.',
            'data' => $customer,
        ]);
    }

    public function update(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();

        $customer = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$customer) {
            return response()->json(['status' => false, 'message' => 'Customer not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'full_name' => 'required|string|max:150',
            'mobile_code' => 'nullable|string|max:16',
            'mobile_number' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:150',
            'dob' => 'nullable|string|max:30',
            'company' => 'nullable|string|max:150',
            'address' => 'nullable|string|max:255',
            'id_type' => 'nullable|string|max:50',
            'id_number' => 'nullable|string|max:100',
            'manage_balance' => 'nullable',
            'balance_limit' => 'nullable|numeric|min:0',
            'hide_receipt_balance' => 'nullable',
            'assigned_to_id' => 'nullable|string|max:64',
            'assigned_to_name' => 'nullable|string|max:150',
            'id_front' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
            'id_back' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        if ($request->hasFile('id_front')) {
            if ($customer->id_front_path && str_starts_with($customer->id_front_path, 'pos_customer_ids/')) {
                Storage::disk('public')->delete($customer->id_front_path);
            }
            $customer->id_front_path = $request->file('id_front')->store('pos_customer_ids', 'public');
            $customer->id_front_url = asset('storage/' . $customer->id_front_path);
        } elseif ($request->filled('id_front_url')) {
            $customer->id_front_path = trim((string) $request->input('id_front_path', '')) ?: $customer->id_front_path;
            $customer->id_front_url = trim((string) $request->input('id_front_url'));
        } elseif (filter_var($request->input('remove_id_front', false), FILTER_VALIDATE_BOOLEAN)) {
            if ($customer->id_front_path && str_starts_with($customer->id_front_path, 'pos_customer_ids/')) {
                Storage::disk('public')->delete($customer->id_front_path);
            }
            $customer->id_front_path = null;
            $customer->id_front_url = null;
        }

        if ($request->hasFile('id_back')) {
            if ($customer->id_back_path && str_starts_with($customer->id_back_path, 'pos_customer_ids/')) {
                Storage::disk('public')->delete($customer->id_back_path);
            }
            $customer->id_back_path = $request->file('id_back')->store('pos_customer_ids', 'public');
            $customer->id_back_url = asset('storage/' . $customer->id_back_path);
        } elseif ($request->filled('id_back_url')) {
            $customer->id_back_path = trim((string) $request->input('id_back_path', '')) ?: $customer->id_back_path;
            $customer->id_back_url = trim((string) $request->input('id_back_url'));
        } elseif (filter_var($request->input('remove_id_back', false), FILTER_VALIDATE_BOOLEAN)) {
            if ($customer->id_back_path && str_starts_with($customer->id_back_path, 'pos_customer_ids/')) {
                Storage::disk('public')->delete($customer->id_back_path);
            }
            $customer->id_back_path = null;
            $customer->id_back_url = null;
        }

        $manageBalance = filter_var($request->input('manage_balance', false), FILTER_VALIDATE_BOOLEAN);
        $hideReceiptBalance = filter_var($request->input('hide_receipt_balance', false), FILTER_VALIDATE_BOOLEAN);

        $customer->full_name = trim($request->input('full_name'));
        $customer->mobile_code = trim((string) $request->input('mobile_code', '+44')) ?: '+44';
        $customer->mobile_number = trim((string) $request->input('mobile_number', '')) ?: null;
        $customer->email = trim((string) $request->input('email', '')) ?: null;
        $customer->dob = trim((string) $request->input('dob', '')) ?: null;
        $customer->company = trim((string) $request->input('company', '')) ?: null;
        $customer->address = trim((string) $request->input('address', '')) ?: null;
        $customer->id_type = ($request->input('id_type') && $request->input('id_type') !== 'None') ? $request->input('id_type') : null;
        $customer->id_number = trim((string) $request->input('id_number', '')) ?: null;
        $customer->manage_balance = $manageBalance;
        $customer->balance_limit = $manageBalance ? max(0, round((float) $request->input('balance_limit', 0), 2)) : 0;
        $customer->hide_receipt_balance = $manageBalance && $hideReceiptBalance;
        $customer->assigned_to_id = $request->input('assigned_to_id') ?: null;
        $customer->assigned_to_name = $request->input('assigned_to_name') ?: null;
        $customer->save();

        $phone = !empty($customer->mobile_number)
            ? trim(implode(' ', array_filter([$customer->mobile_code, $customer->mobile_number])))
            : null;
        PosOrder::where('business_id', $business->id)
            ->where('status', 'cart')
            ->where('is_deleted', false)
            ->where('customer_id', $customer->id)
            ->update([
                'customer_name' => $customer->full_name,
                'customer_phone' => $phone ?: null,
            ]);

        return response()->json([
            'status' => true,
            'message' => 'Customer updated successfully.',
            'data' => $customer,
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();

        $customer = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$customer) {
            return response()->json(['status' => false, 'message' => 'Customer not found.'], 404);
        }

        if ((float) $customer->balance > 0) {
            return response()->json([
                'status' => false,
                'message' => 'Cannot delete a customer with an outstanding balance.',
            ], 422);
        }

        $hasOrders = PosOrder::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->where('status', 'completed')
            ->where(function ($q) use ($customer) {
                $q->where('customer_id', $customer->id);
                if (!empty($customer->full_name)) {
                    $q->orWhere(function ($sub) use ($customer) {
                        $sub->whereNull('customer_id')
                            ->where('customer_name', $customer->full_name);
                    });
                }
            })
            ->exists();

        $hasLedger = Schema::hasTable('pos_customer_ledger_entries') && DB::table('pos_customer_ledger_entries')
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('is_deleted', false)
            ->exists();

        if ($hasOrders || $hasLedger) {
            return response()->json([
                'status' => false,
                'message' => 'Cannot delete a customer with existing order history or ledger records.',
            ], 422);
        }

        $customer->is_deleted = true;
        $customer->save();

        return response()->json([
            'status' => true,
            'message' => 'Customer deleted successfully.',
        ]);
    }

    public function attachToCart(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();

        $customer = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$customer) {
            return response()->json(['status' => false, 'message' => 'Customer not found.'], 404);
        }

        $cart = PosOrder::where('business_id', $business->id)
            ->where('status', 'cart')
            ->where('is_deleted', false)
            ->latest('updated_at')
            ->first();

        if (!$cart) {
            $prefix = str_pad((string) ($business->id % 1000), 3, '0', STR_PAD_LEFT) . '-' . now()->format('my');
            $count = PosOrder::where('business_id', $business->id)
                ->where('order_no', 'like', $prefix . '-%')
                ->count() + 1;
            $user = $request->user();
            $cart = PosOrder::create([
                'business_id' => $business->id,
                'order_no' => $prefix . '-' . str_pad((string) $count, 2, '0', STR_PAD_LEFT),
                'status' => 'cart',
                'transaction_type' => 'sale',
                'created_by' => $user?->id,
                'created_by_name' => $business->name ?? 'Store',
            ]);
        }

        $phone = !empty($customer->mobile_number)
            ? trim(implode(' ', array_filter([$customer->mobile_code, $customer->mobile_number])))
            : null;
        $cart->customer_id = $customer->id;
        $cart->customer_name = $customer->full_name;
        $cart->customer_phone = $phone ?: null;
        $cart->save();

        return response()->json([
            'status' => true,
            'message' => "Customer {$customer->full_name} attached to order.",
            'data' => $cart,
        ]);
    }

    public function detachFromCart(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $cart = PosOrder::where('business_id', $business->id)
            ->where('status', 'cart')
            ->where('is_deleted', false)
            ->latest('updated_at')
            ->first();

        if ($cart) {
            $cart->customer_id = null;
            $cart->customer_name = null;
            $cart->customer_phone = null;
            $cart->save();
        }

        return response()->json([
            'status' => true,
            'message' => 'Customer removed from order.',
        ]);
    }

    public function orderHistory(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();

        $customer = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$customer) {
            return response()->json(['status' => false, 'message' => 'Customer not found.'], 404);
        }

        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $receiptNo = trim((string) $request->query('receipt_no', ''));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(5, (int) $request->query('per_page', 10)));

        $query = PosOrder::query()
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->where('status', 'completed')
            ->where(function ($q) use ($customer) {
                $q->where('customer_id', (string) $customer->id);
                if (!empty($customer->full_name)) {
                    $q->orWhereRaw('LOWER(TRIM(customer_name)) = LOWER(TRIM(?))', [$customer->full_name]);
                }
            });

        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $query->whereRaw('(COALESCE(completed_at, updated_at, created_at))::date >= ?', [$dateFrom]);
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $query->whereRaw('(COALESCE(completed_at, updated_at, created_at))::date <= ?', [$dateTo]);
        }
        if ($receiptNo !== '') {
            $query->where('order_no', 'ilike', "%{$receiptNo}%");
        }

        $allMatching = (clone $query)->with('items')->get();

        $cash = 0.0;
        $card = 0.0;
        $bank = 0.0;
        $received = 0.0;
        $orderTotal = 0.0;
        $balance = 0.0;
        $discountTotal = 0.0;
        $salesTotal = 0.0;
        $returnTotal = 0.0;
        $tradeInTotal = 0.0;
        $typesSeen = [];

        foreach ($allMatching as $ord) {
            $cash += (float) ($ord->cash_paid ?? 0);
            $card += (float) ($ord->card_paid ?? 0);
            $bank += (float) ($ord->bank_paid ?? 0);
            $received += (float) ($ord->paid_amount ?? 0);
            $orderTotal += (float) ($ord->total_amount ?? 0);
            $balance += max(0.0, (float) ($ord->balance_amount ?? 0));
            $discountTotal += (float) ($ord->discount_amount ?? 0) + (float) ($ord->order_discount_amount ?? 0);

            $items = $ord->items ?? collect();
            if ($items->count() > 0) {
                foreach ($items as $it) {
                    $txType = strtolower((string) ($it->transaction_type ?? 'sale'));
                    $lineNet = (float) ($it->line_total ?? (((float) ($it->unit_price ?? 0) * (float) ($it->qty ?? 1)) - (float) ($it->discount ?? 0)));
                    if ($txType === 'return') {
                        $returnTotal += abs($lineNet);
                        $typesSeen['Return'] = true;
                    } elseif ($txType === 'trade_in') {
                        $tradeInTotal += abs($lineNet);
                        $typesSeen['Trade-In'] = true;
                    } else {
                        $salesTotal += $lineNet;
                        $typesSeen['Sale'] = true;
                    }
                }
            } else {
                $salesTotal += (float) ($ord->subtotal ?? $ord->total_amount ?? 0);
                $typesSeen['Sale'] = true;
            }
        }

        $summaryType = count($typesSeen) === 1
            ? array_key_first($typesSeen)
            : (count($typesSeen) > 1 ? 'Mixed' : 'Sale');

        $paginator = (clone $query)
            ->with(['items', 'customer'])
            ->orderByRaw('COALESCE(completed_at, updated_at, created_at) DESC')
            ->paginate($perPage, ['*'], 'page', $page);

        $bizName = $business->name ?? 'Store';
        $orders = $paginator->getCollection()->map(function ($o) use ($bizName) {
            if (empty($o->created_by_name) || $o->created_by_name === 'Staff') {
                $o->created_by_name = $bizName;
            }
            if ($o->served_by_name === 'Staff') {
                $o->served_by_name = $bizName;
            }
            return $o;
        })->values();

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
                    'money_received' => round($received, 2),
                    'cash' => round($cash, 2),
                    'card' => round($card, 2),
                    'bank' => round($bank, 2),
                    'sales_total' => round($salesTotal, 2),
                    'return_total' => round($returnTotal, 2),
                    'trade_in_total' => round($tradeInTotal, 2),
                    'discount_total' => round($discountTotal, 2),
                    'order_total' => round($orderTotal, 2),
                    'balance' => round($balance, 2),
                    'orders_count' => $allMatching->count(),
                    'type' => $summaryType,
                    'status' => 'Completed',
                ],
            ],
        ]);
    }

    private function ensureLedgerTable(): void
    {
        if (!Schema::hasTable('pos_customer_ledger_entries')) {
            Schema::create('pos_customer_ledger_entries', function ($table) {
                $table->string('id', 36)->primary();
                $table->string('business_id', 64)->index();
                $table->string('customer_id', 36)->index();
                $table->string('entry_type', 24);
                $table->string('payment_type', 24)->nullable();
                $table->decimal('amount', 12, 2)->default(0);
                $table->date('transaction_date')->nullable();
                $table->text('description')->nullable();
                $table->string('created_by', 64)->nullable();
                $table->boolean('is_deleted')->default(false);
                $table->timestamps();
            });
        }
    }

    private function buildCustomerLedgerData(Business $business, PosCustomer $customer, int $tzOffsetMinutes = 0): array
    {
        $this->ensureLedgerTable();
        $tzOffsetSeconds = $tzOffsetMinutes * 60;

        $orders = PosOrder::query()
            ->with(['items', 'customer'])
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->where('status', 'completed')
            ->where(function ($q) use ($customer) {
                $q->where('customer_id', $customer->id);
                if (!empty($customer->full_name)) {
                    $q->orWhere(function ($sub) use ($customer) {
                        $sub->whereNull('customer_id')
                            ->where('customer_name', $customer->full_name);
                    });
                }
            })
            ->get();

        $entries = [];

        foreach ($orders as $ord) {
            $ordCarbon = $ord->completed_at ?: $ord->updated_at ?: $ord->created_at;
            $ordTime = $ordCarbon
                ? \Carbon\Carbon::parse($ordCarbon, config('app.timezone', 'UTC'))->toIso8601String()
                : now()->toIso8601String();
            $ts = strtotime($ordTime) ?: time();
            $dateIso = gmdate('Y-m-d', $ts + $tzOffsetSeconds);

            $entries[] = [
                'id' => "order-sale-{$ord->id}",
                'order_id' => $ord->id,
                'order' => $ord,
                'entry' => $ord->order_no ?: '-',
                'type' => 'Sale',
                'entry_kind' => 'sale',
                'payment_method' => null,
                'remarks' => 'Sale Order',
                'sales' => round((float) ($ord->total_amount ?? 0), 2),
                'payments' => 0.0,
                'timestamp' => $ordTime,
                'date_iso' => $dateIso,
                'sort_at' => $ts,
                'sort_seq' => 0,
                'is_manual_payment' => false,
                'manual_entry_id' => null,
                'transaction_date' => $dateIso,
                'description' => 'Sale Order',
            ];

            $cashPaid = round((float) ($ord->cash_paid ?? 0), 2);
            if ($cashPaid > 0) {
                $entries[] = [
                    'id' => "order-cash-{$ord->id}",
                    'order_id' => $ord->id,
                    'order' => $ord,
                    'entry' => $ord->order_no ?: '-',
                    'type' => 'Payment by Cash',
                    'entry_kind' => 'payment',
                    'payment_method' => 'Cash',
                    'remarks' => 'Payment by cash',
                    'sales' => 0.0,
                    'payments' => $cashPaid,
                    'timestamp' => $ordTime,
                    'date_iso' => $dateIso,
                    'sort_at' => $ts,
                    'sort_seq' => 1,
                    'is_manual_payment' => false,
                    'manual_entry_id' => null,
                    'transaction_date' => $dateIso,
                    'description' => 'Payment by cash',
                ];
            }

            $cardPaid = round((float) ($ord->card_paid ?? 0), 2);
            if ($cardPaid > 0) {
                $entries[] = [
                    'id' => "order-card-{$ord->id}",
                    'order_id' => $ord->id,
                    'order' => $ord,
                    'entry' => $ord->order_no ?: '-',
                    'type' => 'Payment by Card',
                    'entry_kind' => 'payment',
                    'payment_method' => 'Card',
                    'remarks' => 'Payment by card',
                    'sales' => 0.0,
                    'payments' => $cardPaid,
                    'timestamp' => $ordTime,
                    'date_iso' => $dateIso,
                    'sort_at' => $ts,
                    'sort_seq' => 2,
                    'is_manual_payment' => false,
                    'manual_entry_id' => null,
                    'transaction_date' => $dateIso,
                    'description' => 'Payment by card',
                ];
            }

            $bankPaid = round((float) ($ord->bank_paid ?? 0), 2);
            if ($bankPaid > 0) {
                $entries[] = [
                    'id' => "order-bank-{$ord->id}",
                    'order_id' => $ord->id,
                    'order' => $ord,
                    'entry' => $ord->order_no ?: '-',
                    'type' => 'Payment by Bank',
                    'entry_kind' => 'payment',
                    'payment_method' => 'Bank',
                    'remarks' => 'Payment by bank',
                    'sales' => 0.0,
                    'payments' => $bankPaid,
                    'timestamp' => $ordTime,
                    'date_iso' => $dateIso,
                    'sort_at' => $ts,
                    'sort_seq' => 3,
                    'is_manual_payment' => false,
                    'manual_entry_id' => null,
                    'transaction_date' => $dateIso,
                    'description' => 'Payment by bank',
                ];
            }
        }

        $manualRows = DB::table('pos_customer_ledger_entries')
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->where('is_deleted', false)
            ->orderBy('created_at', 'asc')
            ->get();

        foreach ($manualRows as $idx => $row) {
            $createdAt = (string) ($row->created_at ?: now()->toDateTimeString());
            $createdCarbon = \Carbon\Carbon::parse($createdAt, config('app.timezone', 'UTC'));
            $createdDate = gmdate('Y-m-d', $createdCarbon->timestamp + $tzOffsetSeconds);
            $txDate = !empty($row->transaction_date) ? (string) $row->transaction_date : $createdDate;
            $timestamp = $txDate === $createdDate
                ? $createdCarbon->toIso8601String()
                : \Carbon\Carbon::parse($txDate . ' ' . $createdCarbon->format('H:i:s'), config('app.timezone', 'UTC'))->toIso8601String();
            $ts = strtotime($timestamp) ?: time();
            $amount = round((float) ($row->amount ?? 0), 2);

            if ($row->entry_type === 'balance') {
                $entries[] = [
                    'id' => "manual-{$row->id}",
                    'order_id' => null,
                    'entry' => '-',
                    'type' => 'Balance',
                    'entry_kind' => 'balance',
                    'payment_method' => null,
                    'remarks' => $row->description ?: '-',
                    'sales' => $amount,
                    'payments' => 0.0,
                    'timestamp' => $timestamp,
                    'date_iso' => $txDate,
                    'sort_at' => $ts,
                    'sort_seq' => 10 + $idx,
                    'is_manual_payment' => false,
                    'manual_entry_id' => $row->id,
                    'transaction_date' => $txDate,
                    'description' => $row->description ?: '',
                ];
            } else {
                $method = ucfirst(strtolower((string) ($row->payment_type ?: 'Cash')));
                $entries[] = [
                    'id' => "manual-{$row->id}",
                    'order_id' => null,
                    'entry' => '-',
                    'type' => "Payment by {$method}",
                    'entry_kind' => 'payment',
                    'payment_method' => $method,
                    'remarks' => $row->description ?: '-',
                    'sales' => 0.0,
                    'payments' => $amount,
                    'timestamp' => $timestamp,
                    'date_iso' => $txDate,
                    'sort_at' => $ts,
                    'sort_seq' => 10 + $idx,
                    'is_manual_payment' => true,
                    'manual_entry_id' => $row->id,
                    'transaction_date' => $txDate,
                    'description' => $row->description ?: '',
                ];
            }
        }

        usort($entries, function ($a, $b) {
            if ($a['sort_at'] === $b['sort_at']) {
                return $a['sort_seq'] <=> $b['sort_seq'];
            }
            return $a['sort_at'] <=> $b['sort_at'];
        });

        $running = 0.0;
        foreach ($entries as &$entry) {
            $running = round($running + $entry['sales'] - $entry['payments'], 2);
            $entry['balance'] = $running;
        }
        unset($entry);

        if (round((float) $customer->balance, 2) !== $running) {
            $customer->balance = $running;
            $customer->save();
        }

        $latest = count($entries) > 0 ? $entries[count($entries) - 1] : null;
        $lastPayment = ($latest && !empty($latest['is_manual_payment'])) ? $latest : null;

        return [
            'entries' => $entries,
            'current_balance' => $running,
            'last_payment' => $lastPayment,
        ];
    }

    public function ledger(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();

        $customer = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$customer) {
            return response()->json(['status' => false, 'message' => 'Customer not found.'], 404);
        }

        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $paymentType = trim((string) $request->query('payment_type', 'All'));
        $tzOffsetMinutes = (int) $request->query('tz_offset', 0);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(1000, max(5, (int) $request->query('per_page', 10)));

        $built = $this->buildCustomerLedgerData($business, $customer, $tzOffsetMinutes);
        $allEntries = $built['entries'];

        $startBalance = 0.0;
        $hasValidFrom = $dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom);
        $hasValidTo = $dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo);

        if ($hasValidFrom) {
            foreach ($allEntries as $item) {
                if ($item['date_iso'] < $dateFrom) {
                    $startBalance = $item['balance'];
                }
            }
        }

        $dateFiltered = array_values(array_filter($allEntries, function ($item) use ($hasValidFrom, $hasValidTo, $dateFrom, $dateTo) {
            if ($hasValidFrom && $item['date_iso'] < $dateFrom) {
                return false;
            }
            if ($hasValidTo && $item['date_iso'] > $dateTo) {
                return false;
            }
            return true;
        }));

        $salesTotal = 0.0;
        $paymentsTotal = 0.0;
        $cashTotal = 0.0;
        $cardTotal = 0.0;
        $bankTotal = 0.0;

        foreach ($dateFiltered as $item) {
            $salesTotal = round($salesTotal + $item['sales'], 2);
            $paymentsTotal = round($paymentsTotal + $item['payments'], 2);
            if ($item['payment_method'] === 'Cash') {
                $cashTotal = round($cashTotal + $item['payments'], 2);
            } elseif ($item['payment_method'] === 'Card') {
                $cardTotal = round($cardTotal + $item['payments'], 2);
            } elseif ($item['payment_method'] === 'Bank') {
                $bankTotal = round($bankTotal + $item['payments'], 2);
            }
        }

        $endBalance = count($dateFiltered) > 0
            ? $dateFiltered[count($dateFiltered) - 1]['balance']
            : $startBalance;

        $filtered = $dateFiltered;
        if ($paymentType !== '' && strtolower($paymentType) !== 'all') {
            $target = strtolower($paymentType);
            $filtered = array_values(array_filter($dateFiltered, function ($item) use ($target) {
                return strtolower((string) ($item['payment_method'] ?? '')) === $target;
            }));
        }

        $newestFirst = array_reverse($filtered);
        $totalCount = count($newestFirst);
        $lastPage = max(1, (int) ceil($totalCount / $perPage));
        $currentPage = min($page, $lastPage);
        $offset = ($currentPage - 1) * $perPage;
        $pagedEntries = array_slice($newestFirst, $offset, $perPage);

        return response()->json([
            'status' => true,
            'data' => [
                'business_name' => $business->name ?? 'Store',
                'entries' => array_values($pagedEntries),
                'pagination' => [
                    'total' => $totalCount,
                    'per_page' => $perPage,
                    'current_page' => $currentPage,
                    'last_page' => $lastPage,
                    'from' => $totalCount > 0 ? ($offset + 1) : 0,
                    'to' => min($totalCount, $offset + count($pagedEntries)),
                ],
                'summary' => [
                    'start_balance' => round($startBalance, 2),
                    'sales' => round($salesTotal, 2),
                    'payments' => round($paymentsTotal, 2),
                    'cash' => round($cashTotal, 2),
                    'card' => round($cardTotal, 2),
                    'bank' => round($bankTotal, 2),
                    'end_balance' => round($endBalance, 2),
                ],
                'last_payment' => $built['last_payment'],
                'current_balance' => $built['current_balance'],
            ],
        ]);
    }

    public function receivePayment(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();
        $this->ensureLedgerTable();

        $customer = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$customer) {
            return response()->json(['status' => false, 'message' => 'Customer not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|gt:0',
            'payment_type' => 'required|in:Cash,Bank,Card',
            'transaction_date' => 'nullable|date',
            'description' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $txDate = $request->input('transaction_date') ?: now()->toDateString();

        DB::table('pos_customer_ledger_entries')->insert([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'entry_type' => 'payment',
            'payment_type' => $request->input('payment_type'),
            'amount' => round((float) $request->input('amount'), 2),
            'transaction_date' => $txDate,
            'description' => trim((string) $request->input('description', '')) ?: null,
            'created_by' => $user?->id ? (string) $user->id : null,
            'is_deleted' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $built = $this->buildCustomerLedgerData($business, $customer);

        return response()->json([
            'status' => true,
            'message' => 'Payment recorded successfully.',
            'data' => ['current_balance' => $built['current_balance']],
        ]);
    }

    public function addPreviousBalance(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();
        $this->ensureLedgerTable();

        $customer = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$customer) {
            return response()->json(['status' => false, 'message' => 'Customer not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|gt:0',
            'transaction_date' => 'nullable|date',
            'description' => 'required|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $txDate = $request->input('transaction_date') ?: now()->toDateString();

        DB::table('pos_customer_ledger_entries')->insert([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'entry_type' => 'balance',
            'payment_type' => null,
            'amount' => round((float) $request->input('amount'), 2),
            'transaction_date' => $txDate,
            'description' => trim((string) $request->input('description')),
            'created_by' => $user?->id ? (string) $user->id : null,
            'is_deleted' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $built = $this->buildCustomerLedgerData($business, $customer);

        return response()->json([
            'status' => true,
            'message' => 'Previous balance added successfully.',
            'data' => ['current_balance' => $built['current_balance']],
        ]);
    }

    public function updateLastPayment(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();
        $this->ensureLedgerTable();

        $customer = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$customer) {
            return response()->json(['status' => false, 'message' => 'Customer not found.'], 404);
        }

        $built = $this->buildCustomerLedgerData($business, $customer);
        $lastPayment = $built['last_payment'];

        if (!$lastPayment || empty($lastPayment['manual_entry_id'])) {
            return response()->json([
                'status' => false,
                'message' => 'No payment found that can be updated or deleted.',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|gt:0',
            'payment_type' => 'required|in:Cash,Bank,Card',
            'transaction_date' => 'nullable|date',
            'description' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        DB::table('pos_customer_ledger_entries')
            ->where('id', $lastPayment['manual_entry_id'])
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->update([
                'amount' => round((float) $request->input('amount'), 2),
                'payment_type' => $request->input('payment_type'),
                'transaction_date' => $request->input('transaction_date') ?: $lastPayment['transaction_date'],
                'description' => trim((string) $request->input('description', '')) ?: null,
                'updated_at' => now(),
            ]);

        $updated = $this->buildCustomerLedgerData($business, $customer);

        return response()->json([
            'status' => true,
            'message' => 'Last payment updated successfully.',
            'data' => ['current_balance' => $updated['current_balance']],
        ]);
    }

    public function deleteLastPayment(Request $request, $id)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Active business not found.'], 404);
        }

        $this->ensureTable();
        $this->ensureLedgerTable();

        $customer = PosCustomer::where('business_id', $business->id)
            ->where('is_deleted', false)
            ->find($id);

        if (!$customer) {
            return response()->json(['status' => false, 'message' => 'Customer not found.'], 404);
        }

        $built = $this->buildCustomerLedgerData($business, $customer);
        $lastPayment = $built['last_payment'];

        if (!$lastPayment || empty($lastPayment['manual_entry_id'])) {
            return response()->json([
                'status' => false,
                'message' => 'No payment found that can be updated or deleted.',
            ], 422);
        }

        DB::table('pos_customer_ledger_entries')
            ->where('id', $lastPayment['manual_entry_id'])
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->update([
                'is_deleted' => true,
                'updated_at' => now(),
            ]);

        $updated = $this->buildCustomerLedgerData($business, $customer);

        return response()->json([
            'status' => true,
            'message' => 'Last payment deleted successfully.',
            'data' => ['current_balance' => $updated['current_balance']],
        ]);
    }

    public function customerPayments(Request $request)
    {
        $business = $this->resolveActiveBusiness($request);
        if (!$business) {
            return response()->json(['status' => false, 'message' => 'Business not found.'], 404);
        }

        $lastClosing = null;
        if (Schema::hasTable('pos_end_of_day_closings')) {
            $lastClosing = DB::table('pos_end_of_day_closings')
                ->where('business_id', (string) $business->id)
                ->orderByDesc('created_at')
                ->first();
        }

        $rows = [];

        // 1. Order-tied customer payments (completed orders with customer & paid > 0 in current closing)
        $ordersQuery = PosOrder::with(['items', 'customer'])
            ->where('business_id', $business->id)
            ->where('is_deleted', false)
            ->where('status', 'completed')
            ->whereRaw('(COALESCE(cash_paid, 0) + COALESCE(card_paid, 0) + COALESCE(bank_paid, 0)) > 0')
            ->where(function ($q) {
                $q->whereNotNull('customer_id')
                  ->orWhere(function ($q2) {
                      $q2->whereNotNull('customer_name')
                         ->whereRaw("TRIM(customer_name) != ''")
                         ->whereRaw("LOWER(TRIM(customer_name)) != 'walk-in'");
                  });
            });

        if ($lastClosing && !empty($lastClosing->created_at)) {
            $ordersQuery->whereRaw('COALESCE(completed_at, updated_at, created_at) > ?', [
                $lastClosing->created_at,
            ]);
        }

        $orders = $ordersQuery->get();
        PosCartController::attachCustomerBalanceSnapshots($orders, (string) $business->id);

        foreach ($orders as $ord) {
            $cashPaid = round((float) ($ord->cash_paid ?? 0), 2);
            $cardPaid = round((float) ($ord->card_paid ?? 0), 2);
            $bankPaid = round((float) ($ord->bank_paid ?? 0), 2);

            $methods = [];
            if ($cardPaid > 0) $methods[] = ['method' => 'Card', 'amount' => $cardPaid, 'desc' => 'Payment by card', 'seq' => 3];
            if ($bankPaid > 0) $methods[] = ['method' => 'Bank', 'amount' => $bankPaid, 'desc' => 'Payment by bank', 'seq' => 2];
            if ($cashPaid > 0) $methods[] = ['method' => 'Cash', 'amount' => $cashPaid, 'desc' => 'Payment By cash', 'seq' => 1];

            $customerName = $ord->customer_name ?: optional($ord->customer)->full_name ?: 'Customer';
            $createdBy = $ord->created_by_name ?: $ord->served_by_name ?: ($business->name ?? '-');
            $txAt = $ord->completed_at ?? $ord->updated_at ?? $ord->created_at;
            $ts = $txAt ? (strtotime((string) $txAt) ?: 0) : 0;
            $isMulti = count($methods) > 1;

            foreach ($methods as $m) {
                $rows[] = [
                    'id' => "order-{$m['method']}-{$ord->id}",
                    'order_id' => $ord->id,
                    'order_no' => $ord->order_no,
                    'order' => $ord,
                    'customer_id' => $ord->customer_id,
                    'customer_name' => $customerName,
                    'payment_method' => $m['method'],
                    'amount' => $m['amount'],
                    'description' => $isMulti ? $m['desc'] : '-',
                    'created_by_name' => $createdBy,
                    'transaction_date' => $txAt,
                    'is_manual_payment' => false,
                    'manual_entry_id' => null,
                    '_sort_ts' => $ts,
                    '_sort_seq' => $m['seq'],
                ];
            }
        }

        // 2. Manual customer payments (not tied to an order)
        if (Schema::hasTable('pos_customer_ledger_entries')) {
            $manualQuery = DB::table('pos_customer_ledger_entries as cle')
                ->leftJoin('pos_customers as pc', 'pc.id', '=', 'cle.customer_id')
                ->where('cle.business_id', $business->id)
                ->where('cle.entry_type', 'payment')
                ->where('cle.is_deleted', false)
                ->where('cle.amount', '>', 0)
                ->select('cle.*', 'pc.full_name as customer_full_name');

            if ($lastClosing && !empty($lastClosing->created_at)) {
                $manualQuery->where('cle.created_at', '>', $lastClosing->created_at);
            }

            $manualRows = $manualQuery->get();
            foreach ($manualRows as $mr) {
                $txAt = $mr->created_at ?: $mr->transaction_date;
                $ts = $txAt ? (strtotime((string) $txAt) ?: 0) : 0;
                $method = ucfirst(strtolower((string) ($mr->payment_type ?: 'Cash')));
                $rows[] = [
                    'id' => "manual-{$mr->id}",
                    'order_id' => null,
                    'order_no' => null,
                    'order' => null,
                    'customer_id' => $mr->customer_id,
                    'customer_name' => $mr->customer_full_name ?: 'Customer',
                    'payment_method' => $method,
                    'amount' => round((float) $mr->amount, 2),
                    'description' => $mr->description ? (string) $mr->description : '-',
                    'created_by_name' => $business->name ?? '-',
                    'transaction_date' => $txAt,
                    'raw_transaction_date' => $mr->transaction_date,
                    'is_manual_payment' => true,
                    'manual_entry_id' => $mr->id,
                    '_sort_ts' => $ts,
                    '_sort_seq' => 10,
                ];
            }
        }

        usort($rows, function ($a, $b) {
            if ($a['_sort_ts'] !== $b['_sort_ts']) {
                return $b['_sort_ts'] <=> $a['_sort_ts'];
            }
            return $b['_sort_seq'] <=> $a['_sort_seq'];
        });

        return response()->json([
            'status' => true,
            'data' => $rows,
        ]);
    }
}
