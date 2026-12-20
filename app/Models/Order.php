<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    public const STATUSES = ['pending', 'paid', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled'];

    private const TRANSITIONS = [
        'pending' => ['paid', 'confirmed', 'cancelled'],
        'paid' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
    ];

    protected $fillable = [
        'user_id',
        'address_id',
        'delivery_phone',
        'status',
        'total_amount',
        'payment_method',
        'note',
        'payment_status',
        'payment_provider',
        'payment_reference',
        'currency',
        'commission_amount',
        'paid_at',
        'tran_id',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'float',
            'cancelled_at' => 'datetime',
            'paid_at' => 'datetime',
            'commission_amount' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // The address table/model is spelled "Adress" in this project.
    public function address(): BelongsTo
    {
        return $this->belongsTo(Adress::class, 'address_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function sellerOrders(): HasMany
    {
        return $this->hasMany(SellerOrder::class);
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function financialTransactions(): HasMany
    {
        return $this->hasMany(FinancialTransaction::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->latest();
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }
}
