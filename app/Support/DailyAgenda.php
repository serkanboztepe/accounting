<?php

namespace App\Support;

use App\Models\HubPhone;
use App\Models\Reminder;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\Ops\AgentProposal;
use App\Tenancy\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Sabah 09:00 listesi — yapılacaklar + hatırlatma birleşik (kullanıcı kararları 03.12). Yalnız TAKİP EDİLEN (tracked) hatırlatmalar;
 * eski kayıtlar ve maaş / düzenli gider / her gün tekrar eden bugünkü gibi kendi mesajlarıyla gider.
 *  - Bugün: o gün olan işler (saatliyse saatiyle; saatliye ayrıca 1 saat önce ayrı mesaj gider — SendReminders).
 *  - Yarın: bir gün önceki hatırlatma ayrı mesaj değil, bu bölümde.
 *  - Bekleyenler: günü geçmiş, "bitti" denmemiş işler (en çok 7 gün; 7. gün bir kez "istemiyorsan sil").
 * Günü gelmemiş iş görünmez; liste boşsa mesaj yok. Kişiye günde tek sabah mesajı (SendMorningAlerts diğer sabah haberleriyle birleştirir).
 */
final class DailyAgenda
{
    /** Listenin son satırı; "tamam" cevabında listenin son giden mesaj olduğunu bununla tanırız (answerableItems). */
    public const DONE_HINT = 'Biten işi "bitti" diye yazman yeterli';

    /** @return array<string, string> numara → liste metni */
    public static function build(Carbon $today): array
    {
        $today = Carbon::parse($today->toDateString(), Reminder::TIMEZONE);
        $tomorrow = $today->copy()->addDay();
        $out = [];
        $byPhone = self::rows()->groupBy(fn (Reminder $r) => Phone::normalize($r->phone));
        $cards = self::pendingCards($today);
        foreach ($byPhone->keys()->merge($cards->keys())->unique() as $phone) {
            if (! self::phoneActive((string) $phone)) {
                continue;
            }
            $rows = $byPhone->get($phone, collect());
            $sections = [];
            $todayLines = $rows->filter(fn (Reminder $r) => self::occursOn($r, $today))->sortBy(fn ($r) => $r->event_time ?? '99')
                ->map(fn (Reminder $r) => self::line($r))->values()->all();
            $tomorrowLines = $rows->filter(fn (Reminder $r) => self::occursOn($r, $tomorrow))->sortBy(fn ($r) => $r->event_time ?? '99')
                ->map(fn (Reminder $r) => self::line($r))->values()->all();
            $pending = $rows->filter(fn (Reminder $r) => self::pendingDays($r, $today) !== null && ! self::occursOn($r, $today))
                ->sortBy(fn ($r) => $r->pending_on)->map(function (Reminder $r) use ($today) {
                    $days = self::pendingDays($r, $today);
                    $note = $days >= Reminder::PENDING_DAYS ? $days . ' gündür — gerek yoksa *sil* yaz' : ($days === 1 ? 'dün' : $days . ' gündür');

                    return '• ' . self::plain($r) . ' (' . $note . ')';
                })->values()->all();

            if ($todayLines !== []) {
                $sections[] = '📋 *Bugün* (' . $today->copy()->locale('tr')->translatedFormat('j F l') . ")\n" . implode("\n", $todayLines);
            }
            if ($tomorrowLines !== []) {
                $sections[] = ($todayLines === [] ? '📋 ' : '') . '*Yarın* (' . $tomorrow->copy()->locale('tr')->translatedFormat('j F l') . ")\n" . implode("\n", $tomorrowLines);
            }
            if ($pending !== []) {
                $sections[] = ($sections === [] ? '📋 ' : '') . "*Bekleyenler*\n" . implode("\n", $pending);
            }
            if ($todayLines !== [] || $pending !== []) {
                $sections[] = self::DONE_HINT . ' (ör. *' . mb_strimwidth(self::plain($rows->first(fn ($r) => self::occursOn($r, $today) || self::pendingDays($r, $today) !== null)), 0, 30, '…') . ' bitti*).';
            }
            if ($card = $cards->get($phone)) {
                $sections[] = self::cardSection($card);
            }
            if ($sections === []) {
                continue;
            }
            $out[(string) $phone] = implode("\n\n", $sections);
        }

        return $out;
    }

