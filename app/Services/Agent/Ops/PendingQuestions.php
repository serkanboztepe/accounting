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
 * 12.12 (Çiftlik fiş fotoğrafı, Ferhat "hangisi bitti? → 2"): cevaplanan soru yine soruldu — müşteri mesajında tutar yoksa sorunun
 * kendi tutarı alınır; yalnız seçenek numarasıyla verilen cevap ve ajanın "bu mesaj şu sorunun cevabı" işareti soruyu cevaplanmış
 * sayar (kayıt silinmez, "answered" olur: aynı işin devam sorusu tutarı korusun diye).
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

    /** @return list<array{id:string, question:string, source:string, numbers:list<float>, at:int, answered?:bool, reasked?:bool}> eskiden yeniye (cevaplanmışlar dahil) */
    public static function all(string $phone): array
    {
        return array_values(array_filter((array) Cache::get(self::key($phone), []),
            fn ($q) => is_array($q) && ($q['at'] ?? 0) >= now()->subHours(self::HOURS)->getTimestamp()));
    }

    /** Hâlâ cevap bekleyenler (ajan bağlamı + yeniden sorma). @return list<array> */
    public static function open(string $phone): array
    {
        return array_values(array_filter(self::all($phone), fn ($q) => empty($q['answered'])));
    }

    /** Sorudaki para tutarları (100 ve üstü) — müşteri mesajında tutar yoksa (fotoğraf, belge) işin tutarı sorunun içindedir. @return list<float> */
    private static function amounts(string $text): array
    {
        return array_values(array_filter(Numbers::in($text), fn ($n) => $n >= 100));
    }

    /** Sorulan soru + sorunun doğduğu müşteri mesajı (içindeki tutarlar kapanış için). Aynı mesajın ikinci sorusu öncekinin yerine geçer. */
    public static function add(string $phone, string $question, string $source): void
    {
        $numbers = self::amounts($source);
        $list = array_values(array_filter(self::all($phone), fn ($q) => $q['source'] !== $source));
        $last = end($list) ?: null;
        $sameJob = $last !== null && ($numbers === [] || array_filter($numbers, fn ($n) => array_filter($last['numbers'], fn ($q) => abs($q - $n) < 0.5)) !== []);
        if ($sameJob) {
            // Cevaba gelen ikinci soru aynı işin devamıdır, son sorunun yerine geçer: cevapta tutar yok ("2" → "kaç çuval?") ya da
            // cevap sorunun tutarını tekrarlıyor (17.12 Alim: "90 bine sattım…" → "kime sattın?"; ilk soru ayrıca yeniden sorulmaz).
            array_pop($list);
            $merged = array_values(array_unique([...$last['numbers'], ...$numbers], SORT_REGULAR));
            $list[] = ['question' => $question, 'at' => now()->getTimestamp(), 'answered' => false,
                'customer_amount' => ! empty($last['customer_amount']) || $numbers !== [],
                'numbers' => $merged !== [] ? $merged : self::amounts($question)] + $last;
            Cache::put(self::key($phone), $list, now()->addHours(self::HOURS));

            return;
        }
        $list[] = ['id' => substr(sha1($question . microtime()), 0, 8), 'question' => $question, 'source' => mb_substr($source, 0, 300),
            'customer_amount' => $numbers !== [],
            'numbers' => $numbers !== [] ? $numbers : self::amounts($question), 'at' => now()->getTimestamp()];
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

    /**
     * Kayıttaki kişinin adı soruda geçiyorsa o soru çözülmüş sayılır (04.12 Ferhat: PDF'ten doğan "Abdullah Uçar'ın dökümünü nasıl
     * yazayım?" sorusunun mesajında tutar yoktu, tutar kuralı onu hiç kapatmadı → aynı soru 3 kez yeniden soruldu).
     *
     * @param  list<string>  $names
     */
    public static function resolveByNames(string $phone, array $names): void
    {
        $fold = fn (string $s) => \App\Services\Agent\Tools\FindParty::fold($s);
        $names = array_values(array_filter(array_map(fn ($n) => $fold((string) $n), $names), fn ($n) => mb_strlen($n) >= 3));
        if ($names === []) {
            return;
        }
        $keep = array_values(array_filter(self::all($phone), fn ($q) => array_filter($names, fn ($n) => str_contains($fold($q['question'] . ' ' . $q['source']), $n)) === []));
        Cache::put(self::key($phone), $keep, now()->addHours(self::HOURS));
    }

    /**
     * Müşteri yalnız seçenek numarası yazdı ("2", "*2*", "2."): en son sorulan, o numarada seçeneği olan soru cevaplandı (12.12 Ferhat
     * "hangisi bitti? → 2": iş kapandı ama kayıt onayı olmadığı için soru açık kaldı, sonraki kaydın altında yeniden soruldu).
     */
    public static function noteReply(string $phone, string $reply): void
    {
        if (! preg_match('/^\s*\*?\s*(\d{1,2})\s*[.)]?\s*\*?\s*$/u', $reply, $m) || ($open = self::open($phone)) === []) {
            return;
        }
        $last = end($open);
        if ((int) $m[1] >= 1 && preg_match_all('/^\*\d+\*/mu', $last['question']) >= (int) $m[1]) {
            self::markAnswered($phone, [$last['id']]);
        }
    }

    /**
     * Yarım kalan kaydın sorusu mu: seçenekli ("*1* … *2* …" — hangi proje, nasıl yazayım) ya da müşteri tutar vermişti ("90 bine sattım"
     * → "kime?"). "Tamam" bunları kapatmaz (21.12): kayıt sessizce kaybolurdu. Bilgi sorusu ("Ne kadar tahsil ettin?") kapanabilir.
     */
    public static function isHalfRecord(array $q): bool
    {
        return ! empty($q['customer_amount']) || preg_match('/^\*\d+\*/mu', (string) ($q['question'] ?? '')) === 1;
    }

    /** Ajan işaretledi ya da numaralı cevap geldi: soru cevaplandı, yeniden sorulmaz ve ajana bekleyen diye gösterilmez. @param list<string> $ids */
    public static function markAnswered(string $phone, array $ids): void
    {
        $ids = array_values(array_filter(array_map('strval', $ids)));
        if ($ids === []) {
            return;
        }
        $list = array_map(fn ($q) => in_array($q['id'], $ids, true) ? ['answered' => true] + $q : $q, self::all($phone));
        Cache::put(self::key($phone), $list, now()->addHours(self::HOURS));
    }

    /** Kod soruyu bir kez yeniden sordu: bir daha sorulmaz (ajan görmeye devam eder, 24 saatte düşer). */
    public static function markReasked(string $phone, string $id): void
    {
        $list = array_map(fn ($q) => $q['id'] === $id ? ['reasked' => true] + $q : $q, self::all($phone));
        Cache::put(self::key($phone), $list, now()->addHours(self::HOURS));
    }

    public static function clear(string $phone): void
    {
        Cache::forget(self::key($phone));
    }

    /** Yeniden sorulacak en eski soru — daha önce yeniden sorulmuş olan bir daha sorulmaz (en çok bir tekrar). */
    public static function oldest(string $phone): ?array
    {
        foreach (self::open($phone) as $q) {
            if (empty($q['reasked'])) {
                return $q;
            }
        }

        return null;
    }
}
