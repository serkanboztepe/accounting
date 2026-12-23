<?php

namespace App\Support;

use App\Models\Agreement;
use App\Models\AgreementItem;
use Illuminate\Support\Collection;

/**
 * Özel fiyat (23.12 Boztepe Ticaret: "Özalkan'a arpayı 16,50'ye vereceğim" — para yok, miktar yok, yalnız söz verilen fiyat).
 * Kaynak ayrı bir tablo değil: açık anlaşmanın miktarsız (fiyat listesi) kalemi. Satışta o kişiye o ürün seçilince fiyat buradan
 * gelir (panel + WhatsApp); karttaki fiyat değişse de söz verilen fiyat elle değiştirilene kadar geçerli.
 */
final class AgreementPrices
{
    /**
     * Kişinin bir yöndeki özel fiyatları: ürün id → kalem (en yeni anlaşmanınki geçerli).
     *
     * @return Collection<int, AgreementItem>
     */
    public static function forParty(?int $partyId, string $direction = Agreement::DIRECTION_SALE): Collection
    {
        if (! $partyId || ! Features::agreements()) {
            return collect();
        }

        return AgreementItem::query()
            ->whereHas('agreement', fn ($q) => $q->where('party_id', $partyId)->where('direction', $direction)->where('status', Agreement::STATUS_OPEN))
            ->whereNotNull('product_id')->whereNull('quantity')->where('is_lump', false)->whereNull('closed_at')->whereNotNull('unit_price')
            ->with(['agreement', 'product.unit'])
            ->get()
            ->sortByDesc(fn (AgreementItem $i) => [$i->agreement->agreement_date?->format('Y-m-d'), $i->agreement_id, $i->id])
            ->unique('product_id')
            ->keyBy('product_id');
    }

    public static function price(?int $partyId, mixed $productId, string $direction = Agreement::DIRECTION_SALE): ?float
    {
        $item = $productId ? self::forParty($partyId, $direction)->get((int) $productId) : null;

        return $item ? (float) $item->unit_price : null;
    }

    /**
     * Yalnız fiyat sözü olan SATIŞ anlaşması: açık, tüm kalemleri miktarsız fiyat, bütçe yok, bağlı ödeme yok. Bu fiyattan satış
     * yapılmış olabilir (eski "Anlaşmadan" teslimi dahil — 23.12 Boztepe) — yine fiyat sözüdür. Cari sayfasında büyük anlaşma
     * kutusunda değil "Özel fiyatlar" satırında; ödemede "Hangisi için?" ve satış penceresinin "Anlaşmadan" sekmesinde çıkmaz.
     * Alış yönü (inşaat fiyat listeleri: teslim + ödeme) eskisi gibi anlaşmadır.
     */
    public static function isPriceOnly(Agreement $agreement): bool
    {
        return $agreement->status === Agreement::STATUS_OPEN && self::isPriceDeal($agreement);
    }

    /** Fiyat sözü (açık ya da kapatılmış/kaldırılmış): kapatılan söz cari sayfasında hiç görünmez — büyük kutuya dönmez (23.12). */
    public static function isPriceDeal(Agreement $agreement): bool
    {
        $agreement->loadForCard();

        return $agreement->direction === Agreement::DIRECTION_SALE
            && (float) ($agreement->budget ?? 0) <= 0
            && $agreement->items->isNotEmpty()
            && $agreement->items->every(fn (AgreementItem $i) => $i->isList() && $i->product_id)
            && ! $agreement->ledgerEntries()->exists();
    }
}
