@extends('seller.layout')
@section('title', $store->name.' overview')
@section('content')
<div class="heading"><div><h1>{{ $store->name }}</h1><div class="muted">Store activity and seller balances</div></div><a class="btn" href="{{ route('seller.products.index') }}">Manage products</a></div>
<section class="grid">
    @foreach(['Products' => 'products', 'Low stock' => 'low_stock', 'Orders' => 'orders', 'Open orders' => 'open_orders'] as $label => $key)<div class="card stat"><small>{{ $label }}</small><strong>{{ number_format($stats[$key]) }}</strong></div>@endforeach
    <div class="card stat"><small>Sales</small><strong>${{ number_format($stats['sales'], 2) }}</strong></div>
    <div class="card stat"><small>Earned after commission</small><strong>${{ number_format($stats['earnings'], 2) }}</strong></div>
    <div class="card stat"><small>Available for payout</small><strong>${{ number_format($stats['available'], 2) }}</strong><a class="muted" href="{{ route('seller.payouts.index') }}">Request payout →</a></div>
    <div class="card stat"><small>Commission rate</small><strong>{{ number_format($store->commission_rate, 2) }}%</strong></div>
</section>
<section class="panel"><h2>Recent seller orders</h2><div class="table-wrap"><table><thead><tr><th>Sub-order</th><th>Customer</th><th>Date</th><th>Subtotal</th><th>Commission</th><th>Seller earnings</th><th>Fulfillment</th><th>Payment</th></tr></thead><tbody>@forelse($recentOrders as $sellerOrder)<tr><td>{{ $sellerOrder->order_number }}</td><td>{{ $sellerOrder->order?->user?->name ?? 'Customer' }}</td><td>{{ $sellerOrder->created_at->format('M j, Y') }}</td><td>${{ number_format($sellerOrder->subtotal, 2) }}</td><td>${{ number_format($sellerOrder->commission_amount, 2) }}</td><td>${{ number_format($sellerOrder->seller_earnings, 2) }}</td><td><span class="badge {{ $sellerOrder->status }}">{{ $sellerOrder->status }}</span></td><td><span class="badge {{ $sellerOrder->payment_status }}">{{ str_replace('_', ' ', $sellerOrder->payment_status) }}</span></td></tr>@empty<tr><td colspan="8" class="muted">No orders for this store yet.</td></tr>@endforelse</tbody></table></div><p><a class="muted" href="{{ route('seller.orders.index') }}">View all orders →</a></p></section>
@endsection
