<?php

namespace App\Support;

use App\Models\Agreement;
use App\Models\Check;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\StockMovement;
use App\Services\Whatsapp\WorkChoice;
use Illuminate\Support\Collection;

/**
 * Anlaşma bakiyesi (kullanıcı 26.10: "bu anlaşmaya ne ödedim, ne kaldı?"). Ödeme / tahsilat satırı `agreement_id` ile
 * anlaşmaya bağlanır; bağsız olan "Diğer alışlar / satışlar"dır.
 *
 *   Anlaşma bakiyesi = anlaşmadan gelen (teslimat tutarı, iade düşülür) − o anlaşmaya bağlı ödemeler
 *   Diğer            = carinin bakiyesi − anlaşma bakiyeleri   → parçaların toplamı HER ZAMAN cari bakiyesi (çift sayım yok)
 *
 * Bakiye işareti yöne göre: alış anlaşmasında + = biz borçluyuz, satışta + = cari bize borçlu.
 * Arşiv: bitmiş / kapatılmış ve bakiyesi sıfır anlaşma — listede ve "Hangisi için?" sorusunda görünmez; bakiye oluşursa geri gelir.
 * Panel ("Ödeme Yaptım / Aldım", Çekler) ve WhatsApp aynı seçenekleri ve aynı cümleyi buradan alır.
 */
final class AgreementBalances
{
    /** Ödeme / tahsilat tipi → hangi yöndeki anlaşmalara gider. */
    public static function directionFor(string $ledgerType): ?string
    {
        return match ($ledgerType) {
            PartyLedgerEntry::TYPE_PAYMENT    => Agreement::DIRECTION_PURCHASE,
            PartyLedgerEntry::TYPE_COLLECTION => Agreement::DIRECTION_SALE,
            default => null,
        };
    }

    /** Bu anlaşmaya agreement_id ile bağlı ödemeler (alışta ödeme +, iade parası −; satışta tahsilat +). Toplu ödeme payı hariç. */
    public static function linkedPaid(Agreement $agreement): float
    {
        $entries = $agreement->relationLoaded('ledgerEntries') ? $agreement->ledgerEntries : $agreement->ledgerEntries()->get();
        $ours = $agreement->isPurchase() ? PartyLedgerEntry::DIRECTION_DEBIT : PartyLedgerEntry::DIRECTION_CREDIT;

        return round($entries->sum(fn (PartyLedgerEntry $e) => ($e->direction === $ours ? 1 : -1) * (float) $e->amount), 2);
    }

    /** Bu anlaşmaya ödenen: bağlı ödemeler + toplu ödemelerden düşen pay. */
    public static function paid(Agreement $agreement): float
    {
        return round(self::linkedPaid($agreement) + self::spreadShare($agreement), 2);
    }

    /** Gelen − ödenen (alışta + = borcun, satışta + = alacağın). */
    public static function balance(Agreement $agreement): float
    {
        return round($agreement->deliveredTotal() - self::paid($agreement), 2);
    }

    /** Toplu ödemelerden ("Hepsi — en eski borçtan") bu anlaşmaya düşen. */
    public static function spreadShare(Agreement $agreement): float
    {
        $party = $agreement->party;

        return $party ? (float) (self::spread($party, (string) $agreement->direction)['shares'][$agreement->id] ?? 0.0) : 0.0;
    }

    /** Ödeme / tahsilat tipinin toplu ödeme yönü (alış anlaşmasına ödeme, satış anlaşmasına tahsilat). */
    public static function spreadType(string $direction): string
    {
        return $direction === Agreement::DIRECTION_SALE ? PartyLedgerEntry::TYPE_COLLECTION : PartyLedgerEntry::TYPE_PAYMENT;
    }

