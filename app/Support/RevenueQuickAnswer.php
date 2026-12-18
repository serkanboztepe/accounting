<?php

namespace App\Support;

use App\Models\PartyLedgerEntry;
use App\Models\Project;
use App\Models\Sale;
use Illuminate\Support\Carbon;

/**
 * "Dünkü ciro" / "bugünkü ciro" — AI'sız, anında cevap (kullanıcı kararı 23.11: Akkuş her gün soruyor, ajan turu ~0,30 $).
 * Yalnız mesajın TAMAMI bu sorulardan biriyse; başka bir şey eklenmişse ("dünkü ciro Araştırma", "geçen hafta") ajana gider.
 * Rakamlar MonthlyResult::forRange'den — panel, ajan ve haftalık özetle aynı.
 */
final class RevenueQuickAnswer
{
    private const PATTERN = '/^(dün|dun|bugün|bugun)\s?(kü|ku|ki|ün|un)?\s+(ciro|cirosu)$/u';

    /** Mesaj ciro sorusuysa gün, değilse null. */
    public static function day(string $body): ?Carbon
    {
        $text = mb_strtolower(strtr($body, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', preg_replace('/^[\s\p{P}]+|[\s\p{P}]+$/u', '', $text) ?? $text) ?? $text;
        if (preg_match(self::PATTERN, $text, $m) !== 1) {
            return null;
        }
        $today = now('Europe/Istanbul')->startOfDay();
        if (in_array($m[1], ['dün', 'dun'], true)) {
            return $today->subDay();
        }

        // Gece 00:00–05:00 "bugün" = biten iş günü (fırın gece kapanır; gece girilen kasa da o güne yazılır — TradeDraft ile aynı).
        return now('Europe/Istanbul')->hour < 5 ? $today->subDay() : $today;
    }

    public static function answer(string $body): ?string
    {
        $day = self::day($body);
        if (! $day) {
            return null;
        }
        $isToday = preg_match('/bug[üu]n/u', mb_strtolower($body, 'UTF-8')) === 1;
        $night = $isToday && ! $day->isSameDay(now('Europe/Istanbul'));

        return self::text($day, $isToday) . ($night
            ? "\n_Gece yarısını geçtiği için dünü (" . $day->copy()->locale('tr')->translatedFormat('j F') . ') gösterdim._' : '');
    }

    public static function text(Carbon $day, ?bool $isToday = null): string
    {
        $isToday ??= $day->isSameDay(now('Europe/Istanbul'));
        $title = ($isToday ? 'Bugünkü' : 'Dünkü') . ' ciro (' . $day->copy()->locale('tr')->translatedFormat('j F') . ')';
        $all = MonthlyResult::forRange($day, $day);
        if (abs($all['revenue']) < 0.01) {
            return '📊 ' . $title . ': satış yazılmamış.';
        }
        // Ciro = kasaya giren (peşin); veresiye satış altta ayrı (kullanıcı 18.12, herkese aynı — Akkuş: "Onur Sünnetçi'yi ciroya ekleme").
        $date = $day->toDateString();
        $credit = self::partySales($date)['credit'];
        $creditTotal = array_sum($credit);
        $ciro = round($all['revenue'] - $creditTotal, 2);

        $lines = [abs($ciro) >= 0.01 ? '📊 *' . $title . ': ' . Money::format($ciro, 0) . ' ₺*' : '📊 ' . $title . ': peşin satış yok'];
        $listed = 0.0;
        if (Features::places()) {
            foreach (Project::orderBy('name')->get(['id', 'name']) as $branch) {
                $r = MonthlyResult::forRange($day, $day, $branch->id);
                $own = round($r['revenue'] - array_sum(self::partySales($date, $branch->id)['credit']), 2);
                if (abs($own) < 0.01) {
                    continue;
                }
                $lines[] = '• ' . $branch->name . ': ' . Money::format($own, 0) . ' ₺' . self::cashCard($r['cash'], $r['bank']);
                $listed += $own;
            }
        }
        // Yere yazılmamış kişiye PEŞİN satışlar: kişi kişi.
        foreach (self::partySales($date, Features::places() ? 'none' : null)['paid'] as $name => $amount) {
            $lines[] = '• Satış — ' . $name . ': ' . Money::format($amount, 0) . ' ₺';
            $listed += $amount;
        }
        // Kalan (yere yazılmamış kasa, iade…): toplam her zaman tutsun.
        $rest = round($ciro - $listed, 2);
        if (abs($rest) >= 0.01 && abs($ciro) >= 0.01) {
            $lines[] = '• ' . (Features::places() ? 'Şubesiz / diğer' : 'Kasa / diğer') . ': ' . Money::format($rest, 0) . ' ₺';
        }
        if ($all['cash'] + $all['bank'] > 0) {
            $other = round($ciro - $all['cash'] - $all['bank'], 2);
            $lines[] = 'Nakit ' . Money::format($all['cash'], 0) . ' ₺ · Kart ' . Money::format($all['bank'], 0) . ' ₺'
                . ($other >= 0.01 ? ' · Diğer peşin ' . Money::format($other, 0) . ' ₺' : '');
        }
        if ($creditTotal >= 0.01) {
            $who = count($credit) === 1 ? (string) array_key_first($credit)
                : implode(' · ', array_map(fn ($n, $a) => $n . ' ' . Money::format($a, 0), array_keys($credit), $credit));
            $lines[] = "\n📒 Veresiye: " . Money::format($creditTotal, 0) . ' ₺ (' . $who . ')';
        }

        return implode("\n", $lines);
    }

    /**
     * Günün kişiye satışları, kişi kişi: peşin (parası o an alınan) ve veresiye. Belgeli kişili satış veresiyedir (TradeDesk::salesSummary ile
     * aynı); başlıksız cari satırının yanında aynı anda yazılmış "Satış tahsilatı" varsa o kadarı peşindir (WhatsApp "sattım, parasını aldım").
     *
     * @param  int|'none'|null  $scope  null = hepsi, int = o şube, 'none' = şubesiz
     * @return array{paid: array<string, float>, credit: array<string, float>}
     */
    public static function partySales(string $date, int|string|null $scope = null): array
    {
        $p = fn ($q) => match (true) {
            is_int($scope) => $q->where('project_id', $scope),
            $scope === 'none' => $q->whereNull('project_id'),
            default => $q,
        };
        $out = ['paid' => [], 'credit' => []];
        $add = function (string $bucket, string $name, float $amount) use (&$out) {
            if ($amount >= 0.01) {
                $out[$bucket][$name] = round(($out[$bucket][$name] ?? 0) + $amount, 2);
            }
        };
        foreach ($p(Sale::whereNotNull('party_id')->whereDate('sale_date', $date))->with('party:id,name')->get() as $s) {
            $add('credit', $s->party?->name ?? '—', (float) $s->total_amount);
        }
        $ledger = $p(PartyLedgerEntry::where('type', PartyLedgerEntry::TYPE_SALE)->whereNull('sale_id')
            ->withoutCarriedBalances()->whereDate('entry_date', $date))->with('party:id,name')->get();
        foreach ($ledger as $e) {
            $paid = $e->created_at === null ? 0.0 : (float) PartyLedgerEntry::where('party_id', $e->party_id)
                ->where('type', PartyLedgerEntry::TYPE_COLLECTION)->whereDate('entry_date', $date)
                ->where('description', 'like', 'Satış tahsilatı%')
                ->whereBetween('created_at', [$e->created_at->copy()->subSeconds(5), $e->created_at->copy()->addSeconds(5)])->sum('amount');
            $paid = min($paid, (float) $e->amount);
            $add('paid', $e->party?->name ?? '—', $paid);
            $add('credit', $e->party?->name ?? '—', (float) $e->amount - $paid);
        }

        return $out;
    }

    private static function cashCard(float $cash, float $bank): string
    {
        return $cash + $bank > 0 ? ' (nakit ' . Money::format($cash, 0) . ' · kart ' . Money::format($bank, 0) . ')' : '';
    }
}
