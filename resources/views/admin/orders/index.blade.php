@extends('admin.layout')
@section('title', 'Orders')
@section('content')
<div class="heading"><div><h1>Orders</h1><div class="muted">Review, confirm, and track customer orders.</div></div></div>
<section class="panel">
<form class="filters" method="get"><input class="field" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Order number or customer"><select class="field" name="status"><option value="">All statuses</option>@foreach(\App\Models\Order::STATUSES as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>@endforeach</select><button class="btn" type="submit">Filter</button><a class="btn secondary" href="{{ route('admin.orders.index') }}">Reset</a></form>
<div class="table-wrap"><table><thead><tr><th>Order</th><th>Customer</th><th>Placed</th><th>Seller sub-orders</th><th>Total</th><th>Fulfillment</th><th>Payment</th><th></th></tr></thead><tbody>
@forelse($orders as $order)<tr><td>#{{ $order->id }}</td><td>{{ $order->user?->name ?? 'Deleted user' }}<br><span class="muted">{{ $order->user?->email }}</span></td><td>{{ $order->created_at->format('M j, Y · g:i A') }}</td><td>{{ $order->sellerOrders->count() }}</td><td>${{ number_format($order->total_amount, 2) }}</td><td><span class="badge {{ $order->status }}">{{ $order->status }}</span></td><td><span class="badge {{ $order->payment_status }}">{{ str_replace('_', ' ', $order->payment_status) }}</span></td><td><a class="btn secondary" href="{{ route('admin.orders.show', $order) }}">Review</a></td></tr>@empty<tr><td colspan="8" class="muted">No matching orders.</td></tr>@endforelse
</tbody></table></div><div class="pagination">{{ $orders->links() }}</div></section>
@endsection
