<?php

namespace App\Services\Agent\Ops;

use App\Support\Phone;
use App\Tenancy\Tenancy;
use Illuminate\Support\Facades\Cache;

/**
 * Cevap bekleyen sorular (03.12 denemesi: "demirin stoğunu tutayım mı?" sorusuna cevap yerine başka kayıt geldi; o iş bitince ajan
 * Kemal'in 10.000'lik demirini unuttu). Kart sırası yalnız kartları korur — sorulan ama cevaplanmayan iş burada 24 saat tutulur:
 * ajan her turda görür, araya giren kayıt onaylanınca kod soruyu cevabın altına yeniden ekler (ajanın hafızasına kalmaz).
 *
 * Kapanış: sorunun mesajındaki tutar kaydedilir/iptal edilirse (o iş çözüldü), müşteri vazgeçerse ya da 24 saat dolarsa.
 * Kayıt değil — önbellek (müşteri verisi değil, konuşma durumu).
 */
final class PendingQuestions
{
    private const HOURS = 24;

    private const MAX = 3;

    private static function key(string $phone): string
    {
        return Tenancy::key('agent-pending-q:' . Phone::normalize($phone));
    }

    /** @return list<array{id:string, question:string, source:string, numbers:list<float>, at:int}> eskiden yeniye */
    public static function all(string $phone): array
    {
        return array_values(array_filter((array) Cache::get(self::key($phone), []),
            fn ($q) => is_array($q) && ($q['at'] ?? 0) >= now()->subHours(self::HOURS)->getTimestamp()));
    }

    /** Sorulan soru + sorunun doğduğu müşteri mesajı (içindeki tutarlar kapanış için). Aynı mesajın ikinci sorusu öncekinin yerine geçer. */
    public static function add(string $phone, string $question, string $source): void
    {
        $numbers = array_values(array_filter(Numbers::in($source), fn ($n) => $n >= 100));
        $list = array_values(array_filter(self::all($phone), fn ($q) => $q['source'] !== $source));
        if ($numbers === [] && $list !== []) {
            // Tutarsız cevaba gelen ikinci soru ("2" → "kaç çuval?") aynı işin devamıdır: son sorunun yerine geçer, işin tutarı korunur.
            $last = array_pop($list);
            $list[] = ['question' => $question, 'at' => now()->getTimestamp()] + $last;
            Cache::put(self::key($phone), $list, now()->addHours(self::HOURS));

            return;
        }
        $list[] = ['id' => substr(sha1($question . microtime()), 0, 8), 'question' => $question, 'source' => mb_substr($source, 0, 300),
            'numbers' => $numbers, 'at' => now()->getTimestamp()];
        Cache::put(self::key($phone), array_slice($list, -self::MAX), now()->addHours(self::HOURS));
    }

    /**
     * Bir kayıt onaylandı ya da kart iptal edildi: tutarı o kayıtta geçen sorular çözülmüş sayılır (ör. "10.000 demir" sorusu, 10.000'lik
     * alış yazılınca ya da vazgeçilince). Tutarsız soru bu yolla kapanmaz — 24 saat ya da müşterinin vazgeçmesi.
     *
     * @param  list<float|int|string>  $amounts
     */
    public static function resolveByAmounts(string $phone, array $amounts): void
    {
        $amounts = array_map('floatval', $amounts);
        $keep = array_values(array_filter(self::all($phone), fn ($q) => $q['numbers'] === []
            || array_filter($q['numbers'], fn ($n) => array_filter($amounts, fn ($a) => abs($a - $n) < 0.5)) === []));
        Cache::put(self::key($phone), $keep, now()->addHours(self::HOURS));
    }

    public static function clear(string $phone): void
    {
        Cache::forget(self::key($phone));
    }

    /** En eski bekleyen soru (yeniden sorulacak). */
    public static function oldest(string $phone): ?array
    {
        return self::all($phone)[0] ?? null;
    }
}
