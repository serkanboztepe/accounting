<?php

namespace App\Services\Whatsapp;

use App\Models\PartyLedgerEntry;
use App\Models\Project;
use App\Models\WhatsappPendingExpense;
use App\Support\FeatureSettings;
use App\Support\Features;
use App\Support\Labels;
use App\Support\Phone;
use Illuminate\Support\Collection;

/**
 * Proje / Şube sorusu — TEK mekanizma (müteahhitte "Proje", fırında "Şube"; ad Labels::project()).
 * Gider, alış, satış ve kasada sorulur; ödeme/tahsilatta sorulmaz (maliyet zaten alışta/giderde).
 *  - mesajda adı geçtiyse (AI project_id doldurdu) ya da tek proje/şube varsa sorulmaz;
 *  - öneri: o carinin son kaydının şubesi; carisizse bu numaranın son 5 aynı tür kaydı hep aynı şubeyse o
 *    (Akkuş 0553 = Ergenekon; iki şube giren Emre'ye sorulur) — *evet* öneriyi kabul eder;
 *  - numara seçer, 0 = genel / ortak (şubesiz);
 *  - peşin kasa (ciro) şubeli firmada ZORUNLU: seçilmeden kaydedilmez.
 */
final class ProjectChoice
{
    // Anlaşma + anlaşmadan teslim (22.10: proje sorulmadı, tuğla Genel'e gitti) — teslimatta yalnız anlaşmanın projesi yoksa sorulur.
    public const KINDS = [ExpenseExtractor::KIND_EXPENSE, ExpenseExtractor::KIND_PURCHASE, ExpenseExtractor::KIND_SALE,
        ExpenseExtractor::KIND_TRADE_SALE, ExpenseExtractor::KIND_TRADE_PURCHASE, ExpenseExtractor::KIND_SALARY,
        ExpenseExtractor::KIND_AGREEMENT, ExpenseExtractor::KIND_AGREEMENT_DELIVERY];

    /**
     * Maliyet yazan türler: proje/şube HER ZAMAN sorulur, hatırlanmaz (kullanıcı 22.10: "her zaman sorsun, hatırlamasın, öyle hata
     * olur" — Gül Mobilya "320 dolap" önceki teslimatın projesine yazılıyordu; "stoklu alım yoksa şube de olsa proje de olsa maliyeti
     * arttırır"). "(son)" önerisi yok, tek proje olsa da sorulur, *evet* numaranın yerine geçmez; mesajda adı geçerse sorulmaz.
     * Stoğa giren alım genel (applies false). Satış/kasa eskisi gibi (öneri + kasada zorunlu).
     */
    public const COST_KINDS = [ExpenseExtractor::KIND_EXPENSE, ExpenseExtractor::KIND_PURCHASE, ExpenseExtractor::KIND_TRADE_PURCHASE,
        ExpenseExtractor::KIND_SALARY, ExpenseExtractor::KIND_AGREEMENT, ExpenseExtractor::KIND_AGREEMENT_DELIVERY];

    /** Satış tarafı türleri (yer sorusu "Satış" ayarına bakar; müşterinin şantiyesi modunda liste müşterinin). */
    public const SALE_KINDS = [ExpenseExtractor::KIND_SALE, ExpenseExtractor::KIND_TRADE_SALE];

    /** Kayıt türü → hub ayar grubu (sale | purchase | expense); yer sorulmayan tür null. */
    public static function group(array $d): ?string
    {
        $kind = $d['kind'] ?? ExpenseExtractor::KIND_EXPENSE;
        $agreementSale = ($d['agreement_direction'] ?? null) === 'sale' || ($d['delivery_direction'] ?? null) === 'sale';

        return match (true) {
            in_array($kind, self::SALE_KINDS, true) => 'sale',
            in_array($kind, [ExpenseExtractor::KIND_AGREEMENT, ExpenseExtractor::KIND_AGREEMENT_DELIVERY], true) && $agreementSale => 'sale',
            in_array($kind, [ExpenseExtractor::KIND_PURCHASE, ExpenseExtractor::KIND_TRADE_PURCHASE,
                ExpenseExtractor::KIND_AGREEMENT, ExpenseExtractor::KIND_AGREEMENT_DELIVERY], true) => 'purchase',
            in_array($kind, [ExpenseExtractor::KIND_EXPENSE, ExpenseExtractor::KIND_SALARY], true) => 'expense',
            // Üretim (çiftlik: süt) yalnız ürünlü alış yere yazılan firmada yere yazılır.
            $kind === ExpenseExtractor::KIND_PRODUCTION && Features::placeCost() => 'purchase',
            default => null,
        };
    }

