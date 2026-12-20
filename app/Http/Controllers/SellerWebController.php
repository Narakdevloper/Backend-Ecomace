<?php

namespace App\Http\Controllers;

use App\Models\Categories;
use App\Models\FinancialTransaction;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Services\Finance\SellerFinanceService;
use App\Services\OrderStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class SellerWebController extends Controller
{
    public function loginForm(): View|RedirectResponse
    {
        if (Auth::check() && Auth::user()->isSeller()) {
            return redirect()->route('seller.dashboard');
        }

        return view('seller.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        if (! Auth::attempt($data, $request->boolean('remember')) || ! $request->user()?->isSeller()) {
            Auth::logout();

            return back()->withErrors(['email' => 'Use the login for an approved seller account.'])->onlyInput('email');
        }

        $request->session()->regenerate();

        return redirect()->intended(route('seller.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('seller.login');
    }

    public function dashboard(Request $request, SellerFinanceService $finance)
    {
        $store = $request->user()->store;
        $sellerOrders = SellerOrder::where('store_id', $store->id);
        $stats = [
            'products' => $store->products()->count(),
            'low_stock' => $store->products()->where('stock', '<=', 5)->where('is_available', true)->count(),
            'orders' => (clone $sellerOrders)->count(),
            'open_orders' => (clone $sellerOrders)->whereNotIn('status', ['delivered', 'cancelled'])->count(),
            'sales' => (float) (clone $sellerOrders)->whereNotIn('status', ['cancelled'])->sum('subtotal'),
            'earnings' => (float) FinancialTransaction::where('store_id', $store->id)->where('account', 'seller')
                ->where('kind', 'seller_earning')->where('direction', 'credit')->sum('amount'),
            'available' => $finance->availableBalance($store),
        ];
        $recentOrders = (clone $sellerOrders)->with('order.user:id,name,email', 'items')->latest()->limit(8)->get();

        return view('seller.dashboard', compact('store', 'stats', 'recentOrders'));
    }

    public function products(Request $request)
    {
        $store = $request->user()->store;
        $products = $store->products()->with('category:id,name')->latest()->paginate(20);
        $categories = Categories::orderBy('name')->get(['id', 'name']);

        return view('seller.products', compact('store', 'products', 'categories'));
    }

    public function createProduct(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:1000'],
            'price' => ['required', 'numeric', 'min:0'],
            'stock' => ['required', 'integer', 'min:0'],
            'category_id' => ['required', 'exists:categories,id'],
            'image' => ['nullable', 'url', 'max:2048'],
            'image_file' => ['nullable', 'image', 'max:5120'],
        ]);
        $store = $request->user()->store;
        if ($request->hasFile('image_file')) {
            $data['image'] = $request->file('image_file')->store('products', 'public');
        }
        unset($data['image_file']);
        $data['store_id'] = $store->id;
        $data['is_available'] = $data['stock'] > 0;
        $product = Product::create($data);
        $product->inventoryAdjustments()->create([
            'changed_by_user_id' => $request->user()->id,
            'previous_stock' => 0,
            'new_stock' => $product->stock,
            'change_amount' => $product->stock,
            'reason' => 'Initial inventory',
        ]);

        return back()->with('success', 'Product added to '.$store->name.'.');
    }

    public function updateProduct(Request $request, Product $product)
    {
        $this->ensureOwnProduct($request, $product);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:1000'],
            'price' => ['required', 'numeric', 'min:0'],
            'stock' => ['required', 'integer', 'min:0'],
            'category_id' => ['required', 'exists:categories,id'],
            'image' => ['nullable', 'url', 'max:2048'],
            'image_file' => ['nullable', 'image', 'max:5120'],
            'inventory_reason' => ['nullable', 'string', 'max:255'],
        ]);
        $oldStock = $product->stock;
        $reason = $data['inventory_reason'] ?? 'Seller product update';
        unset($data['inventory_reason']);
        if ($request->hasFile('image_file')) {
            $data['image'] = $request->file('image_file')->store('products', 'public');
            if ($product->image && ! str_starts_with($product->image, 'http')) {
                Storage::disk('public')->delete($product->image);
            }
        } elseif (empty($data['image'])) {
            unset($data['image']);
        } elseif ($product->image && ! str_starts_with($product->image, 'http')) {
            Storage::disk('public')->delete($product->image);
        }
        unset($data['image_file']);
        $data['is_available'] = $data['stock'] > 0;
        $product->update($data);
        if ($oldStock !== $product->stock) {
            $product->inventoryAdjustments()->create([
                'changed_by_user_id' => $request->user()->id,
                'previous_stock' => $oldStock,
                'new_stock' => $product->stock,
                'change_amount' => $product->stock - $oldStock,
                'reason' => $reason,
            ]);
        }

        return back()->with('success', 'Product updated.');
    }

    public function deleteProduct(Request $request, Product $product)
    {
        $this->ensureOwnProduct($request, $product);
        abort_if($product->cartItems()->whereHas('cart', fn ($query) => $query->where('status', 'active'))->exists(), 409, 'Product is currently in an active customer cart.');
        $product->update(['is_available' => false]);

        return back()->with('success', 'Product hidden from sale; its order history remains available.');
    }

    public function orders(Request $request)
    {
        $store = $request->user()->store;
        $orders = SellerOrder::where('store_id', $store->id)
            ->with('order.user:id,name,email,phone', 'order.address', 'items')
            ->latest()->paginate(20);

        return view('seller.orders', compact('store', 'orders'));
    }

    public function updateOrderStatus(Request $request, SellerOrder $sellerOrder, OrderStatusService $statuses)
    {
        abort_unless($sellerOrder->store_id === $request->user()->store->id, 404);
        $data = $request->validate([
            'status' => ['required', 'in:confirmed,processing,shipped,delivered,cancelled'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $statuses->transitionSellerOrder($sellerOrder, $data['status'], $request->user(), $data['reason'] ?? null);

        return back()->with('success', 'Seller order status updated.');
    }

    public function earnings(Request $request, SellerFinanceService $finance)
    {
        $store = $request->user()->store;
        $transactions = $store->financialTransactions()->where('account', 'seller')->latest()->paginate(25);
        $available = $finance->availableBalance($store);

        return view('seller.earnings', compact('store', 'transactions', 'available'));
    }

    public function payouts(Request $request, SellerFinanceService $finance)
    {
        $store = $request->user()->store;
        $payouts = $store->payoutRequests()->latest()->paginate(20);
        $available = $finance->availableBalance($store);

        return view('seller.payouts', compact('store', 'payouts', 'available'));
    }

    public function requestPayout(Request $request, SellerFinanceService $finance)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payout_details' => ['nullable', 'string', 'max:2000'],
        ]);
        $finance->requestPayout($request->user()->store, $request->user(), (float) $data['amount'], $data['payout_details'] ?? null);

        return back()->with('success', 'Payout request sent to the admin for approval.');
    }

    private function ensureOwnProduct(Request $request, Product $product): void
    {
        abort_unless($product->store_id === $request->user()->store->id, 404);
    }
}
