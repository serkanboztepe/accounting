<?php

namespace App\Support;

use App\Models\Check;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Çek ciro (kullanıcı 19.12): elimizdeki (alınmış, "portfolio") çeki başkasına vermek. Panel ("Ciro et") ve WhatsApp ("Özkan'ın çekini
 * Teknolift'e ciro ettim") AYNI yoldan yazar:
 *  - çeki alan kişinin hesabına her çek için ayrı ÖDEME satırı (çek tutarı, ciro günü) — ona olan borç düşer;
 *  - çek "endorsed" olur, ödeme satırı endorsed_entry_id ile bağlanır. Vade değişmez; elimdeki çeklerden ve vade hatırlatmasından düşer.
 * Çeki bize verenin hesabına dokunulmaz (o çeki verdiği gün tahsilat yazılmıştı).
 * Geri alma: ödeme silinir (ya da çok çekli satırdan bu çekin payı düşer), çek yeniden elde. Ödeme satırı başka yoldan silinirse
 * (WhatsApp "geri al", panelden silme) çek kendiliğinden ele döner (PartyLedgerEntry::deleting → released).
 */
final class CheckEndorsement
{
    public const STATUS = 'endorsed';

    /** Ciro edilebilir mi: alınmış, elde duran çek. */
    public static function canEndorse(Check $check): bool
    {
        return $check->status === 'portfolio';
    }

    /** Firmada elde duran (alınmış, ciro edilebilir) çek var mı — yoksa panelde ciro düğmesi ve "Elimdeki" sekmesi görünmez. */
    public static function anyInHand(): bool
    {
        return Check::where('status', 'portfolio')->exists();
    }

    /** Ödeme satırının açıklaması: "Çek ciro — ÖZKAN VARLI çeki no 0018407 · vade 30.04.2027". */
    public static function description(Check $check, ?string $note = null): string
    {
        $what = trim(implode(' ', array_filter([
            'Çek ciro —',
            $check->party?->name ? $check->party->name . ' çeki' : 'çek',
            $check->check_number ? 'no ' . $check->check_number : null,
        ])));

        return $what . ($check->due_date ? ' · vade ' . $check->due_date->format('d.m.Y') : '') . (filled($note) ? ' · ' . trim($note) : '');
    }

    /**
     * @param  iterable<Check>  $checks
     * @return list<PartyLedgerEntry> yazılan ödeme satırları
     */
    public static function endorse(iterable $checks, Party $to, Carbon|string|null $date = null, ?string $note = null): array
    {
        $day = $date ? Carbon::parse($date)->toDateString() : now('Europe/Istanbul')->toDateString();

        return DB::transaction(function () use ($checks, $to, $day, $note) {
            $out = [];
            foreach ($checks as $check) {
                $check = Check::whereKey($check->id)->lockForUpdate()->first();
                if (! $check || ! self::canEndorse($check)) {
                    throw new InvalidArgumentException('Çek elde değil (ciro edilmiş, tahsil edilmiş ya da verilmiş): '
                        . ($check?->check_number ?: '#' . ($check?->id ?? '?')));
                }
                $entry = PartyLedgerEntry::create([
                    'party_id' => $to->id,
                    'entry_date' => $day,
                    'type' => PartyLedgerEntry::TYPE_PAYMENT,
                    'payment_type' => 'check',
                    'amount' => $check->amount,
                    'description' => self::description($check, $note),
                ]);
                $check->update(['status' => self::STATUS, 'endorsed_entry_id' => $entry->id]);
                $out[] = $entry;
            }

            return $out;
        });
    }

    /** Ciroyu geri al: ödeme satırı gider (çok çekliyse yalnız bu çekin payı düşer), çek yeniden elde. */
    public static function undo(Check $check): void
    {
        DB::transaction(function () use ($check) {
            $entry = $check->endorsedEntry;
            $check->update(['status' => 'portfolio', 'endorsed_entry_id' => null]);
            if (! $entry) {
                return;
            }
            $rest = round((float) $entry->amount - (float) $check->amount, 2);
            Check::where('endorsed_entry_id', $entry->id)->exists() && $rest > 0.009
                ? $entry->update(['amount' => Money::store($rest)])
                : $entry->delete();
        });
    }

    /** Ödeme satırı silinirken (geri al / panelden silme): bağlı ciro çekleri ele döner. */
    public static function released(PartyLedgerEntry $entry): void
    {
        foreach (Check::where('endorsed_entry_id', $entry->id)->get() as $check) {
            $check->update(['status' => 'portfolio', 'endorsed_entry_id' => null]);
        }
    }

    /** Listede: "→ TEKNOLİFT (14.11.2026)". */
    public static function target(Check $check): ?string
    {
        $entry = $check->endorsedEntry;

        return $entry ? '→ ' . ($entry->party?->name ?? '?') . ' (' . $entry->entry_date?->format('d.m.Y') . ')' : null;
    }
}
