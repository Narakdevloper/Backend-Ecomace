<?php

namespace App\Http\Controllers;

use App\Models\CodCollection;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PayoutRequest;
use App\Models\Store;
use App\Services\Finance\CodCollectionService;
use App\Services\Finance\SellerFinanceService;
use App\Services\Payments\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminFinanceController extends Controller
{
    public function index()
    {
        $transactions = PaymentTransaction::with('order.user:id,name,email')->latest()->paginate(12, ['*'], 'payments_page');
        $collections = CodCollection::with('sellerOrder.order.user:id,name,email', 'sellerOrder.store')->latest()->paginate(12, ['*'], 'cod_page');
        $payouts = PayoutRequest::with('store:id,name', 'requester:id,name')->latest()->paginate(12, ['*'], 'payouts_page');
        $commissions = FinancialTransaction::with('store:id,name', 'order:id')
            ->where('account', 'platform')->whereIn('kind', ['commission_revenue', 'commission_refund'])
            ->latest()->paginate(12, ['*'], 'commission_page');
        $stats = [
            'paid_orders' => Order::where('payment_status', 'paid')->count(),
            'gross_collected' => (float) PaymentTransaction::where('kind', 'payment')->where('status', 'paid')->sum('amount'),
            'refunds' => (float) PaymentTransaction::where('kind', 'refund')->where('status', 'refunded')->sum('amount'),
            'commission_net' => (float) FinancialTransaction::where('account', 'platform')
                ->whereIn('kind', ['commission_revenue', 'commission_refund'])
                ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END), 0) as amount")
                ->value('amount'),
            'cod_pending' => CodCollection::whereIn('status', ['pending', 'short', 'overpaid'])->count(),
            'payout_pending' => PayoutRequest::whereIn('status', ['pending', 'approved'])->count(),
        ];

        return view('admin.finance.index', compact('transactions', 'collections', 'payouts', 'commissions', 'stats'));
    }

    public function refund(Request $request, Order $order, PaymentService $payments)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $payments->refund($order, $request->user(), $data['reason']);

        return back()->with('success', "Refund recorded for order #{$order->id}.");
    }

    public function reconcileCod(Request $request, CodCollection $collection, CodCollectionService $collections)
    {
        $data = $request->validate([
            'collected_amount' => ['required', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $collections->reconcile($collection->sellerOrder, (float) $data['collected_amount'], $request->user(), $data['note'] ?? null);

        return back()->with('success', 'COD collection reconciliation saved.');
    }

    public function reviewPayout(Request $request, PayoutRequest $payout, SellerFinanceService $finance)
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected', 'paid'])],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $finance->reviewPayout($payout, $request->user(), $data['decision'], $data['review_note'] ?? null);

        return back()->with('success', 'Seller payout '.$data['decision'].'.');
    }

    public function sellers()
    {
        $stores = Store::with('user:id,name,email')->withCount('products')->latest()->paginate(20);

        return view('admin.finance.sellers', compact('stores'));
    }

    public function updateCommission(Request $request, Store $store)
    {
        $data = $request->validate(['commission_rate' => ['required', 'numeric', 'min:0', 'max:50']]);
        $store->update(['commission_rate' => $data['commission_rate']]);

        return back()->with('success', 'Commission rate updated for '.$store->name.'.');
    }
}
