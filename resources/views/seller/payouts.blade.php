@extends('seller.layout')
@section('title', 'Payout requests')
@section('content')
<div class="heading"><div><h1>Payout requests</h1><div class="muted">Request a payout from your available seller earnings.</div></div></div>
<section class="panel">
    <h2>Available balance: ${{ number_format($available, 2) }}</h2>
    @if($available > 0)
        <form method="post" action="{{ route('seller.payouts.store') }}">
            @csrf
            <div class="form-grid">
                <label>Amount to request ($)<input class="field" type="number" name="amount" min="0.01" max="{{ number_format($available, 2, '.', '') }}" step="0.01" required></label>
                <label>Note for admin (optional)<input class="field" name="payout_details" maxlength="2000" placeholder="Preferred contact or transfer note"></label>
            </div>
            <p class="muted">Your requested amount is reserved while the admin reviews it.</p>
            <button class="btn">Submit payout request</button>
        </form>
    @else
        <div class="notice" style="background:#f4f0f8;color:#665b72">There are no available earnings to request yet. Your balance will update as eligible orders are completed and payments are recorded.</div>
    @endif
</section>
<section class="panel"><h2>Your payout history</h2><div class="table-wrap"><table><thead><tr><th>Reference</th><th>Requested</th><th>Amount</th><th>Status</th><th>Admin note</th></tr></thead><tbody>@forelse($payouts as $payout)<tr><td>{{ $payout->reference }}</td><td>{{ $payout->created_at->format('M j, Y') }}</td><td>${{ number_format($payout->amount, 2) }}</td><td><span class="badge {{ $payout->status }}">{{ $payout->status }}</span></td><td>{{ $payout->review_note ?: '—' }}</td></tr>@empty<tr><td colspan="5" class="muted">No payout requests yet.</td></tr>@endforelse</tbody></table></div><div class="pagination">{{ $payouts->links() }}</div></section>
@endsection
