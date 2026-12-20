@extends('admin.layout')
@section('title', 'Customers')
@section('content')
<div class="heading"><div><h1>Customers</h1><div class="muted">Customer accounts and their order activity.</div></div></div>
<section class="panel"><form class="filters" method="get"><input class="field" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Name, email, or phone"><button class="btn" type="submit">Search</button><a class="btn secondary" href="{{ route('admin.customers.index') }}">Reset</a></form>
<div class="table-wrap"><table><thead><tr><th>Customer</th><th>Contact</th><th>Joined</th><th>Orders</th><th>Total order value</th></tr></thead><tbody>@forelse($customers as $customer)<tr><td><strong>{{ $customer->name }}</strong><br><span class="muted">Customer #{{ $customer->id }}</span></td><td>{{ $customer->email }}<br><span class="muted">{{ $customer->phone ?: 'No phone number' }}</span></td><td>{{ $customer->created_at?->format('M j, Y') ?? '—' }}</td><td>{{ $customer->orders_count }}</td><td>${{ number_format($customer->orders_sum_total_amount ?? 0, 2) }}</td></tr>@empty<tr><td colspan="5" class="muted">No customers found.</td></tr>@endforelse</tbody></table></div><div class="pagination">{{ $customers->links() }}</div></section>
@endsection
