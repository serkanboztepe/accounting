<?php

namespace App\Support;

use App\Models\Party;
use App\Models\PartyPrice;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Özel fiyat (23.12 Boztepe Ticaret): kişiye söz verilen satış fiyatı. Satışta o kişiye o ürün seçilince fiyat buradan gelir
 * (panel pencereleri + WhatsApp kartı), elle değiştirilebilir. Karttaki fiyat değişse de özel fiyat elle değişene kadar aynı.
 * Değiştirmek/silmek yalnız sonraki satışları etkiler; yapılmış satışlar aynen kalır. Anlaşmadan bağımsız (teslimat/kapanış yok).
 */
final class SpecialPrices
{
    /** @return Collection<int, PartyPrice> ürün id → özel fiyat */
    public static function forParty(mixed $partyId): Collection
    {
        if (! $partyId) {
            return collect();
        }

        return PartyPrice::with('product.unit')->where('party_id', (int) $partyId)->get()
            ->sortBy(fn (PartyPrice $p) => mb_strtolower((string) $p->product?->name))->keyBy('product_id');
    }

    public static function price(mixed $partyId, mixed $productId): ?float
    {
        if (! $partyId || ! $productId) {
            return null;
        }
        $price = PartyPrice::where('party_id', (int) $partyId)->where('product_id', (int) $productId)->value('unit_price');

        return $price !== null ? (float) $price : null;
    }

    /**
     * "Anlaşma yap"a yalnız fiyat yazıldıysa (satış, miktar yok, götürü yok, para yok) anlaşma açılmaz, özel fiyat olur.
     * Yalnız ürünlü satış yapan firmada (özel fiyat orada kullanılır); diğer firmalarda anlaşma eskisi gibi. null: özel fiyat değil.
     *
     * @return Collection<int, PartyPrice>|null
     */
    public static function fromAgreement(Party $party, ?string $direction, array $rawLines, bool $hasMoney): ?Collection
    {
        if ($direction !== \App\Models\Agreement::DIRECTION_SALE || $hasMoney || ! Features::stockSales()) {
            return null;
        }
        $lines = AgreementDesk::normalizeLines($rawLines);
        $priceOnly = $lines !== [] && collect($lines)->every(fn (array $l) => $l['quantity'] === null && ! $l['is_lump'] && (float) $l['unit_price'] > 0);
        if (! $priceOnly) {
            return null;
        }

        return \Illuminate\Support\Facades\DB::transaction(fn () => collect($lines)->map(fn (array $l) => self::set($party, $l['product_id'], $l['unit_price'])));
    }

    /** Kısa yazı: "ARPA 16,50 ₺, YEM 1.200,00 ₺". */
    public static function describe(Collection $prices): string
    {
        return $prices->map(fn (PartyPrice $p) => ($p->product?->name ?? '—') . ' ' . Money::format((float) $p->unit_price) . ' ₺')->implode(', ');
    }

    /**
     * "Özel fiyatlar" penceresi tek seferde kaydeder: listede olan eklenir / fiyatı değişir, listeden çıkarılan silinir.
     * Boş satır (ürün de fiyat da yok) yok sayılır. Aynı ürün iki kez yazılamaz.
     *
     * @param  array<int|string, array{product_id?: mixed, unit_price?: mixed}>  $rows
     */
    public static function sync(Party $party, array $rows): void
    {
        $rows = collect($rows)->reject(fn ($r) => empty($r['product_id']) && Money::parse($r['unit_price'] ?? null) <= 0)->values();
        foreach ($rows as $r) {
            if (empty($r['product_id'])) {
                throw ValidationException::withMessages(['prices' => 'Fiyatı yazılan satırda ürün seç.']);
            }
            if (Money::parse($r['unit_price'] ?? null) <= 0) {
                throw ValidationException::withMessages(['prices' => (\App\Models\Product::find($r['product_id'])?->name ?? 'Ürün') . ' için fiyat yaz.']);
            }
        }
        if ($rows->pluck('product_id')->map(fn ($id) => (int) $id)->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['prices' => 'Aynı ürün iki kez yazılmış.']);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($party, $rows) {
            $keep = $rows->pluck('product_id')->map(fn ($id) => (int) $id)->all();
            // Silme tek tek (işlem geçmişine "Silindi" yazılsın).
            PartyPrice::where('party_id', $party->id)->whereNotIn('product_id', $keep)->get()->each->delete();
            foreach ($rows as $r) {
                self::set($party, $r['product_id'], $r['unit_price']);
            }
        });
    }

    /** Ekle ya da (aynı ürün varsa) fiyatını değiştir. */
    public static function set(Party $party, mixed $productId, mixed $price): PartyPrice
    {
        $amount = Money::parse($price);
        if (! $productId) {
            throw ValidationException::withMessages(['product_id' => 'Ürün seç.']);
        }
        if ($amount <= 0) {
            throw ValidationException::withMessages(['unit_price' => 'Fiyat yaz.']);
        }

        return PartyPrice::updateOrCreate(['party_id' => $party->id, 'product_id' => (int) $productId], ['unit_price' => $amount]);
    }
}
