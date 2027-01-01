<?php

namespace App\Support;

/**
 * Firmanın açık özellikleri — kodun "bu firmada X açık mı?" sorusunu sorduğu TEK yer.
 * Kod config('modules.*') okumaz, buradaki kapıyı çağırır; kural değişince yalnız bu dosya değişir.
 *
 * Plan (optimized-kindling-rain, 26.10): Çekirdek + 7 özellik (Gider, Yerler, Stok, Anlaşmalar, Hisse, Emlak,
 * Hayvanlarım). Faz A: her kapı bugünkü anahtarı birebir okur (davranış aynı — GateSnapshotTest).
 * Faz B'de kapılar özellik listesine bağlanır (ör. stockSales/stockPurchases/salesDesk → stock()).
 */
final class Features
{
    private static function on(string $key): bool
    {
        return (bool) config("modules.{$key}");
    }

    // ── Çekirdek (Faz B'de herkeste açık) ─────────────────────────────

    /** Caride tedarikçi tarafı: Alım Yaptım / Ödeme Yaptım, WhatsApp alış-ödeme-maaş. */
    public static function supplierSide(): bool
    {
        return self::on('cari_supplier');
    }

    public static function checks(): bool
    {
        return self::on('checks');
    }

    // ── Gider ─────────────────────────────────────────────────────────

    public static function expenses(): bool
    {
        return self::on('expenses');
    }

    // ── Yerler (proje / şube / şantiye / yer) ─────────────────────────

    public static function places(): bool
    {
        return self::on('projects');
    }

    /**
     * WhatsApp'ta yer sorulsun mu (hub "WhatsApp'ta sorulsun: Satış / Alış / Gider", 26.12 — paketten bağımsız).
     * $group: sale | purchase | expense. Panelde yer kutusu buna bakmaz (Yerler açıksa hep görünür).
     */
    public static function placeAsk(string $group): bool
    {
        if (! self::places()) {
            return false;
        }
        if ($group === 'sale') {
            return self::placeSale() !== FeatureSettings::PLACE_SALE_NONE;
        }
        $ask = config('app.place_ask');
        if (! is_array($ask)) {
            $ask = self::legacyPlaceAsk(config('app.profile'), config('app.place_scope'), self::stock(), self::on('place_cost'));
        }

        return (bool) ($ask[$group] ?? false);
    }

    /**
     * Ayar kaydedilmemiş firmada bugünkü davranış (26.12 öncesi): mimar → WhatsApp yalnız giderde (satış müşterinin şantiyesinde);
     * "yalnız satışta" (25.12) → yalnız satış; diğerleri her yerde, stoklu firmada alış yalnız "Alışı yere yaz" açıksa (fırın sormaz).
     *
     * @return array{sale: bool, purchase: bool, expense: bool}
     */
    public static function legacyPlaceAsk(?string $profile, ?string $scope, bool $stock, bool $placeCost): array
    {
        if ($scope === FeatureSettings::PLACE_SCOPE_SALES) {
            return ['sale' => true, 'purchase' => false, 'expense' => false];
        }
        if ($profile === 'mimar') {
            return ['sale' => true, 'purchase' => false, 'expense' => true];
        }

        return ['sale' => true, 'purchase' => ! $stock || $placeCost, 'expense' => true];
    }

    /**
     * Satışta WhatsApp yer sorusu (hub "Satışta: Sorma / Yalnız kasa satışında / Her satışta / Müşterinin şantiyesi varsa", 26.12).
     */
    public static function placeSale(): string
    {
        if (! self::places()) {
            return FeatureSettings::PLACE_SALE_NONE;
        }
        $v = config('app.place_sale');
        if (in_array($v, FeatureSettings::PLACE_SALE_MODES, true)) {
            return $v;
        }

        return self::legacyPlaceSale(config('app.profile'), config('app.place_scope'), self::stock(), self::on('place_cost'),
            config('app.place_ask'), config('app.place_sale_mode'));
    }

