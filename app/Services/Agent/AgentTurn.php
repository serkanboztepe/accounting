<?php

namespace App\Services\Agent;

use App\Services\Agent\Ops\AgentProposal;
use App\Services\Agent\Ops\Numbers;
use App\Tenancy\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ajan turu (plan v5 §1): "ajan canlı" firmada gelen mesaj buraya gelir.
 *
 * prepare() turu alıp almayacağına hemen karar verir (anahtar var mı, günlük sınır, devre kesici): almazsa null döner ve mesajı
 * ESKİ YOL aynen işler. Alırsa bir iş döner; kontrolcü onu Twilio'ya cevap verdikten sonra çalıştırır (ajan düşünürken Twilio'nun
 * 15 sn sınırı dolmasın), cevapları WhatsApp API ile gönderir. Müşteri hiçbir durumda cevapsız kalmaz.
 */
class AgentTurn
{
    public const SORRY = 'Şu an toparlayamadım, birazdan tekrar yazar mısın? 🙏';

    public const NOT_SAVED = 'Bunu henüz kaydetmedim. Yazmamı istiyorsan bir kez daha söyler misin?';

    /**
     * @param  callable(): ?array{media_type:string,data:string}  $media  ek (fotoğraf/PDF) — yalnız tur alınırsa indirilir
     * @return (callable(): array{replies: list<string>, handover: ?string})|null
     */
    public function prepare(string $phone, string $body, int $numMedia, callable $media, ?int $messageId = null): ?callable
    {
        if ((string) config('services.anthropic.api_key') === '' || self::overDailyLimit() || self::breakerOpen($phone)) {
            return null;
        }
        // Eski asistanın açık kartı / sorusu varken (ajanın devrettiği maaş, hatırlatma, stok… işi sürüyor) cevap ona aittir:
        // tur eski yolda biter. Süre eski yolun "açık taslak" penceresiyle aynı.
        if (self::legacyDraftOpen($phone, $body)) {
            return null;
        }

        return fn (): array => $this->run($phone, $body, $numMedia > 0 ? $media() : null, $messageId);
    }

    public static function legacyDraftOpen(string $phone, string $body = ''): bool
    {
        $drafts = \App\Models\WhatsappPendingExpense::legacyOpen($phone)
            ->where(fn ($q) => $q->where('updated_at', '>=', now()->subMinutes(30))->orWhere('followed_up_at', '>=', now()->subHours(24)))
            ->get(['extracted']);

        // Maaş sorusu 24 saat açık durur ama günü eski asistana bağlamasın: yalnız soruya verilen rakam cevabı (son giden mesaj o soruysa) eski yolda.
        return $drafts->contains(fn ($d) => ($d->extracted['kind'] ?? null) !== \App\Support\SalaryFollowUp::KIND || (ctype_digit(trim($body))
            && \App\Models\WhatsappMessage::where('phone', \App\Support\Phone::normalize($phone))->where('direction', 'out')->latest('id')->value('kind') === \App\Support\SalaryFollowUp::KIND));
    }

    public static function mediaKey(string $phone): string
    {
        return Tenancy::key('agent-media:' . sha1($phone));
    }

