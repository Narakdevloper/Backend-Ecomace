<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class SellerApplication extends Model
{
    protected $fillable = ['user_id', 'store_name', 'store_address', 'store_slug', 'description', 'contact_phone', 'shop_photo_path', 'id_card_path', 'status', 'reviewed_by', 'review_note', 'reviewed_at'];

    protected $hidden = ['id_card_path'];

    protected $appends = ['shop_photo_url'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    public function getShopPhotoUrlAttribute(): ?string
    {
        return $this->shop_photo_path
            ? Storage::disk('public')->url($this->shop_photo_path)
            : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
