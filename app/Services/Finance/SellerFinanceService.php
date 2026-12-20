<?php

namespace App\Services\Finance;

use App\Models\FinancialTransaction;
use App\Models\PayoutRequest;
use App\Models\SellerOrder;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SellerFinanceService
{
    public function availableBalance(Store $store): float
    {
        $credits = FinancialTransaction::query()->where('store_id', $store->id)
            ->where('account', 'seller')->where('direction', 'credit')
            ->whereIn('status', ['available', 'posted'])->sum('amount');
        $debits = FinancialTransaction::query()->where('store_id', $store->id)
            ->where('account', 'seller')->where('direction', 'debit')
            ->whereIn('status', ['available', 'posted', 'pending'])->sum('amount');

        return round((float) $credits - (float) $debits, 2);
    }

    public function postSellerEarnings(SellerOrder $sellerOrder): void
    {
        if (! $sellerOrder->store_id || $sellerOrder->payment_status !== 'paid' || $sellerOrder->status !== 'delivered') {
            return;
        }

        FinancialTransaction::firstOrCreate(
            ['reference' => 'seller-earning:'.$sellerOrder->id],
            [
                'store_id' => $sellerOrder->store_id,
                'order_id' => $sellerOrder->order_id,
                'seller_order_id' => $sellerOrder->id,
                'account' => 'seller',
                'kind' => 'seller_earning',
                'direction' => 'credit',
                'status' => 'available',
                'amount' => $sellerOrder->seller_earnings,
                'currency' => $sellerOrder->currency,
                'description' => 'Net earnings for '.$sellerOrder->order_number,
            ],
        );

        if ($sellerOrder->commission_amount > 0) {
            FinancialTransaction::firstOrCreate(
                ['reference' => 'platform-commission:'.$sellerOrder->id],
                [
                    'store_id' => $sellerOrder->store_id,
                    'order_id' => $sellerOrder->order_id,
                    'seller_order_id' => $sellerOrder->id,
                    'account' => 'platform',
                    'kind' => 'commission_revenue',
                    'direction' => 'credit',
                    'status' => 'posted',
                    'amount' => $sellerOrder->commission_amount,
                    'currency' => $sellerOrder->currency,
                    'description' => 'Commission for '.$sellerOrder->order_number,
                ],
            );
        }
    }

    public function reverseSellerEarnings(SellerOrder $sellerOrder, User $admin, ?string $reason): void
    {
        if (! $sellerOrder->store_id) {
            return;
        }
        $earning = FinancialTransaction::query()->where('reference', 'seller-earning:'.$sellerOrder->id)->first();
        if ($earning && $earning->status !== 'reversed') {
            FinancialTransaction::firstOrCreate(
                ['reference' => 'seller-refund:'.$sellerOrder->id],
                [
                    'store_id' => $sellerOrder->store_id,
                    'order_id' => $sellerOrder->order_id,
                    'seller_order_id' => $sellerOrder->id,
                    'recorded_by' => $admin->id,
                    'account' => 'seller',
                    'kind' => 'refund_reversal',
                    'direction' => 'debit',
                    'status' => 'posted',
                    'amount' => $earning->amount,
                    'currency' => $sellerOrder->currency,
                    'description' => $reason ?: 'Refund reversal for '.$sellerOrder->order_number,
                ],
            );
        }
        $commission = FinancialTransaction::query()->where('reference', 'platform-commission:'.$sellerOrder->id)->first();
        if ($commission && $commission->status !== 'reversed') {
            FinancialTransaction::firstOrCreate(
                ['reference' => 'commission-refund:'.$sellerOrder->id],
                [
                    'store_id' => $sellerOrder->store_id,
                    'order_id' => $sellerOrder->order_id,
                    'seller_order_id' => $sellerOrder->id,
                    'recorded_by' => $admin->id,
                    'account' => 'platform',
                    'kind' => 'commission_refund',
                    'direction' => 'debit',
                    'status' => 'posted',
                    'amount' => $commission->amount,
                    'currency' => $sellerOrder->currency,
                    'description' => $reason ?: 'Commission reversal for '.$sellerOrder->order_number,
                ],
            );
        }
    }

    public function requestPayout(Store $store, User $seller, float $amount, ?string $payoutDetails): PayoutRequest
    {
        return DB::transaction(function () use ($store, $seller, $amount, $payoutDetails): PayoutRequest {
            $lockedStore = Store::query()->lockForUpdate()->findOrFail($store->id);
            if ($amount <= 0 || $amount > $this->availableBalance($lockedStore)) {
                throw ValidationException::withMessages(['amount' => 'The request must be positive and no more than your available balance.']);
            }

            $payout = $lockedStore->payoutRequests()->create([
                'requested_by' => $seller->id,
                'reference' => 'PO-'.Str::upper(Str::random(10)),
                'amount' => round($amount, 2),
                'currency' => 'USD',
                'payout_details' => $payoutDetails,
                'status' => 'pending',
            ]);
            FinancialTransaction::create([
                'store_id' => $lockedStore->id,
                'payout_request_id' => $payout->id,
                'recorded_by' => $seller->id,
                'account' => 'seller',
                'kind' => 'payout_hold',
                'direction' => 'debit',
                'status' => 'pending',
                'amount' => $payout->amount,
                'currency' => $payout->currency,
                'reference' => 'payout-hold:'.$payout->id,
                'description' => 'Funds reserved for '.$payout->reference,
            ]);

            return $payout;
        });
    }

    public function reviewPayout(PayoutRequest $payout, User $admin, string $decision, ?string $note): PayoutRequest
    {
        return DB::transaction(function () use ($payout, $admin, $decision, $note): PayoutRequest {
            $locked = PayoutRequest::query()->lockForUpdate()->findOrFail($payout->id);
            $hold = FinancialTransaction::query()->where('payout_request_id', $locked->id)->where('kind', 'payout_hold')->firstOrFail();

            if ($decision === 'approved' && $locked->status === 'pending') {
                $locked->update(['status' => 'approved', 'reviewed_by' => $admin->id, 'review_note' => $note, 'approved_at' => now()]);
            } elseif ($decision === 'rejected' && $locked->status === 'pending') {
                $locked->update(['status' => 'rejected', 'reviewed_by' => $admin->id, 'review_note' => $note]);
                $hold->update(['status' => 'reversed']);
            } elseif ($decision === 'paid' && $locked->status === 'approved') {
                $locked->update(['status' => 'paid', 'reviewed_by' => $admin->id, 'review_note' => $note, 'paid_at' => now()]);
                $hold->update(['status' => 'reversed']);
                FinancialTransaction::firstOrCreate(
                    ['reference' => 'payout-paid:'.$locked->id],
                    [
                        'store_id' => $locked->store_id,
                        'payout_request_id' => $locked->id,
                        'recorded_by' => $admin->id,
                        'account' => 'seller',
                        'kind' => 'payout',
                        'direction' => 'debit',
                        'status' => 'posted',
                        'amount' => $locked->amount,
                        'currency' => $locked->currency,
                        'description' => 'Manual payout '.$locked->reference,
                    ],
                );
            } else {
                throw ValidationException::withMessages(['decision' => 'This payout cannot move to that status.']);
            }

            return $locked->refresh();
        });
    }
}