    /** @return array{replies: list<string>, handover: ?string} müşteriye gidecek mesaj(lar) ya da eski asistana devir */
    public function run(string $phone, string $body, ?array $media, ?int $messageId = null): array
    {
        $toolbox = new AgentToolbox($phone, $body);
        // Son gönderilen belge 30 dk akılda: sonraki turda ("Yusuf'a verdim") ajan görseli yeniden görür.
        $mediaKey = self::mediaKey($phone);
        $earlier = (array) Cache::get($mediaKey, []);
        if ($media !== null) {
            $now = isset($media['data']) ? [$media] : array_values($media);
            Cache::put($mediaKey, array_slice([...$earlier, ...$now], -5), now()->addMinutes(30));
        }
        $log = ['mode' => AgentGate::LIVE, 'phone' => $phone, 'message' => $body, 'has_media' => $media !== null];
        try {
            $result = app(AgentRunner::class)->run(
                AgentContext::system($phone),
                AgentContext::messages($phone, $body, $media, $messageId, $earlier !== [] ? $earlier : null),
                $toolbox,
                AgentContext::state($phone),
                self::effort($phone, $body, $media !== null),
            );
            self::addCost($result['cost']);
            $handover = $toolbox->outcome['handover'];
            if (($toolbox->outcome['confirmed'] ?? $toolbox->outcome['question'] ?? $toolbox->outcome['card'] ?? null) === null) {
                $toolbox->outcome['recent_saved'] = self::recentSaved($phone);
            }
            $replies = $handover !== null ? [] : self::replies($result['text'], $toolbox->outcome);
            if ($toolbox->outcome['card'] !== null && $toolbox->outcome['proposal_id'] !== null
                && $toolbox->outcome['question'] === null && $toolbox->outcome['confirmed'] === null) {
                AgentProposal::markSent((int) $toolbox->outcome['proposal_id']); // kart bu cevapla gidiyor
            }
            if (! empty($toolbox->outcome['next_proposal_id']) && $handover === null) {
                AgentProposal::markSent((int) $toolbox->outcome['next_proposal_id']); // onay metninin altında sıradaki kart gidiyor
            }
            Cache::forget(self::breakerKey($phone));
            if ($toolbox->outcome['confirmed'] !== null) {
                Cache::forget($mediaKey); // belgenin işi bitti
            }
            AgentLog::write($log + ['model' => $result['model'], 'steps' => $result['steps'], 'stop' => $result['stop'], 'replies' => $replies,
                'outcome' => $toolbox->outcome, 'usage' => $result['usage'], 'cost_usd' => $result['cost'], 'seconds' => $result['seconds']]);

            return ['replies' => $replies, 'handover' => $handover];
        } catch (Throwable $e) {
            report($e);
            Log::error('Ajan turu hatası', ['msg' => $e->getMessage()]);
            Cache::put(self::breakerKey($phone), (int) Cache::get(self::breakerKey($phone), 0) + 1, now()->addHour());
            AgentLog::write($log + ['error' => mb_substr($e->getMessage(), 0, 500), 'outcome' => $toolbox->outcome]);

            // Bu turda bir şey kaydedildiyse (onay geçti, sonra hata oldu) müşteri bunu bilmeli.
            return ['replies' => [$toolbox->outcome['confirmed'] ?? self::SORRY], 'handover' => null];
        }
    }

    /**
     * Müşteriye giden mesaj: rakamlı her şeyi KOD yazar (kart, onay metni, soru). Ajanın kendi cümlesi yalnız rakam taşımıyorsa
     * ve kısaysa yanına eklenir — kartla çelişen ikinci bir rakam müşteriye gitmesin.
     *
     * @return list<string|array{0:string,1:string}>
     */
    public static function replies(string $agentText, array $outcome): array
    {
        if (! empty($outcome['media'])) {
            return [$outcome['media']]; // [metin, PDF bağlantısı] — kontrolcü ek olarak gönderir
        }
        if (! empty($outcome['closed'])) {
            return [$outcome['closed']]; // "tamam" → kısa doğal cevap (close_topic); ajanın başka cümlesi eklenmez
        }
        $agentText = trim($agentText);
        $fixed = $outcome['confirmed'] ?? $outcome['question'] ?? $outcome['card'] ?? null;
        if ($fixed !== null && ! empty($outcome['silent'])) {
            return [$fixed]; // kodun metni yeterli (ör. kart sıraya alındı) — ajanın cümlesi aynı şeyi tekrarlamasın
        }
        if ($fixed === null) {
            // Bu turda kayıt olmadı: "kaydettim" denemez (kod kilidi; talimata bırakılmaz). "Zaten kaydedildi" gibi geçmişi anlatan cümle serbest.
            if (empty($outcome['remembered']) && preg_match('/(?<!\p{L})(kaydettim|kaydedildi|yazdım|sildim|düzelttim|işledim|ekledim)(?!\p{L})|✅/ui', $agentText)
                && ! preg_match('/zaten|daha önce|dün|geçen/ui', $agentText)) {
                // Az önce kayıt onaylandıysa fazladan "evet" — "henüz kaydetmedim" müşteriyi şaşırtır (Ferhat 04.12, 15.12: bir "evet" daha yazdı).
                return [($outcome['recent_saved'] ?? null) !== null
                    ? trim('Bekleyen kayıt yok; son kaydın kaydedildi ✅ ' . $outcome['recent_saved'])
                    : self::NOT_SAVED];
            }

            return [$agentText !== '' ? $agentText : self::SORRY];
        }
        $safe = $agentText !== '' && mb_strlen($agentText) <= 200
            && array_filter(Numbers::in($agentText), fn ($n) => $n >= 100) === []
            // "kaydettim / yaptım" yalnız kodun sözüdür: kart onay bekliyorken iş bitmiş gibi konuşulmaz.
            && ! preg_match('/kayded|kaydett|yazdım|sildim|yaptım|kurdum|ayarladım|değiştirdim|güncelledim|düzelttim|ekledim|işledim|✅/ui', $agentText);

        $parts = array_values(array_filter([$safe ? $agentText : null, $fixed]));

        return [implode("\n\n", $parts)];
    }