    /**
     * Toplu ödeme dağıtımı (kullanıcı 08.12: "200 ödedim, 80'i bu anlaşmaya 120'si şuna — parça parça girmek istemiyorum").
     * spread=true ödemeler tarih sırasıyla, o yöndeki anlaşmaların borcuna (gelen − bağlı ödeme) EN ESKİ anlaşmadan başlayarak düşer;
     * borçlardan artan "Diğer"de kalır (forParty: other = cari bakiyesi − anlaşma bakiyeleri, çift sayım yok). Kayıt değişmez,
     * yalnız hesap: mal geldikçe dağılım da güncellenir.
     *   $exclude: hesaptan çıkarılacak ödeme (düzenlenen satır) · $extra: sona eklenen henüz yazılmamış tutar (penceredeki önizleme)
     *
     * @return array{shares: array<int, float>, excess: float, entries: array<int|string, array<int, float>>, debts: array<int, float>}
     *   shares: anlaşma id → toplu ödemelerden düşen · entries: ödeme id ('extra') → [anlaşma id → pay] · debts: toplu ödeme öncesi borç
     */
    public static function spread(Party $party, string $direction, ?int $exclude = null, float $extra = 0.0, ?Collection $agreements = null): array
    {
        $payments = PartyLedgerEntry::where('party_id', $party->id)->where('spread', true)->where('type', self::spreadType($direction))
            ->when($exclude, fn ($q) => $q->whereKeyNot($exclude))
            ->orderBy('entry_date')->orderBy('id')->get(['id', 'amount'])
            ->mapWithKeys(fn (PartyLedgerEntry $e) => [$e->id => (float) $e->amount])->all();
        if ($extra > 0.009) {
            $payments['extra'] = $extra;
        }

        $agreements ??= Agreement::where('party_id', $party->id)->with('ledgerEntries')->get()->each(fn (Agreement $a) => $a->loadForCard());
        $debts = [];
        foreach (self::oldestFirst($agreements->where('direction', $direction)) as $a) {
            $debts[$a->id] = round($a->deliveredTotal() - self::linkedPaid($a), 2);
        }

        $open = array_map(fn ($d) => max(0.0, $d), $debts);
        $shares = [];
        $entries = [];
        $excess = 0.0;
        foreach ($payments as $id => $amount) {
            $left = round($amount, 2);
            foreach ($open as $aid => $debt) {
                if ($left <= 0.009) {
                    break;
                }
                if ($debt <= 0.009) {
                    continue;
                }
                $take = round(min($debt, $left), 2);
                $open[$aid] = round($debt - $take, 2);
                $shares[$aid] = round(($shares[$aid] ?? 0.0) + $take, 2);
                $entries[$id][$aid] = $take;
                $left = round($left - $take, 2);
            }
            $excess = round($excess + max(0.0, $left), 2);
        }

        return ['shares' => $shares, 'excess' => $excess, 'entries' => $entries, 'debts' => $debts];
    }

    /** En eski anlaşma önce (anlaşma tarihi, sonra id). */
    public static function oldestFirst(Collection $agreements): Collection
    {
        return $agreements->sortBy(fn (Agreement $a) => sprintf('%012d-%012d', $a->agreement_date?->timestamp ?? 0, $a->id))->values();
    }

    /** Bekleyen çekler (verilen henüz ödenmemiş / alınan henüz tahsil edilmemiş) — özet için. */
    public static function pendingChecks(Agreement $agreement): Collection
    {
        return Check::whereIn('party_ledger_entry_id', $agreement->ledgerEntries()->pluck('id'))
            ->whereIn('status', ['issued', 'portfolio'])->orderBy('due_date')->get();
    }

    public static function archived(Agreement $agreement, ?float $balance = null): bool
    {
        return ! $agreement->isOpen() && abs($balance ?? self::balance($agreement)) < 0.01;
    }

    /**
     * Carinin anlaşmaları + bakiyeleri + "Diğer".
     *
     * @return array{rows: list<array{agreement: Agreement, balance: float, paid: float, archived: bool}>, other: array<string, float>}
     *   other[yön] = o yönden bakınca anlaşma dışı bakiye (alış: + biz borçluyuz · satış: + cari borçlu)
     */
    public static function forParty(Party $party, ?float $partyBalance = null): array
    {
        $agreements = Agreement::where('party_id', $party->id)->with('ledgerEntries')
            ->orderByDesc('agreement_date')->orderByDesc('id')->get()->each(fn (Agreement $a) => $a->loadForCard());
        // Toplu ödemelerin payı yön başına bir kez hesaplanır (anlaşma başına yeniden sorgu yok).
        $spread = [];
        foreach ($agreements->pluck('direction')->unique() as $direction) {
            $spread[$direction] = self::spread($party, (string) $direction, agreements: $agreements)['shares'];
        }
        $rows = [];
        $net = 0.0; // anlaşmaların cari bakiyesine katkısı (borç − alacak)
        foreach ($agreements as $a) {
            $paid = round(self::linkedPaid($a) + ($spread[$a->direction][$a->id] ?? 0.0), 2);
            $balance = round($a->deliveredTotal() - $paid, 2);
            $net += $a->isPurchase() ? -$balance : $balance;
            $rows[] = ['agreement' => $a, 'balance' => $balance, 'paid' => $paid, 'archived' => self::archived($a, $balance)];
        }
        $other = round(($partyBalance ?? PartyStatement::build($party)['balance']) - $net, 2);

        return ['rows' => $rows, 'other' => [Agreement::DIRECTION_SALE => $other, Agreement::DIRECTION_PURCHASE => -$other]];
    }

