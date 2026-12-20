@extends('seller.layout')
@section('title', 'Seller orders')
@section('content')
<div class="heading">
    <div>
        <h1>Orders</h1>
        <div class="muted">Orders that include products from {{ $store->name }}.</div>
    </div>
</div>
<section class="panel">
    <div class="table-wrap">
        <table class="orders-table">
            <thead><tr><th>Sub-order</th><th>Customer &amp; phone</th><th>Products</th><th>Subtotal</th><th>Commission</th><th>Net earnings</th><th>Payment</th><th>Status &amp; action</th></tr></thead>
            <tbody>
            @forelse($orders as $sellerOrder)
                <tr>
                    <td><strong>{{ $sellerOrder->order_number }}</strong><br><span class="muted">Parent #{{ $sellerOrder->order_id }} · {{ $sellerOrder->created_at->format('M j, Y') }}</span></td>
                    <td>{{ $sellerOrder->order?->user?->name ?? 'Customer' }}<br><span class="muted">{{ $sellerOrder->order?->delivery_phone ?: $sellerOrder->order?->user?->phone ?: 'No phone provided' }}</span></td>
                    <td>@foreach($sellerOrder->items as $item)<div>{{ $item->quantity }} × {{ $item->product_name }}</div>@endforeach</td>
                    <td>${{ number_format($sellerOrder->subtotal, 2) }}</td>
                    <td>${{ number_format($sellerOrder->commission_amount, 2) }}<br><span class="muted">{{ number_format($sellerOrder->commission_rate, 2) }}%</span></td>
                    <td><strong>${{ number_format($sellerOrder->seller_earnings, 2) }}</strong></td>
                    <td>{{ strtoupper($sellerOrder->order?->payment_method ?? '—') }}<br><span class="badge {{ $sellerOrder->payment_status }}">{{ str_replace('_', ' ', $sellerOrder->payment_status) }}</span></td>
                    <td>
                        <span class="badge {{ $sellerOrder->status }}">{{ $sellerOrder->status }}</span>
                        @php($next = ['pending'=>'confirmed','confirmed'=>'processing','processing'=>'shipped','shipped'=>'delivered'][$sellerOrder->status] ?? null)
                        <div class="order-actions" style="margin-top:8px">
                            @if($next)<form method="post" action="{{ route('seller.orders.status', $sellerOrder) }}">@csrf @method('PATCH')<input type="hidden" name="status" value="{{ $next }}"><button class="btn">{{ ucfirst($next) }}</button></form>@endif
                            @if(in_array($sellerOrder->status, ['pending','confirmed','processing'], true))<form method="post" action="{{ route('seller.orders.status', $sellerOrder) }}">@csrf @method('PATCH')<input type="hidden" name="status" value="cancelled"><input type="hidden" name="reason" value="Cancelled by seller"><button class="btn danger">Cancel</button></form>@endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">No orders for this store yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination">{{ $orders->links() }}</div>
</section>
@endsection
