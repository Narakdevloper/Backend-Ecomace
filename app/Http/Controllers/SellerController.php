<?php

namespace App\Http\Controllers;

use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PayoutRequest;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Services\Finance\SellerFinanceService;
use App\Services\OrderStatusService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SellerController extends Controller
{
    public function application(Request $request)
    {
        return response()->json(['application' => $request->user()->sellerApplications()->latest()->first()]);
    }

    public function apply(Request $request)
    {
        $data = $request->validate([
            'store_name' => ['required', 'string', 'max:120'],
            'store_address' => ['required', 'string', 'max:1000'],
            'description' => ['required', 'string', 'max:2000'],
            'contact_phone' => ['required', 'string', 'max:50'],
            'shop_photo' => ['required', 'image', 'max:5120'],
            'id_card' => ['required', 'image', 'max:5120'],
        ]);
        $user = $request->user();
        abort_if($user->role === 'admin' || $user->role === 'seller', 409, 'This account already has store privileges.');
        abort_if($user->sellerApplications()->where('status', 'pending')->exists(), 409, 'You already have a pending seller application.');
        $baseSlug = Str::slug($data['store_name']) ?: 'store';
        $slug = $baseSlug.'-'.Str::lower(Str::random(5));
        $photoPath = $request->file('shop_photo')->store('seller-applications', 'public');
        $idCardPath = $request->file('id_card')->store('seller-ids');
        unset($data['shop_photo'], $data['id_card']);
        $application = $user->sellerApplications()->create($data + [
            'store_slug' => $slug,
            'shop_photo_path' => $photoPath,
            'id_card_path' => $idCardPath,
        ]);

        return response()->json(['message' => 'Seller application submitted for review.', 'application' => $application], 201);
    }

    public function dashboard(Request $request, SellerFinanceService $finance)
    {
        $store = $request->user()->store;

        return response()->json([
            'store' => $store,
            'products_count' => $store->products()->count(),
            'low_stock_count' => $store->products()->where('stock', '<=', 5)->count(),
            'orders_count' => OrderItem::where('store_id', $store->id)->distinct('order_id')->count('order_id'),
            'commission_rate' => (float) $store->commission_rate,
            'available_balance' => $finance->availableBalance($store),
            'total_earnings' => (float) FinancialTransaction::where('store_id', $store->id)
                ->where('account', 'seller')->where('kind', 'seller_earning')->where('direction', 'credit')->sum('amount'),
            'pending_payouts' => (float) PayoutRequest::where('store_id', $store->id)->whereIn('status', ['pending', 'approved'])->sum('amount'),
        ]);
    }

    public function products(Request $request)
    {
        return $request->user()->store->products()->with('category:id,name')->latest()->paginate(20);
    }

    public function createProduct(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'description' => ['required', 'string', 'max:1000'],
            'price' => ['required', 'numeric', 'min:0'], 'stock' => ['required', 'integer', 'min:0'],
            'category_id' => ['required', 'exists:categories,id'], 'image' => ['nullable', 'url', 'max:2048'],
        ]);
        $data['store_id'] = $request->user()->store->id;
        $data['is_available'] = $data['stock'] > 0;
        $product = Product::create($data);
        $product->inventoryAdjustments()->create([
            'changed_by_user_id' => $request->user()->id, 'previous_stock' => 0,
            'new_stock' => $product->stock, 'change_amount' => $product->stock, 'reason' => 'Initial inventory',
        ]);

        return response()->json($product->load('category'), 201);
    }

    public function updateProduct(Request $request, Product $product)
    {
        $this->ensureOwnProduct($request, $product);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'], 'description' => ['sometimes', 'required', 'string', 'max:1000'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'], 'stock' => ['sometimes', 'required', 'integer', 'min:0'],
            'category_id' => ['sometimes', 'required', 'exists:categories,id'], 'image' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'inventory_reason' => ['required_with:stock', 'nullable', 'string', 'max:255'],
        ]);
        $oldStock = $product->stock;
        $reason = $data['inventory_reason'] ?? null;
        unset($data['inventory_reason']);
        if (array_key_exists('stock', $data)) {
            $data['is_available'] = $data['stock'] > 0;
        }
        $product->update($data);
        if ($oldStock !== $product->stock) {
            $product->inventoryAdjustments()->create([
                'changed_by_user_id' => $request->user()->id, 'previous_stock' => $oldStock,
                'new_stock' => $product->stock, 'change_amount' => $product->stock - $oldStock,
                'reason' => $reason ?: 'Seller stock adjustment',
            ]);
        }

        return response()->json($product->refresh()->load('category'));
    }

    public function deleteProduct(Request $request, Product $product)
    {
        $this->ensureOwnProduct($request, $product);
        abort_if($product->cartItems()->whereHas('cart', fn ($query) => $query->where('status', 'active'))->exists(), 409, 'Product is in an active cart.');
        $product->update(['is_available' => false]);

        return response()->json(['message' => 'Product hidden from sale. Historical order records are preserved.']);
    }

    public function orders(Request $request)
    {
        $storeId = $request->user()->store->id;
        $orders = Order::whereHas('sellerOrders', fn ($query) => $query->where('store_id', $storeId))
            ->with(['user:id,name,email,phone', 'address', 'items' => fn ($query) => $query->where('store_id', $storeId)])
            ->latest()->paginate(20);

        return response()->json($orders);
    }

    public function updateOrderItemStatus(Request $request, Order $order, OrderItem $item, OrderStatusService $statuses)
    {
        $storeId = $request->user()->store->id;
        abort_unless($item->order_id === $order->id && $item->store_id === $storeId, 404);
        $sellerOrder = SellerOrder::query()->findOrFail($item->seller_order_id);
        abort_unless($sellerOrder->store_id === $storeId && $sellerOrder->order_id === $order->id, 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(['confirmed', 'processing', 'shipped', 'delivered', 'cancelled'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $updated = $statuses->transitionSellerOrder($sellerOrder, $data['status'], $request->user(), $data['reason'] ?? null);

        return response()->json(['message' => 'Seller order status updated.', 'seller_order' => $updated]);
    }

    public function earnings(Request $request, SellerFinanceService $finance)
    {
        $store = $request->user()->store;

        return response()->json([
            'available_balance' => $finance->availableBalance($store),
            'transactions' => $store->financialTransactions()->where('account', 'seller')->latest()->paginate(20),
        ]);
    }

    public function payouts(Request $request)
    {
        return response()->json($request->user()->store->payoutRequests()->latest()->paginate(20));
    }

    public function requestPayout(Request $request, SellerFinanceService $finance)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payout_details' => ['nullable', 'string', 'max:2000'],
        ]);
        $payout = $finance->requestPayout($request->user()->store, $request->user(), (float) $data['amount'], $data['payout_details'] ?? null);

        return response()->json(['message' => 'Payout request submitted for admin review.', 'payout' => $payout], 201);
    }

    private function ensureOwnProduct(Request $request, Product $product): void
    {
        abort_unless($product->store_id === $request->user()->store->id, 404);
    }
}