    /**
     * Cari ekranındaki üç kutu (kullanıcı 12.11, Düzgün Yıldırım: "ödenen 900 ama 400 küsür borç görünüyor" — 1.050.000'lik
     * yapılmamış iş gözden kaçıyordu): yön başına
     *   now       = şu an ödenecek / alınacak (yapılan iş − ödenen; tek yönlü caride Hesap Dökümü bakiyesinin AYNISI,
     *               anlaşma dışı hareketler dahil; iki yönlü caride yalnız o yöndeki anlaşmalar — alış/satış karışmaz)
     *   remaining = anlaşmada olup henüz gelmeyen (Agreement::remainingTotal — kapatılan / yalnız liste anlaşma 0)
     *   total     = now + remaining
     * İşaret yönden bakınca: alışta + = biz ödeyeceğiz, satışta + = bize ödenecek. Kayıt değişmez, yalnız gösterim.
     *
     * @param  array{rows: list<array>, other: array<string, float>}  $data  forParty() sonucu
     * @return array<string, array{now: float, remaining: float, total: float, agreements_only: bool}>
     */
    public static function totals(array $data): array
    {
        $byDirection = collect($data['rows'])->groupBy(fn (array $r) => $r['agreement']->direction);
        $mixed = $byDirection->count() > 1;
        $out = [];
        foreach ([Agreement::DIRECTION_PURCHASE, Agreement::DIRECTION_SALE] as $direction) {
            $rows = $byDirection->get($direction);
            if (! $rows) {
                continue;
            }
            $agreementsNow = (float) $rows->sum('balance');
            $now = round($mixed ? $agreementsNow : $agreementsNow + $data['other'][$direction], 2);
            $remaining = round((float) $rows->sum(fn (array $r) => $r['agreement']->remainingTotal()), 2);
            $out[$direction] = ['now' => $now, 'remaining' => $remaining, 'total' => round($now + $remaining, 2), 'agreements_only' => $mixed];
        }

        return $out;
    }

    /**
     * "Hangisi için?" seçenekleri: yöndeki arşivlenmemiş anlaşmalar, en sonda Diğer. Anlaşma yoksa boş (soru sorulmaz).
     * $editing: kayıtlı bir ödemeyi bağlarken / düzenlerken onun tutarı bulunduğu yerden geri eklenir ("öncesi" iki kez düşülmesin).
     *
     * @return list<array{id: int|null, label: string, balance: float}>
     */
    public static function choices(Party $party, string $ledgerType, ?float $partyBalance = null, ?PartyLedgerEntry $editing = null): array
    {
        $direction = self::directionFor($ledgerType);
        if ($direction === null || ! Features::agreements()) {
            return [];
        }
        $data = self::forParty($party, $partyBalance);
        $back = $editing && self::directionFor((string) $editing->type) === $direction ? (float) $editing->amount : 0.0;
        // Düzenlenen satır toplu ödemeyse payları anlaşmalara geri konur: diğer toplu ödemeler onsuz yeniden dağıtılır
        // (öncesi = o ödeme hiç yokmuş gibi). Artan kısmı "Diğer"e döner.
        $spreadBack = null;
        if ($back > 0 && $editing->spread) {
            $now = self::spread($party, $direction)['shares'];
            $without = self::spread($party, $direction, $editing->id)['shares'];
            $shares = [];
            foreach (array_keys($now + $without) as $id) {
                $shares[$id] = round(($now[$id] ?? 0.0) - ($without[$id] ?? 0.0), 2);
            }
            $spreadBack = ['shares' => $shares, 'other' => round($back - (array_sum($now) - array_sum($without)), 2)];
        }
        $options = [];
        foreach ($data['rows'] as $row) {
            $a = $row['agreement'];
            $mine = $back > 0 && ! $editing->spread && (int) $editing->agreement_id === $a->id;
            $returned = $mine ? $back : (float) ($spreadBack['shares'][$a->id] ?? 0.0);
            // Düzenlenen ödemenin düştüğü anlaşma arşivde olsa da listede kalır. Yalnız fiyat sözü (özel fiyat) ödeme almaz.
            if ($a->direction === $direction && (! $row['archived'] || $returned > 0.009) && ($returned > 0.009 || ! AgreementPrices::isPriceOnly($a))) {
                $options[] = ['id' => $a->id, 'label' => self::label($a), 'balance' => round($row['balance'] + $returned, 2)];
            }
        }
        if ($options === []) {
            return [];
        }
        $otherBack = $spreadBack ? $spreadBack['other'] : ($editing && ! $editing->agreement_id ? $back : 0.0);
        $options[] = ['id' => null, 'label' => self::otherLabel($direction), 'balance' => round($data['other'][$direction] + $otherBack, 2)];

        return $options;
    }