    /**
     * Onay bekleyen kart (03.12, Tok: unutulan kart 4 gün yazılmadan kaldı): numara başına sıranın başındaki kart — ajanın gösterdiği
     * açık kart ya da eski yolun onay bekleyen taslağı — en çok 7 gün. Sıradakiler yalnız sayılır.
     *
     * @return Collection<string, array{row: WhatsappPendingExpense, days: int, queued: int}>
     */
    private static function pendingCards(Carbon $today): Collection
    {
        $since = $today->copy()->subDays(AgentProposal::PENDING_DAYS)->startOfDay()->setTimezone(config('app.timezone'));
        $rows = WhatsappPendingExpense::where('created_at', '>=', $since)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('status', WhatsappPendingExpense::AGENT_OPEN)
                    ->where(fn ($v) => $v->where('extracted', 'like', '%"card_sent":true%')->orWhere('extracted', 'like', '%"list_pending":true%')))
                ->orWhere('status', 'awaiting_confirmation'))
            ->where('summary', '!=', '')
            // DraftFollowUp ile aynı: cari kartı sorusu ve maaş takibi yarım kayıt değil (kendi akışları var).
            ->where('extracted', 'not like', '%"kind":"' . \App\Services\Whatsapp\PartyInfoDraft::KIND . '"%')
            ->where('extracted', 'not like', '%"kind":"' . \App\Support\SalaryFollowUp::KIND . '"%')
            ->orderByDesc('id')->get();
        $queued = WhatsappPendingExpense::where('status', WhatsappPendingExpense::AGENT_QUEUED)->where('created_at', '>=', now()->subDays(AgentProposal::QUEUE_DAYS))->get()
            ->countBy(fn ($q) => Phone::normalize($q->phone));

        return $rows->groupBy(fn ($p) => Phone::normalize($p->phone))->map(fn ($list, $phone) => [
            'row' => $list->first(),
            'days' => (int) Carbon::parse($list->first()->created_at)->timezone(Reminder::TIMEZONE)->startOfDay()->diffInDays($today),
            'queued' => (int) ($queued[$phone] ?? 0),
        ]);
    }

    /** "⏳ Onay bekleyen kayıt (28.11'den beri)" + kartın satırları (onay sorusu hariç) + evet/iptal + sıradaki sayısı. */
    private static function cardSection(array $card): string
    {
        $row = $card['row'];
        $lines = array_filter(array_map('trim', explode("\n", (string) $row->summary)),
            fn ($l) => $l !== '' && ! preg_match('/^(Kaydedeyim mi|Tutarı belgeden okudum|✅ Onaylamak için)/u', $l));
        $since = Carbon::parse($row->created_at)->timezone(Reminder::TIMEZONE)->locale('tr')->translatedFormat('j F');
        $head = '⏳ *Onay bekleyen kayıt* (' . ($card['days'] >= AgentProposal::PENDING_DAYS ? $card['days'] . ' gündür' : $since . '\'den beri') . ')';
        $ask = $card['days'] >= AgentProposal::PENDING_DAYS
            ? 'Son kez soruyorum: kaydetmem için *evet*, gerek yoksa *iptal* yaz.'
            : 'Kaydetmem için *evet*, gerek yoksa *iptal* yaz.';

        return $head . "\n" . implode("\n", $lines) . "\n" . $ask . ($card['queued'] > 0 ? "\nSırada {$card['queued']} kayıt daha var." : '');
    }

    /**
     * Liste gönderildikten sonra (gönderilemese de — aynı gün ikinci kez denenmez): bugünün işleri "bekliyor" olur, listenin taşıdığı
     * hatırlatma anları (bir gün önce / o gün 09:00) tüketilir. Sistem defteri: işlem geçmişine satır yazmaz (saveQuietly).
     * Onay bekleyen kart: gösterildi say ve yeniden etkinleştir (sonraki "evet" ona bağlanır); 7 günü geçen kart düşer, sıradaki öne geçer.
     */
    public static function consume(Carbon $today): void
    {
        $today = Carbon::parse($today->toDateString(), Reminder::TIMEZONE);
        foreach (self::pendingCards($today) as $phone => $card) {
            if (! self::phoneActive((string) $phone)) {
                continue;
            }
            $row = $card['row'];
            $row->timestamps = false;
            $row->forceFill(['updated_at' => now()] + ($row->status === WhatsappPendingExpense::AGENT_OPEN
                ? ['extracted' => ['card_sent' => true] + (array) $row->extracted] : []))->saveQuietly();
        }
        $expired = WhatsappPendingExpense::where('status', WhatsappPendingExpense::AGENT_OPEN)
            ->where('created_at', '<', $today->copy()->subDays(AgentProposal::PENDING_DAYS)->startOfDay()->setTimezone(config('app.timezone')))
            ->where('extracted', 'like', '%"card_sent":true%')->get();
        foreach ($expired as $old) {
            $old->update(['status' => WhatsappPendingExpense::AGENT_SUPERSEDED]);
            // Sıradaki kayıt güncel veriyle yeni kart olur; müşteriye ertesi sabahki listede gösterilir (o zaman "gösterildi" sayılır).
            $next = AgentProposal::promote($old->phone);
            if (isset($next['proposal_id']) && ($p = WhatsappPendingExpense::find($next['proposal_id']))) {
                $p->update(['extracted' => ['list_pending' => true] + (array) $p->extracted]);
            }
        }
        $until = $today->copy()->setTime(23, 59, 59);
        foreach (self::rows() as $r) {
            $dirty = false;
            if (self::occursOn($r, $today) && $r->pending_on?->toDateString() !== $today->toDateString()) {
                $r->pending_on = $today->toDateString();
                $dirty = true;
            }
            if ($r->morningHandled() && in_array($r->status, ['active', 'sending'], true) && $r->next_fire_at
                && $r->next_fire_at->copy()->timezone(Reminder::TIMEZONE)->lte($until)) {
                $r->status = 'active';
                $r->last_sent_at = now();
                $r->scheduleNext($until->copy()->setTimezone(config('app.timezone')));
                $dirty = true;
            }
            if ($dirty) {
                $r->saveQuietly();
            }
        }
    }

    /**
     * Sabah listesine "tamam" (22.12 Ferhat: tek işli listeye "Tamam" → yalnız 👍, iş ertesi gün yine "Bekleyenler"deydi): son giden
     * mesaj bugünün listesiyse (cevap penceresinde) listedeki bitirilebilir işler — Bugün + Bekleyenler ("Yarın" değil). Liste son
     * giden mesaj değilse null (o zaman "tamam" başka bir şeye cevaptır).
     *
     * @return Collection<int, Reminder>|null
     */
    public static function answerableItems(string $phone): ?Collection
    {
        $phone = Phone::normalize($phone);
        $last = \App\Models\WhatsappMessage::where('phone', $phone)->where('direction', 'out')->latest('id')->first();
        if (! $last || $last->kind !== 'reminder' || ! str_contains((string) $last->body, self::DONE_HINT)
            || $last->created_at->lt(now()->subHours(Reminder::REPLY_WINDOW_HOURS))) {
            return null;
        }
        $today = Carbon::now(Reminder::TIMEZONE)->startOfDay();

        return self::rows()->filter(function (Reminder $r) use ($phone, $today) {
            if (Phone::normalize($r->phone) !== $phone || ! $r->pending_on) {
                return false;
            }
            $days = (int) Carbon::parse($r->pending_on->toDateString(), Reminder::TIMEZONE)->diffInDays($today, false);

            return $days >= 0 && $days <= Reminder::PENDING_DAYS;
        })->sortBy('pending_on')->values();
    }

    /**
     * Ajanın her turda gördüğü liste (AgentContext::state): bu numaranın açık hatırlatmaları ve bekleyen işleri, id'leriyle.
     *
     * @return list<string>
     */
    public static function contextLines(string $phone, int $limit = 15): array
    {
        $today = Carbon::now(Reminder::TIMEZONE)->startOfDay();
        $rows = Reminder::where('phone', Phone::normalize($phone))
            ->where(fn ($q) => $q->whereIn('status', ['active', 'sending'])
                ->orWhere(fn ($w) => $w->where('tracked', true)->whereNotNull('pending_on')->where('status', '!=', 'cancelled')))
            ->orderByRaw('pending_on IS NULL')->orderBy('pending_on')->orderBy('next_fire_at')->limit($limit)->get();

        return $rows->map(function (Reminder $r) use ($today) {
            $when = Reminders::when($r->eventAt(), (bool) ($r->event_time || $r->is_alarm));
            $parts = ['#' . $r->id . ': ' . $r->text . ' — ' . $when];
            if ($r->repeat) {
                $parts[] = $r->scheduleText();
            }
            if ($r->tracked && $r->pending_on) {
                $parts[] = 'BEKLİYOR (' . $r->pending_on->locale('tr')->translatedFormat('j F') . '\'den beri, bitti denmedi)';
            } elseif ($r->tracked) {
                $parts[] = 'bitti denene kadar takip';
            }

            return '  ' . implode(' · ', array_filter($parts));
        })->values()->all();
    }

    /** Takip edilen, iptal edilmemiş, "bitti" denmemiş (tek seferlikte) kayıtlar. @return Collection<int, Reminder> */
    private static function rows(): Collection
    {
        return Reminder::with('party')->where('tracked', true)->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->whereIn('status', ['active', 'sending'])->orWhereNotNull('pending_on')
                ->orWhere(fn ($w) => $w->where('status', 'done')->whereNull('done_at')->whereNull('repeat')
                    ->where('event_date', '>=', now(Reminder::TIMEZONE)->subDays(Reminder::PENDING_DAYS + 2)->toDateString())))
            ->orderBy('id')->get();
    }

    /** O gün bu işin günü mü (tek seferlik: olay günü; tekrarlı: tekrar günlerinden biri). "Bitti" denmiş tek seferlik görünmez. */
    private static function occursOn(Reminder $r, Carbon $day): bool
    {
        if (! $r->event_date || (! $r->repeat && $r->done_at)) {
            return false;
        }

        return $r->occurrencesBetween($day, $day) !== [];
    }

    /** Bekleyen işin kaç gündür beklediği (1..7); bekleyen yoksa ya da süresi geçtiyse null. */
    private static function pendingDays(Reminder $r, Carbon $today): ?int
    {
        if (! $r->pending_on) {
            return null;
        }
        $days = (int) Carbon::parse($r->pending_on->toDateString(), Reminder::TIMEZONE)->diffInDays($today, false);

        return $days >= 1 && $days <= Reminder::PENDING_DAYS ? $days : null;
    }

    private static function line(Reminder $r): string
    {
        $time = $r->event_time ? substr((string) $r->event_time, 0, 5) . ' ' : '';

        return '• ' . $time . self::plain($r) . ($r->party ? ' — ' . Reminders::balanceNote($r->party) : '');
    }

    private static function plain(?Reminder $r): string
    {
        return $r ? trim(preg_replace('/\s+/u', ' ', (string) $r->text) ?? (string) $r->text) : '';
    }

    /** Tek panel: numara hâlâ bu firmada ve açık mı (SendReminders ile aynı kural). */
    private static function phoneActive(string $phone): bool
    {
        if (! Tenancy::enabled() || ! Tenancy::current()) {
            return true;
        }

        return HubPhone::where('phone', $phone)->where('hub_firm_id', Tenancy::current()->id)->where('is_active', true)->exists();
    }
}