    /** Açık kart yokken son 10 dakikada onaylanan kaydın kısa adı ("Ödeme — FARUK TURAN *20.000,00 ₺*"); yoksa null. */
    public static function recentSaved(string $phone): ?string
    {
        if (AgentProposal::open($phone) !== null) {
            return null;
        }
        $last = \App\Models\WhatsappPendingExpense::where('phone', $phone)
            ->whereIn('status', [\App\Models\WhatsappPendingExpense::AGENT_CONFIRMED, 'confirmed'])
            ->where('updated_at', '>=', now()->subMinutes(10))->latest('updated_at')->first();
        if (! $last) {
            return null;
        }
        $line = trim((string) strtok(preg_replace('/^[\s📝🧾👷🤝⏰🔁•]+/u', '', (string) $last->summary) ?? '', "\n"));
        $line = trim(explode(' · ', $line)[0]);

        return $line !== '' ? '(' . mb_substr($line, 0, 90) . ')' : '';
    }

    /**
     * Rutin tur medium; açık kart varken itiraz/düzeltme ya da uzun mesaj high. "evet" gibi kısa onay low.
     * Ekli mesaj (fiş/dekont) 21.12'den beri agent.effort_media (varsayılan medium; eskiden high) — Yıldız "fiş okumada gecikme".
     * GERÇEK AI İLE DENENMEDİ (kullanıcı: şimdilik ücretli test yok); okuma bozulursa AGENT_EFFORT_MEDIA=high.
     */
    public static function effort(string $phone, string $body, bool $hasMedia): string
    {
        $open = AgentProposal::open($phone) !== null;
        $short = mb_strlen(trim($body)) <= 12;
        if ($open && $short && \App\Services\Whatsapp\ChatAssistant::hasAssent($body)) {
            return 'low';
        }
        if (($open && ! $short) || mb_strlen($body) > 160) {
            return (string) config('agent.effort_hard');
        }
        if ($hasMedia) {
            return (string) config('agent.effort_media', config('agent.effort'));
        }

        return (string) config('agent.effort');
    }

    // ── Sınırlar ─────────────────────────────────────────────────────

    private static function costKey(): string
    {
        return Tenancy::key('agent-cost:' . now('Europe/Istanbul')->toDateString());
    }

    public static function costToday(): float
    {
        return (float) Cache::get(self::costKey(), 0.0);
    }

    public static function addCost(float $usd): void
    {
        Cache::put(self::costKey(), round(self::costToday() + $usd, 6), now()->addDays(2));
    }

    public static function overDailyLimit(): bool
    {
        return self::costToday() >= (float) config('agent.daily_cost_usd');
    }

    private static function breakerKey(string $phone): string
    {
        return Tenancy::key('agent-errors:' . sha1($phone));
    }

    public static function breakerOpen(string $phone): bool
    {
        return (int) Cache::get(self::breakerKey($phone), 0) >= (int) config('agent.breaker_errors');
    }
}