    /** Müşterinin şantiyesi modunda satış: liste yalnız o müşterinin açık şantiyeleri. */
    private static function customerSites(array $d): bool
    {
        return Features::placeSaleCustomer() && in_array($d['kind'] ?? null, self::SALE_KINDS, true);
    }

    public static function alwaysAsk(array $d): bool
    {
        // Var olan borcun ödenmesi (kira ödendi, borç kapandı) yeni maliyet değil — gider zaten kendi projesinde.
        return in_array($d['kind'] ?? ExpenseExtractor::KIND_EXPENSE, self::COST_KINDS, true)
            && empty($d['settles_expense_id']) && empty($d['debt_repayment'])
            // Anlaşmalı SATIŞ / teslim ettiğimiz mal gelir, maliyet değil — eski davranış.
            && ($d['agreement_direction'] ?? null) !== 'sale' && ($d['delivery_direction'] ?? null) !== 'sale';
    }

    public static function applies(array $d): bool
    {
        $kind = $d['kind'] ?? ExpenseExtractor::KIND_EXPENSE;
        // Maaştan kesinti (27.10) maliyet değil, para da çıkmaz — proje sorulmaz.
        if (! empty($d['salary_deduction'])) {
            return false;
        }
        // Yeni kuraldaki personelin maaş ödemesi (plan v4): maaş Genel'de, ödeme maliyet değil — proje sorulmaz.
        if (EmployeeDraft::isPayroll($d)) {
            return false;
        }
        // 26.12: paketten bağımsız — hub "WhatsApp'ta sorulsun: Satış / Alış / Gider" (Features::placeAsk). Eski mimar kuralı
        // (yalnız giderde), stoklu alış istisnası (fırın) ve "yalnız satışta" bu ayardan türetilir (Features::legacyPlaceAsk).
        $group = self::group($d);

        return $group !== null && Features::placeAsk($group);
    }

    private static function hasStockItem(array $d): bool
    {
        foreach ($d['items'] ?? [] as $item) {
            if (! empty($item['product_id']) || ! empty($item['new'])) {
                return true;
            }
        }

        return false;
    }

    /** @return Collection<int, Project> sabit sıra — menü numaraları bununla */
    public static function projects(array $d = []): Collection
    {
        // Müşterinin şantiyesi: satışta yalnız bu müşterinin açık şantiyeleri (müşteri yoksa hiç — Genel).
        if (self::customerSites($d)) {
            $partyId = (int) ($d['party_id'] ?? 0);

            return TurnTrace::read('ProjectChoice::projects:' . $partyId, fn () => Project::where('party_id', $partyId ?: 0)
                ->whereIn('status', \App\Support\SiteProjects::OPEN)->orderBy('id')->take(30)->get(['id', 'name'])->values());
        }

        // Eski gider menüsüyle aynı sıra (müteahhit "2" yazma alışkanlığı bozulmasın): iptal hariç, eklenme sırası.
        return TurnTrace::read('ProjectChoice::projects', fn () => Project::whereNotIn('status', ['cancelled'])->orderBy('id')->take(30)->get(['id', 'name'])->values());
    }

