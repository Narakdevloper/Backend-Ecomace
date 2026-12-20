<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SellerOrder extends Model
{
    protected $fillable = [
        'order_id', 'store_id', 'store_name', 'order_number', 'status', 'payment_status',
        'currency', 'subtotal', 'commission_rate', 'commission_amount', 'seller_earnings', 'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'float', 'commission_rate' => 'float', 'commission_amount' => 'float',
            'seller_earnings' => 'float', 'delivered_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function codCollection(): HasOne
    {
        return $this->hasOne(CodCollection::class);
    }

    public function financialTransactions(): HasMany
    {
        return $this->hasMany(FinancialTransaction::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(SellerOrderStatusHistory::class)->latest();
    }

    public function canTransitionTo(string $status): bool
    {
        $transitions = [
            'pending' => ['confirmed', 'cancelled'],
            'confirmed' => ['processing', 'cancelled'],
            'processing' => ['shipped', 'cancelled'],
            'shipped' => ['delivered'],
            'delivered' => [],
            'cancelled' => [],
        ];

        return in_array($status, $transitions[$this->status] ?? [], true);
    }
}
