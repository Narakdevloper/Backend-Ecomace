<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends Model
{
    protected $fillable = [
        'order_id', 'original_transaction_id', 'kind', 'provider', 'provider_reference',
        'amount', 'currency', 'status', 'request_data', 'response_data', 'paid_at',
    ];

    protected function casts(): array
    {
        return ['amount' => 'float', 'request_data' => 'array', 'response_data' => 'array', 'paid_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function originalTransaction(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_transaction_id');
    }
}