    /**
     * place_sale kaydedilmemiş firma: 26.12 sabahki ayar (place_ask.sale + place_sale_mode) varsa ondan, yoksa pakete göre —
     * mimar sorma (Yıldız kararı), stok ortak fırın yalnız kasada (Akkuş: veresiyede sorulmaz), diğerleri her satışta.
     */
    public static function legacyPlaceSale(?string $profile, ?string $scope, bool $stock, bool $placeCost, mixed $ask = null, ?string $mode = null): string
    {
        if (is_array($ask) && empty($ask['sale'])) {
            return FeatureSettings::PLACE_SALE_NONE;
        }
        if ($mode === FeatureSettings::PLACE_SALE_CUSTOMER || (! is_array($ask) && $scope === FeatureSettings::PLACE_SCOPE_SALES)) {
            return FeatureSettings::PLACE_SALE_CUSTOMER;
        }
        if ($profile === 'mimar' && ! is_array($ask)) {
            return FeatureSettings::PLACE_SALE_NONE;
        }

        return $stock && ! $placeCost && $profile !== 'muteahhit' ? FeatureSettings::PLACE_SALE_CASH : FeatureSettings::PLACE_SALE_EVERY;
    }

    /** Satışta yer = müşterinin şantiyesi: listede yalnız o müşterinin açık şantiyeleri, yoksa Genel. */
    public static function placeSaleCustomer(): bool
    {
        return self::placeSale() === FeatureSettings::PLACE_SALE_CUSTOMER;
    }

    /** Projeler menüsü: şantiyeler yalnız müşteri sayfasından yönetiliyorsa gizli (adres açık). */
    public static function projectsMenu(): bool
    {
        // Kamuran: yer yalnız müşterinin şantiyesi, WhatsApp alış/giderde sormuyor, Hisse/Emlak yok → menü gereksiz.
        return ! (self::placeSaleCustomer() && ! self::placeAsk('purchase') && ! self::placeAsk('expense')
            && ! self::landShare() && ! self::propertyTax());
    }

    /** Yerler alt kutusu: Raporlar (proje raporu). */
    public static function placeReports(): bool
    {
        return self::on('report_project');
    }

    /** Yerler alt kutusu: ana sayfa özeti. */
    public static function dashboard(): bool
    {
        return self::on('dashboard');
    }

    // ── Stok ──────────────────────────────────────────────────────────

    public static function stock(): bool
    {
        return self::on('stock');
    }

    /** Kalemli satış (ürün kartı, Satış Yaptım kalemli, iade). */
    public static function stockSales(): bool
    {
        return self::on('direct_sales');
    }

    /** Stoklu alış (Alışlar ekranı, Alım Yaptım stoklu). */
    public static function stockPurchases(): bool
    {
        return self::on('purchases');
    }

    /** Satışlar ekranı (peşin + cariye satış, toplu ciro). */
    public static function salesDesk(): bool
    {
        return self::on('sales_desk');
    }

    public static function stockReport(): bool
    {
        return self::on('report_stock');
    }

    public static function salesReport(): bool
    {
        return self::on('report_sales');
    }

    /**
     * Stok alt seçimi "Alışı yere yaz" (çiftlik, 26.10): ürünlü alış da seçilen yere yazılır (yem → ahır), yer sonucu
     * genel gideri dağıtmaz, yerin sezon sonucu gösterilir. Kapalıyken fırın düzeni: stok işletme geneli (16.10).
     */
    public static function placeCost(): bool
    {
        // 26.12: ayrı anahtar değil — stoklu firmada WhatsApp alışta yer soruyorsa ürünlü alış da yere yazılır (çiftlik).
        return self::stock() && self::places() && self::placeAsk('purchase');
    }

    /** Ay Sonucu (ciro − alış − gider). */
    public static function monthlyResult(): bool
    {
        return self::on('report_monthly');
    }

    /** Kişisel hesap (01.01.2027): "Aylık Durum" = gelir (Para aldım) − gider; WhatsApp dönem sorusu da bunu söyler. Hub: Kişisel hesap. */
    public static function personalBudget(): bool
    {
        return (bool) config('app.personal_budget');
    }

    // ── Anlaşmalar, Hisse, Emlak ──────────────────────────────────────