    /** Taslağa şube bilgisini yerleştir (mesajdan / tek şube / öneri / soru). */
    public static function prepare(array $d, string $phone): array
    {
        unset($d['project_suggested'], $d['project_needed'], $d['project_from_product']);
        // Hub'da bu kayıt türünde "WhatsApp'ta sorulsun" kapalı → yere yazılmaz, Genel (mesajda yer adı geçse de; ör. fırında
        // ürünlü alış stok ortak — Serkan 16.10). Maaş kesintisi / bordro ödemesi kendi kuralıyla (applies) — dokunulmaz.
        if (($group = self::group($d)) !== null && ! Features::placeAsk($group)
            && empty($d['salary_deduction']) && ! EmployeeDraft::isPayroll($d)) {
            $d['project_id'] = $d['project_name'] = null;

            return $d;
        }
        // Müşterinin şantiyesi: başka müşterinin şantiyesi seçilmişse (AI tüm listeden seçti) bırakılır — bu müşterinin listesinden sorulur.
        if (self::customerSites($d) && ! empty($d['project_id']) && ! empty($d['party_id'])
            && ! self::projects($d)->contains('id', (int) $d['project_id'])) {
            $d['project_id'] = null;
        }
        if (! self::applies($d) || ! empty($d['project_id']) || ! empty($d['project_name']) || ! empty($d['project_choice_done'])) {
            return $d;
        }
        $projects = self::projects($d);
        if ($projects->isEmpty()) {
            // Hiç proje yokken sessizce Genel'e düşüyordu (Kaya İnşaat 06.11) — 26.12: hub'da sorulan her türde adı istenir
            // (paketten bağımsız). Müşterinin şantiyesi: şantiyesi olmayan müşteri sorulmaz, Genel.
            if (self::alwaysAsk($d) || self::everySale($d)) {
                $d['project_needed'] = true;
            }

            return $d;
        }
        if (self::alwaysAsk($d)) {
            $d['project_needed'] = true;

            return $d;
        }
        // Müşterinin şantiyesi: tek şantiye de kendiliğinden seçilmez (malzeme satışı Genel olabilir) — ürün kuralı / soru.
        if ($projects->count() === 1 && ! self::customerSites($d)) {
            $d['project_id'] = $projects->first()->id;

            return $d;
        }
        // Satışta yeri ürün belirler (23.12, Çiftlik: süt hep Çiftlik'ten — 12 satışta 12 kez aynı soru): satılan ürünler bugüne kadar
        // (satış + üretim) hep tek yerden çıktıysa o yer, sorulmaz. Emin değilse (birden çok yer / ilk satış) aşağıdaki öneri + liste.
        if ($place = self::productPlace($d, $projects->pluck('id')->all())) {
            $d['project_id'] = $place;
            $d['project_from_product'] = true;

            return $d;
        }
        if ($suggest = self::suggest($d, $phone, $projects->pluck('id')->all())) {
            $d['project_id'] = $suggest;
            $d['project_suggested'] = true;

            return $d;
        }
        // "Yalnız kasa satışında" (fırın, Akkuş): veresiye / kişiye satışta yer sorulmaz — mesajda geçerse yazılır, yoksa Genel.
        if (self::group($d) === 'sale' && Features::placeSale() === FeatureSettings::PLACE_SALE_CASH && ! self::isCashSale($d)) {
            return $d;
        }
        $d['project_needed'] = true;

        return $d;
    }

    /** "Her satışta" (müteahhit): satış yeri seçilmeden / "Genel" denmeden kaydedilmez. */
    private static function everySale(array $d): bool
    {
        // Anlaşmalı satış / teslim kendi kuralıyla (projesi anlaşmadan gelir) — yalnız düz satış.
        return in_array($d['kind'] ?? null, self::SALE_KINDS, true) && Features::placeSale() === FeatureSettings::PLACE_SALE_EVERY;
    }

    /** Kasa (peşin satış) şubeli firmada şubesiz kaydedilmez. */
    public static function blocker(array $d): ?string
    {
        // Müşterinin şantiyesi (26.12): şantiyesi olan müşteriye satışta sorulur — ajan yolu soru satırını kartta göstermez,
        // engellemezsek sessizce Genel'e düşerdi.
        if (! empty($d['project_needed']) && (self::customerSites($d) || self::everySale($d)) && self::applies($d)) {
            if (self::projects($d)->isEmpty()) {
                return 'Hangi ' . mb_strtolower(Labels::project()) . '? Adını yaz, yeni açılır (0 = Genel).';
            }

            return 'Hangi ' . mb_strtolower(Labels::project()) . '? Numarasını yaz (0 = Genel) ' . self::newNameHint() . '.';
        }
        if (! empty($d['project_needed']) && self::isCashSale($d)) {
            return 'Hangi ' . mb_strtolower(Labels::project()) . '? Numarasını yaz.';
        }
        if (! empty($d['project_needed']) && self::alwaysAsk($d) && self::applies($d)) {
            if (self::projects($d)->isEmpty()) {
                return 'Hangi ' . mb_strtolower(Labels::project()) . '? Adını yaz (0 = Genel).';
            }

            return 'Hangi ' . mb_strtolower(Labels::project()) . '? Numarasını yaz (0 = Genel)'
                . (self::offersNewName($d) ? ' ' . self::newNameHint() . '.' : '.');
        }

        return null;
    }