    /**
     * "Hepsi — en eski borçtan" seçeneği: borçlu en az 2 kalem (anlaşmalar + "Diğer", en az biri anlaşma) varsa toplam borç;
     * yoksa null (seçenek çıkmaz). Kullanıcı 08.12 Serkan Usulli: tek anlaşma 35.000 + Diğer alışlar 45.000 de toplu ödenebilmeli.
     *
     * @return array{balance: float, count: int}|null
     */
    public static function spreadChoice(Party $party, string $ledgerType, ?PartyLedgerEntry $editing = null): ?array
    {
        $owing = array_filter(self::choices($party, $ledgerType, null, $editing), fn (array $c) => $c['balance'] > 0.009);
        $agreements = array_filter($owing, fn (array $c) => $c['id'] !== null);

        return count($owing) >= 2 && $agreements !== []
            ? ['balance' => round(array_sum(array_column($owing, 'balance')), 2), 'count' => count($owing)] : null;
    }

    /**
     * Penceredeki önizleme: bu tutar "Hepsi" ile yazılırsa hangi anlaşmaya ne düşer; anlaşmalardan artan en son "Diğer"in borcuna.
     *   "Kapı: 80.000 kapanır ✅ · Diğer alışlar: 20.000 düşer, 25.000 kalır" · "… · 10.000 fazla — alacaklı olacaksın"
     */
    public static function spreadPreview(Party $party, string $ledgerType, float $amount, ?PartyLedgerEntry $editing = null): string
    {
        $direction = self::directionFor($ledgerType);
        if ($direction === null || $amount <= 0.009) {
            return '';
        }
        $agreements = Agreement::where('party_id', $party->id)->with('ledgerEntries')->get()->each(fn (Agreement $a) => $a->loadForCard());
        // Bir anlaşmaya bağlı satır "Hepsi"ye çevriliyorsa o bağ önizlemede yokmuş gibi.
        if ($editing && ! $editing->spread && $editing->agreement_id) {
            $agreements->where('id', $editing->agreement_id)
                ->each(fn (Agreement $a) => $a->setRelation('ledgerEntries', $a->ledgerEntries->reject(fn ($e) => $e->id === $editing->id)->values()));
        }
        $exclude = $editing?->spread ? $editing->id : null;
        $base = self::spread($party, $direction, $exclude, 0.0, $agreements);
        $after = self::spread($party, $direction, $exclude, $amount, $agreements);

        $parts = [];
        foreach (self::oldestFirst($agreements->where('direction', $direction)) as $a) {
            $covered = (float) ($after['entries']['extra'][$a->id] ?? 0.0);
            if ($covered <= 0.009) {
                continue;
            }
            $rest = round(($after['debts'][$a->id] ?? 0.0) - ($after['shares'][$a->id] ?? 0.0), 2);
            $parts[] = self::label($a) . ': ' . self::money($covered) . ($rest > 0.009 ? ' düşer, ' . self::money($rest) . ' kalır' : ' kapanır ✅');
        }
        $excess = round($after['excess'] - $base['excess'], 2);
        if ($excess > 0.009) {
            // "Diğer"in bugünkü borcu (düzenlenen satır geri eklenmiş hâliyle) — choices() son satırı.
            $other = (float) (collect(self::choices($party, $ledgerType, null, $editing))->firstWhere('id', null)['balance'] ?? 0.0);
            if ($other > 0.009) {
                $covered = round(min($other, $excess), 2);
                $rest = round($other - $covered, 2);
                $parts[] = self::otherLabel($direction) . ': ' . self::money($covered) . ($rest > 0.009 ? ' düşer, ' . self::money($rest) . ' kalır' : ' kapanır ✅');
                $excess = round($excess - $covered, 2);
            }
            if ($excess > 0.009) {
                $parts[] = self::money($excess) . ' fazla — ' . ($direction === Agreement::DIRECTION_SALE ? 'borçlu' : 'alacaklı') . ' olacaksın';
            }
        }

        return implode(' · ', $parts);
    }

    /** "Demir (A Blok)"; aynı kişide aynı adlı başka anlaşma varsa tarihle: "Su Tesisatı (29.10, Barbaros)". */
    public static function label(Agreement $agreement): string
    {
        $extra = array_filter([self::sameNameDate($agreement), $agreement->project?->name]);

        return $agreement->title . ($extra ? ' (' . implode(', ', $extra) . ')' : '');
    }