    public static function agreements(): bool
    {
        return self::on('agreements');
    }

    /**
     * Anlaşma yönü (hub Özellikler, 31.10): firma yalnız alış (müteahhit), yalnız satış (tuğla satan) ya da ikisini de yapar.
     * Tek yönlü firmada WhatsApp yönü sormaz ve kod o yöne sabitler; panelde öteki yön görünmez. Boş = ikisi de (belirsizse sorulur).
     */
    public static function agreementDirection(): string
    {
        $v = config('app.agreement_direction');

        return in_array($v, FeatureSettings::AGREEMENT_DIRECTIONS, true) ? $v : FeatureSettings::AGREEMENT_BOTH;
    }

    /** Kişi grupları (hub Özellikler, 06.11): trade (herkes) | personal (Ticari / Kişisel / Personel). */
    public static function partyGroups(): string
    {
        $v = config('app.party_groups');

        return in_array($v, FeatureSettings::PARTY_GROUPS, true) ? $v : FeatureSettings::PARTY_GROUPS_TRADE;
    }

    public static function personalPartyGroups(): bool
    {
        return self::partyGroups() === FeatureSettings::PARTY_GROUPS_PERSONAL;
    }

    /** Firma bu yönde anlaşma yapar mı (purchase | sale)? */
    public static function agreementDirectionAllowed(string $direction): bool
    {
        $mode = self::agreementDirection();

        return $mode === FeatureSettings::AGREEMENT_BOTH || $mode === $direction;
    }

    /**
     * Yönü KESİN sabit firma: yalnız "Yalnız alış" (müteahhit) → purchase; AI ne derse desin alış, panelde yön seçimi yok.
     * "Satış (alım derse alım)" sabit DEĞİL (31.10 Alim Tok: genelde satar, nadiren fabrikadan alır) → null.
     */
    public static function agreementFixedDirection(): ?string
    {
        return self::agreementDirection() === FeatureSettings::AGREEMENT_PURCHASE ? FeatureSettings::AGREEMENT_PURCHASE : null;
    }

    /** Söylenmezse yön: yalnız alış → purchase, satış → sale; "Alış + satış"ta null (belirsizse sorulur). */
    public static function agreementDefaultDirection(): ?string
    {
        $mode = self::agreementDirection();

        return $mode === FeatureSettings::AGREEMENT_BOTH ? null : $mode;
    }

    public static function landShare(): bool
    {
        return self::on('land_share');
    }

    public static function propertyTax(): bool
    {
        return self::on('property_tax');
    }

    // ── Eski (yalnız açık olan firmada) ───────────────────────────────

    public static function contracts(): bool
    {
        return self::on('contracts');
    }

    public static function purchaseContracts(): bool
    {
        return self::on('purchase_contracts');
    }

    public static function salesContracts(): bool
    {
        return self::on('sales_contracts');
    }

    public static function quotes(): bool
    {
        return self::on('quotes');
    }

    // ── Asistan ayarları ──────────────────────────────────────────────

    public static function smartAssistant(): bool
    {
        return self::on('smart_assistant');
    }

    public static function dailyNudge(): bool
    {
        return self::on('daily_nudge');
    }

    public static function revenuePrompt(): bool
    {
        return self::on('revenue_prompt');
    }

    public static function naturalVoice(): bool
    {
        return self::on('natural_voice');
    }

    public static function proactiveAlerts(): bool
    {
        return self::on('proactive_alerts');
    }

    public static function fastSave(): bool
    {
        return self::on('fast_save');
    }

    public static function assistantPilot(): bool
    {
        return self::on('assistant_pilot');
    }

    /** Ajan asistan gölgesi (plan v5): eski yol cevaplar, ajan arkada aynı mesajı işler — yazmaz, göndermez. Bkz. AgentGate. */
    public static function agentShadow(): bool
    {
        return self::on('agent_shadow');
    }

    /** Ajan asistan canlı (plan v5): WhatsApp turunu ajan yürütür. Kod doğrudan buna değil AgentGate::live()'a bakar (acil kapatma). */
    public static function agentLive(): bool
    {
        return self::on('agent_live');
    }
}