    /** Özete eklenecek satırlar. */
    public static function lines(array $d): array
    {
        if (! self::applies($d)) {
            return [];
        }
        $label = Labels::project();
        $projects = self::projects($d);
        $icon = $label === 'Şube' ? '🏪' : '🏗';
        // Tek soru, bütün seçenekler (kullanıcı 20.10: "projeleri sorsun, başka seçim yapabileyim; 2 / 0 yazınca kaydetsin"):
        // "🏗 Hangi proje? *1* Fatih (son) · *2* Atatürk · *0* Genel" — öneri "(son)" ile işaretli, numara seçince kayıt.
        // Kalabalıksa (>6) alt alta.
        if (! empty($d['project_suggested']) || ! empty($d['project_needed'])) {
            $suggested = ! empty($d['project_suggested']) ? ($d['project_id'] ?? null) : null;
            $hint = $d['project_hint'] ?? null; // anlaşmanın projesi — işaret, seçim değil
            $inline = $projects->count() <= 6;
            $choices = $projects->map(function ($p, $i) use ($inline, $suggested, $hint) {
                $name = $p->name . ($suggested !== null && (int) $p->id === (int) $suggested ? ' (son)' : '')
                    . ($hint !== null && (int) $p->id === (int) $hint ? ' (anlaşmadaki)' : '');

                return $inline ? '*' . ($i + 1) . '* ' . $name : '   ' . ($i + 1) . ') ' . $name;
            })->all();
            if (! (self::isCashSale($d) && $suggested === null)) {
                $choices[] = $inline ? '*0* Genel' : '   0) Genel / ortak';
            }
            $head = "{$icon} Hangi " . mb_strtolower($label) . '?';
            // Hiç kayıt yok: tek çıkış adını yazmak (Kaya İnşaat 06.11).
            if ($projects->isEmpty()) {
                $example = Features::placeCost() ? '"Tarla 123/50"' : '"Çamlık Konutları"';

                return [$head . ' Henüz ' . mb_strtolower($label) . " yok — adını yaz (ör. {$example}) · *0* Genel"];
            }
            // Çiftlik + müteahhit: menüden çıkış — yeni ad yazılabilir (Oktay 28.10 "Tarla" yazdı, menü tekrar geldi).
            if (self::offersNewName($d)) {
                $choices[] = ($inline ? '' : '   ') . self::newNameHint();
            }

            return $inline ? [$head . ' ' . implode(' · ', $choices)] : array_merge([$head], $choices);
        }
        if (! empty($d['project_id']) && ($p = Project::find($d['project_id']))) {
            if (! empty($d['project_from_product'])) {
                $names = collect($d['items'] ?? [])->pluck('description')->filter()->unique()->values();
                $what = $names->count() === 1 ? mb_strtolower((string) $names->first()) : 'bu ürünler';

                return ["{$icon} {$label}: {$p->name} ({$what} hep buradan — değiştirmek için " . mb_strtolower($label) . ' adını yaz)'];
            }

            return ["{$icon} {$label}: {$p->name}"];
        }
        if (! empty($d['project_name'])) {
            return ["{$icon} {$label}: {$d['project_name']} (yeni)"];
        }

        return [];
    }

    /** Menü gösterildiyse numara cevabı: 0 = genel, n = n. şube; geçersizse null. */
    public static function choose(array $d, int $n): ?array
    {
        if (empty($d['project_suggested']) && empty($d['project_needed'])) {
            return null;
        }
        if ($n === 0) {
            return array_merge($d, ['project_id' => null, 'project_name' => null, 'project_choice_done' => true,
                'project_suggested' => false, 'project_needed' => false]);
        }
        $p = self::projects($d)->get($n - 1);

        return $p ? array_merge($d, ['project_id' => $p->id, 'project_name' => null, 'project_choice_done' => true,
            'project_suggested' => false, 'project_needed' => false]) : null;
    }

    /**
     * Menüde "yeni adı yaz" çıkışı (AI liste dışı adı `project_name` yapar, onayla açılır): çiftlik (yer) + müteahhit (proje,
     * kullanıcı 06.11 — yeni şantiye WhatsApp'tan da açılır). Mimar (Ferhat) ve şubeli fırın eskisi gibi.
     */
    public static function offersNewName(array $d = []): bool
    {
        return Features::placeCost() || config('app.profile') === 'muteahhit' || ($d !== [] && (self::customerSites($d) || self::everySale($d)));
    }