    /** Projesiz kısa ad (ekstre etiketi): "Demir"; aynı adlı başka anlaşma varsa "Su Tesisatı (29.10)". */
    public static function shortLabel(Agreement $agreement): string
    {
        $date = self::sameNameDate($agreement);

        return $agreement->title . ($date ? ' (' . $date . ')' : '');
    }

    /** Kullanıcı 08.12 (Düzgün Yıldırım'da 3 "Su Tesisatı"): ad tekse null; değilse anlaşma tarihi (bu yıl "29.10", değilse "29.10.2025"). */
    private static function sameNameDate(Agreement $agreement): ?string
    {
        $duplicate = Agreement::where('party_id', $agreement->party_id)->where('title', $agreement->title)->whereKeyNot($agreement->id)->exists();
        $date = $agreement->agreement_date;

        return $duplicate && $date ? $date->format($date->year === now()->year ? 'd.m' : 'd.m.Y') : null;
    }

    public static function otherLabel(string $direction): string
    {
        return $direction === Agreement::DIRECTION_SALE ? 'Diğer satışlar' : 'Diğer alışlar';
    }

    /**
     * Seçeneğin yanındaki sonuç cümlesi (kullanıcı 26.10 onayladı — tek satır, "fazla ödemiş" denmez):
     *   alış:  "80.000 borcun vardı, 55.000'e düşecek" · "25.000 borcun vardı, borcun kalmayacak ✅" ·
     *          "10.000 borcun vardı, 15.000 alacaklı olacaksın" · "borcun yok, 25.000 alacaklı olacaksın"
     *   satış: aynı cümleler alacak / borçlu sözcükleriyle.
     * Tutar henüz yazılmadıysa (panel) yalnız bugünkü durum.
     */
    public static function sentence(float $before, float $amount, string $direction): string
    {
        $sale = $direction === Agreement::DIRECTION_SALE;
        [$owe, $owed, $ourSide, $theirSide] = $sale
            ? ['alacağın', 'alacağın', 'borçlu', 'borçluydun']
            : ['borcun', 'borcun', 'alacaklı', 'alacaklıydın'];
        $before = round($before, 2);
        if ($amount <= 0.009) {
            return match (true) {
                $before > 0.009 => self::money($before) . ' ' . $owe . ' var',
                $before < -0.009 => self::money(-$before) . ' ' . $ourSide . ($sale ? 'sun' : 'sın'),
                default => $owe . ' yok',
            };
        }
        $after = round($before - $amount, 2);
        if ($before > 0.009) {
            return self::money($before) . ' ' . $owe . ' vardı, ' . match (true) {
                $after > 0.009 => self::to($after) . ' düşecek',
                $after > -0.01 => $owed . ' kalmayacak ✅',
                default => self::money(-$after) . ' ' . $ourSide . ' olacaksın',
            };
        }
        if ($before < -0.009) {
            return self::money(-$before) . ' ' . $theirSide . ', ' . self::money(-$after) . ' ' . $ourSide . ' olacaksın';
        }

        return $owe . ' yok, ' . self::money($amount) . ' ' . $ourSide . ' olacaksın';
    }

    /** Ödeme/tahsilat bir belgeyle birlikte (peşin) yazıldıysa: belgenin tek anlaşması varsa o (birden çoksa null). */
    public static function agreementOfDocument(?string $column, ?int $documentId): ?int
    {
        if (! $column || ! $documentId) {
            return null;
        }
        $ids = StockMovement::where($column, $documentId)->whereNotNull('agreement_item_id')
            ->join('agreement_items', 'agreement_items.id', '=', 'stock_movements.agreement_item_id')
            ->distinct()->pluck('agreement_items.agreement_id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    /** Tam sayı kuruşsuz: 55000 → "55.000", 1250.5 → "1.250,50". */
    public static function money(float $amount): string
    {
        $amount = round(abs($amount), 2);

        return Money::format($amount, abs($amount - round($amount)) < 0.005 ? 0 : 2);
    }

    /** Yönelme ekiyle: 55.000 → "55.000'e", 60 → "60'a", 6 → "6'ya" (son okunan sözcüğe göre). */
    public static function to(float $amount): string
    {
        $amount = round(abs($amount), 2);
        $kurus = (int) round(($amount - floor($amount)) * 100);
        $words = explode(' ', Money::words($kurus > 0 ? $kurus : $amount));
        $last = end($words) ?: 'sıfır';

        return self::money($amount) . mb_substr(WorkChoice::dative($last), mb_strlen($last));
    }
}
