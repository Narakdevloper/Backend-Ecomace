<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CodCollection extends Model
{
    protected $fillable = ['seller_order_id', 'recorded_by', 'expected_amount', 'collected_amount', 'status', 'note', 'reconciled_at'];

    protected function casts(): array
    {
        return ['expected_amount' => 'float', 'collected_amount' => 'float', 'reconciled_at' => 'datetime'];
    }

    public function sellerOrder(): BelongsTo
    {
        return $this->belongsTo(SellerOrder::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