    public static function newNameHint(): string
    {
        if (Features::placeSaleCustomer()) {
            return 'ya da yeni ' . mb_strtolower(Labels::project()) . ' adı yaz';
        }

        return Features::placeCost() ? 'ya da yeni yerin adını yaz' : 'ya da yeni projenin adını yaz';
    }

    /**
     * Ajan yolu kartı (26.12): menü satırı ("Hangi …?") gösterilmez — soru blocker ile sorulur. Önerilen yer (müşterinin son yeri)
     * kartta açıkça yazar; eskiden menüyle birlikte silinip sessizce kayda geçiyordu.
     */
    public static function agentLines(array $d): array
    {
        if (! empty($d['project_suggested']) && empty($d['project_needed']) && ! empty($d['project_id']) && self::applies($d)
            && ($p = Project::find($d['project_id']))) {
            $label = Labels::project();
            $icon = $label === 'Şube' ? '🏪' : '🏗';

            return ["{$icon} {$label}: {$p->name} (son kayıttaki — değiştirmek için " . mb_strtolower($label) . ' adını yaz)'];
        }

        return array_values(array_filter(self::lines($d), fn ($l) => ! str_contains($l, 'Hangi')));
    }

    public static function menuShown(array $d): bool
    {
        return ! empty($d['project_suggested']) || ! empty($d['project_needed']);
    }

    private static function isCashSale(array $d): bool
    {
        return ($d['kind'] ?? null) === ExpenseExtractor::KIND_TRADE_SALE && ! empty($d['paid'])
            && empty($d['party_id']) && empty($d['party_name']);
    }

    /** @param  list<int>  $activeIds */
    /**
     * Satılan ürünlerin yeri: her kalem kartlı ürün ve hepsi geçmişte (satış + üretim hareketleri) yalnız TEK yerden çıktıysa o yer.
     * Kartsız / yeni ürün, geçmişi olmayan ürün ya da birden çok yer → null (sorulur).
     */
    private static function productPlace(array $d, array $activeIds): ?int
    {
        if (($d['kind'] ?? null) !== ExpenseExtractor::KIND_TRADE_SALE || empty($d['items'])) {
            return null;
        }
        $productIds = [];
        foreach ($d['items'] as $item) {
            if (empty($item['product_id']) || ! empty($item['new'])) {
                return null;
            }
            $productIds[] = (int) $item['product_id'];
        }
        $places = \App\Models\StockMovement::whereIn('product_id', $productIds)
            ->whereIn('reason', [\App\Models\StockMovement::REASON_SALE, \App\Models\StockMovement::REASON_PRODUCTION])
            ->get(['product_id', 'project_id']);
        // Her ürünün geçmişi olmalı; bir kez bile Genel'e (yersiz) yazıldıysa emin değil; toplamda tek yer.
        if ($places->pluck('product_id')->unique()->count() !== count(array_unique($productIds)) || $places->contains('project_id', null)) {
            return null;
        }
        $ids = $places->pluck('project_id')->map(fn ($id) => (int) $id)->unique()->values();

        return $ids->count() === 1 && in_array($ids->first(), $activeIds, true) ? $ids->first() : null;
    }

    private static function suggest(array $d, string $phone, array $activeIds): ?int
    {
        // Carinin son şubeli hareketi (alış / satış).
        if (! empty($d['party_id'])) {
            $id = PartyLedgerEntry::where('party_id', $d['party_id'])->whereNotNull('project_id')
                ->orderByDesc('entry_date')->orderByDesc('id')->value('project_id');
            if ($id && in_array((int) $id, $activeIds, true)) {
                return (int) $id;
            }
        }
        // Bu numaranın son 5 aynı tür kaydı hep aynı şubeyse o (Akkuş 0553 = hep Ergenekon kasası).
        $recent = WhatsappPendingExpense::where('phone', $phone)->where('status', 'confirmed')
            ->latest('id')->limit(30)->get()
            ->filter(fn ($p) => ($p->extracted['kind'] ?? null) === ($d['kind'] ?? null) && ! empty($p->extracted['project_id']))
            ->take(5)
            ->map(fn ($p) => (int) $p->extracted['project_id'])
            ->unique();

        return $recent->count() === 1 && in_array($recent->first(), $activeIds, true) ? $recent->first() : null;
    }
}
