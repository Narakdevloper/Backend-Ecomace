<?php

namespace App\Http\Controllers;

use App\Models\CodCollection;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PayoutRequest;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\SellerApplication;
use App\Models\Store;
use App\Models\User;

class AdminDashboardController extends Controller
{
    public function summary()
    {
        return response()->json([
            'orders' => Order::count(),
            'pending_orders' => Order::where('status', 'pending')->count(),
            'customers' => User::where('role', 'customer')->count(),
            'products' => Product::count(),
            'revenue' => (float) PaymentTransaction::where('kind', 'payment')->where('status', 'paid')->sum('amount'),
            'commission' => (float) FinancialTransaction::where('account', 'platform')->where('kind', 'commission_revenue')->sum('amount')
                - (float) FinancialTransaction::where('account', 'platform')->where('kind', 'commission_refund')->sum('amount'),
            'sellers' => Store::where('status', 'active')->count(),
            'pending_cod' => CodCollection::whereIn('status', ['pending', 'short', 'overpaid'])->count(),
            'pending_payouts' => PayoutRequest::whereIn('status', ['pending', 'approved'])->count(),
        ]);
    }

    public function __invoke()
    {
        return view('admin.dashboard', [
            'stats' => [
                'orders' => Order::count(),
                'pending' => Order::where('status', 'pending')->count(),
                'customers' => User::where('role', 'customer')->count(),
                'products' => Product::count(),
                'low_stock' => Product::where('stock', '<=', 5)->where('is_available', true)->count(),
                'active_promotions' => Promotion::where('is_active', true)->count(),
                'pending_seller_applications' => SellerApplication::where('status', 'pending')->count(),
                'revenue' => PaymentTransaction::where('kind', 'payment')->where('status', 'paid')->sum('amount'),
                'commission' => (float) FinancialTransaction::where('account', 'platform')->where('kind', 'commission_revenue')->sum('amount')
                    - (float) FinancialTransaction::where('account', 'platform')->where('kind', 'commission_refund')->sum('amount'),
                'sellers' => Store::where('status', 'active')->count(),
                'pending_cod' => CodCollection::whereIn('status', ['pending', 'short', 'overpaid'])->count(),
                'pending_payouts' => PayoutRequest::whereIn('status', ['pending', 'approved'])->count(),
            ],
            'recentOrders' => Order::with('user:id,name,email')->latest()->limit(8)->get(),
        ]);
    }
}
