<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateOrderStatusRequest;
use App\Models\Order;
use App\Services\OrderStatusService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminOrderController extends Controller
{
    public function apiIndex(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Order::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return Order::with(['user:id,name,email,phone', 'address', 'items', 'sellerOrders'])
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['q'] ?? null, fn ($query, $term) => $query->where(fn ($query) => $query
                ->where('id', is_numeric($term) ? $term : 0)
                ->orWhereHas('user', fn ($user) => $user->where('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%"))))
            ->latest()->paginate(20);
    }

    public function apiShow(Order $order)
    {
        return $order->load(['user:id,name,email,phone', 'address', 'items', 'sellerOrders.store', 'sellerOrders.items', 'paymentTransactions', 'statusHistory.changedBy:id,name']);
    }

    public function apiUpdateStatus(UpdateOrderStatusRequest $request, Order $order, OrderStatusService $service)
    {
        return response()->json($service->transition(
            $order,
            $request->validated('status'),
            $request->user(),
            $request->validated('reason'),
        ));
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Order::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $orders = Order::with(['user:id,name,email,phone', 'items', 'sellerOrders'])->latest()
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['q'] ?? null, function ($query, $term) {
                $query->where(function ($query) use ($term) {
                    $query->where('id', is_numeric($term) ? $term : 0)
                        ->orWhereHas('user', fn ($user) => $user->where('name', 'like', "%{$term}%")
                            ->orWhere('email', 'like', "%{$term}%"));
                });
            })->paginate(15)->withQueryString();

        return view('admin.orders.index', compact('orders', 'filters'));
    }

    public function show(Order $order)
    {
        $order->load(['user:id,name,email,phone', 'address', 'items.product', 'sellerOrders.store', 'sellerOrders.items', 'sellerOrders.statusHistory.changedBy:id,name', 'paymentTransactions', 'statusHistory.changedBy:id,name']);

        return view('admin.orders.show', compact('order'));
    }

    public function updateStatus(Request $request, Order $order, OrderStatusService $service)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Order::STATUSES)],
            'reason' => ['nullable', 'string', 'max:500', 'required_if:status,cancelled'],
        ]);
        $service->transition($order, $data['status'], $request->user(), $data['reason'] ?? null);

        return redirect()->route('admin.orders.show', $order)->with('success', 'Order status updated.');
    }
}
