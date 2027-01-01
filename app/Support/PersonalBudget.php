<?php

namespace App\Support;

use App\Models\Expense;
use App\Models\PartyLedgerEntry;
use Illuminate\Support\Carbon;

/**
 * Kişisel hesap "Aylık Durum" (01.01.2027, kullanıcı kararı): Gelir − Gider = Kalan.
 *   gelir = kişilerden "Para aldım" (tahsilat) − karşılıksız çek; devir satırları ("Borç/Alacak kaydı") sayılmaz
 *   gider = Giderler
 * Kişilere yapılan ödeme ("Ödeme yaptım") sonuca GİRMEZ — borç verme/geri ödeme olabilir; bilgi satırıdır.
 * İşletmelerin Ay Sonucu'ndan (MonthlyResult, tahsilat saymaz) tamamen ayrı; yalnız hub'da "Kişisel hesap" açık firmada.
 */
final class PersonalBudget
{
    public static function forMonth(Carbon $month): array
    {
        return self::forRange($month->copy()->startOfMonth(), $month->copy()->endOfMonth());
    }

    public static function forRange(Carbon $fromDate, Carbon $toDate): array
    {
        $from = $fromDate->toDateString();
        $to = $toDate->toDateString();

        $incomeRows = PartyLedgerEntry::query()
            ->whereIn('type', [PartyLedgerEntry::TYPE_COLLECTION, PartyLedgerEntry::TYPE_CHECK_BOUNCED])
            ->withoutCarriedBalances()
            ->whereBetween('entry_date', [$from, $to])
            ->with('party:id,name')
            ->get(['id', 'party_id', 'type', 'amount']);
        $signed = fn (PartyLedgerEntry $e) => ($e->type === PartyLedgerEntry::TYPE_CHECK_BOUNCED ? -1 : 1) * (float) $e->amount;
        $income = round((float) $incomeRows->sum($signed), 2);
        $incomeBySource = $incomeRows->groupBy('party_id')
            ->map(fn ($rows) => ['name' => $rows->first()->party?->name ?? 'Kişisiz', 'amount' => round((float) $rows->sum($signed), 2)])
            ->filter(fn ($r) => abs($r['amount']) >= 0.01)
            ->sortByDesc('amount')->values()->all();

        $expenseRows = Features::expenses()
            ? Expense::query()->whereBetween('expense_date', [$from, $to])->with('category:id,name')->get(['id', 'expense_category_id', 'amount'])
            : collect();
        $expenses = round((float) $expenseRows->sum(fn ($e) => (float) $e->amount), 2);
        $expensesByCategory = $expenseRows->groupBy('expense_category_id')
            ->map(fn ($rows) => ['name' => $rows->first()->category?->name ?? 'Kategorisiz', 'amount' => round((float) $rows->sum(fn ($e) => (float) $e->amount), 2)])
            ->sortByDesc('amount')->values()->all();

        $payments = round((float) PartyLedgerEntry::query()
            ->where('type', PartyLedgerEntry::TYPE_PAYMENT)
            ->withoutCarriedBalances()
            ->whereBetween('entry_date', [$from, $to])
            ->sum('amount'), 2);

        return [
            'from'                 => $fromDate->copy()->startOfDay(),
            'to'                   => $toDate->copy()->startOfDay(),
            'label'                => MonthlyResult::rangeLabel($fromDate, $toDate),
            'income'               => $income,
            'income_by_source'     => $incomeBySource,
            'expenses'             => $expenses,
            'expenses_by_category' => $expensesByCategory,
            'payments'             => $payments,
            'result'               => round($income - $expenses, 2),
        ];
    }

    /** Son N ay (en yeni üstte). */
    public static function lastMonths(int $count = 12, ?Carbon $now = null): array
    {
        $now = ($now ?? now(\App\Models\Reminder::TIMEZONE))->copy()->startOfMonth();

        return collect(range(0, $count - 1))
            ->map(fn (int $i) => self::forMonth($now->copy()->subMonthsNoOverflow($i)))
            ->all();
    }
}
