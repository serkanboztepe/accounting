<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Özel fiyat: bu kişiye bu üründe bu fiyat (satış). Bkz. App\Support\SpecialPrices. */
class PartyPrice extends Model
{
    use Concerns\LogsActivity;

    protected $fillable = ['party_id', 'product_id', 'unit_price'];

    protected $casts = ['unit_price' => 'decimal:2'];

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function activityAction(): string
    {
        return 'Özel fiyat';
    }

    public function activitySummary(): ?string
    {
        return ActivityLog::name(Product::class, $this->product_id);
    }

    public function activityDetails(): array
    {
        return ActivityLog::compact([
            'Ürün'  => ActivityLog::name(Product::class, $this->product_id),
            'Fiyat' => ActivityLog::money($this->unit_price),
        ]);
    }
}
