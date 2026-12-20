@extends('admin.layout')
@section('title', 'Dashboard')
@section('content')
<div class="heading"><div><h1>Dashboard</h1><div class="muted">A quick view of your store activity.</div></div><a class="btn" href="{{ route('admin.orders.index', ['status' => 'pending']) }}">Review pending orders</a></div>
<section class="grid">
    <div class="card stat"><small>Total orders</small><strong>{{ number_format($stats['orders']) }}</strong></div>
    <div class="card stat"><small>Needs confirmation</small><strong>{{ number_format($stats['pending']) }}</strong></div>
    <div class="card stat"><small>Customers</small><strong>{{ number_format($stats['customers']) }}</strong></div>
    <div class="card stat"><small>Products</small><strong>{{ number_format($stats['products']) }}</strong></div>
    <div class="card stat"><small>Low or out of stock</small><strong>{{ number_format($stats['low_stock']) }}</strong><a class="muted" href="{{ route('admin.products.index', ['stock' => 'low']) }}">Review inventory →</a></div>
    <div class="card stat"><small>Active promotions</small><strong>{{ number_format($stats['active_promotions']) }}</strong><a class="muted" href="{{ route('admin.promotions.index') }}">Manage banners →</a></div>
    <div class="card stat"><small>Seller applications</small><strong>{{ number_format($stats['pending_seller_applications']) }}</strong><a class="muted" href="{{ route('admin.seller-applications.index') }}">Review requests →</a></div>
    <div class="card stat"><small>Active sellers</small><strong>{{ number_format($stats['sellers']) }}</strong><a class="muted" href="{{ route('admin.sellers.index') }}">Manage sellers →</a></div>
    <div class="card stat"><small>Commission earned</small><strong>${{ number_format($stats['commission'], 2) }}</strong><a class="muted" href="{{ route('admin.finance.index') }}">View finance →</a></div>
    <div class="card stat"><small>COD to reconcile</small><strong>{{ number_format($stats['pending_cod']) }}</strong></div>
    <div class="card stat"><small>Payout requests</small><strong>{{ number_format($stats['pending_payouts']) }}</strong><a class="muted" href="{{ route('admin.finance.index') }}">Review payouts →</a></div>
</section>
<section class="panel"><h2>Recent orders <span class="muted" style="font-size:13px;font-weight:400">· Revenue in active orders: ${{ number_format($stats['revenue'], 2) }}</span></h2><div class="table-wrap"><table><thead><tr><th>Order</th><th>Customer</th><th>Date</th><th>Total</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($recentOrders as $order)<tr><td>#{{ $order->id }}</td><td>{{ $order->user?->name ?? 'Deleted user' }}</td><td>{{ $order->created_at->format('M j, Y') }}</td><td>${{ number_format($order->total_amount, 2) }}</td><td><span class="badge {{ $order->status }}">{{ $order->status }}</span></td><td><a class="btn secondary" href="{{ route('admin.orders.show', $order) }}">View</a></td></tr>@empty<tr><td colspan="6" class="muted">No orders yet.</td></tr>@endforelse
</tbody></table></div><p><a class="muted" href="{{ route('admin.orders.index') }}">View all orders →</a></p></section>
@endsection
