<?php

namespace App\Support;

use App\Models\HubFirm;
use App\Models\HubPhone;
use App\Models\WhatsappMessage;
use App\Services\Whatsapp\WhatsappSender;
use App\Tenancy\Tenancy;
use Illuminate\Support\Carbon;

/**
 * Abonelik ödeme hatırlatması (02.01.2027, kullanıcı: "kendi hesabımdan yazmayayım, sistemden gitsin").
 * Hub'da firmada "Ödeme hatırlatması" açıksa, ödenmemiş dönemin ödeme gününde yönetici numarasına hatırlatma; 3 gün sonra bir
 * kez daha; 7 gün sonra YALNIZ yöneticiye (Serkan) "ödenmedi, durdurmak ister misin?". Kendiliğinden durdurma yok (PlanActions).
 * "Ödedi" girilince o dönem için biter (nextUnpaid ilerler). Gönderilenler settings.payment_reminders[dönem başı] içinde.
 *
 * Kanal: onaylı "odeme_hatirlatma" şablonu (24 saat dışına da gider); onaylı değilse müşteri son 24 saatte yazdıysa düz metin,
 * yazmadıysa gönderilmez (yöneticiye bildirilir). Genel "hatirlatma" şablonu KULLANILMAZ — sabit "ödediysen yaz" cümlesi müşterinin
 * kendi asistanına "ödedim" yazdırıp defterine kayıt açtırabilir.
 */
final class PaymentReminder
{
    public const FIRST = 'first';

    public const SECOND = 'second';

    public const OWNER = 'owner';

    public const MANUAL = 'manual';

    /** Gecikme günü eşikleri: ikinci hatırlatma / yöneticiye haber. */
    public const SECOND_AFTER_DAYS = 3;

    public const OWNER_AFTER_DAYS = 7;

    /** Bundan eski gecikmede kendiliğinden gönderme (unutulmuş eski dönemlere yığın mesaj gitmesin). */
    public const MAX_LATE_DAYS = 40;

    public static function enabled(HubFirm $firm): bool
    {
        return (bool) (((array) $firm->settings)['payment_reminder'] ?? false);
    }

    /** Sıradaki ödenmemiş dönem, ödeme günü bugün ya da geçmişse: [dönem, gecikme günü]; yoksa null. */
    public static function due(HubFirm $firm, ?Carbon $today = null): ?array
    {
        if (! FirmPlan::isPaidPlan($firm)) {
            return null;
        }
        $today = Carbon::parse(($today ?? now('Europe/Istanbul'))->toDateString());
        $p = FirmPlan::nextUnpaid($firm);
        if (! $p || $p[2]->gt($today)) {
            return null;
        }

        return [$p, (int) $p[2]->diffInDays($today)];
    }

    /** Bugün kendiliğinden gönderilecek aşama (yoksa null). */
    public static function stageFor(HubFirm $firm, ?Carbon $today = null): ?array
    {
        if (! self::enabled($firm) || ! $firm->is_active || $firm->suspended_at || ! ($due = self::due($firm, $today))) {
            return null;
        }
        [$p, $late] = $due;
        if ($late > self::MAX_LATE_DAYS) {
            return null;
        }
        $sent = self::sent($firm, $p);
        $today = Carbon::parse(($today ?? now('Europe/Istanbul'))->toDateString());
        $first = $sent[self::FIRST] ?? $sent[self::MANUAL] ?? null;

        $stage = match (true) {
            $first === null => self::FIRST,
            ! isset($sent[self::SECOND]) && $late >= self::SECOND_AFTER_DAYS
                && Carbon::parse($first)->diffInDays($today) >= self::SECOND_AFTER_DAYS => self::SECOND,
            ! isset($sent[self::OWNER]) && $late >= self::OWNER_AFTER_DAYS => self::OWNER,
            default => null,
        };

        return $stage ? [$stage, $p, $late] : null;
    }

    /** Müşteriye giden metin (düz metin yolu; şablonda {{1}} = periodWords, {{2}} = tutar). */
    public static function text(HubFirm $firm, array $p): string
    {
        return '⏰ Hatırlatma: *Hesap Asistanım* ' . self::periodWords($firm, $p) . ' ücretiniz *' . Money::format((float) $firm->plan_amount) . " ₺*.\n"
            . 'Ödeme için IBAN: ' . config('services.billing.iban') . ' (Alıcı: ' . config('services.billing.holder') . ")\n"
            . 'Ödediyseniz bu mesajı dikkate almayın 🙏 Sorularınız için: wa.me/905453606783';
    }

    /** "Ocak 2027 aylık" / "01.12.2026 – 30.11.2027 yıllık" — şablonda {{1}}. */
    public static function periodWords(HubFirm $firm, array $p): string
    {
        return FirmPlan::periodLabel($firm, $p) . ' ' . ($firm->plan === 'yearly' ? 'yıllık' : 'aylık');
    }

    /** @return list<string> firmanın etkin yönetici numaraları */
    public static function recipients(HubFirm $firm): array
    {
        return HubPhone::where('hub_firm_id', $firm->id)->where('is_active', true)->where('is_manager', true)->pluck('phone')->all();
    }

    /**
     * Müşteriye gönder (FIRST / SECOND / MANUAL). Dönen: ['sent' => [numara…], 'skipped' => [numara => sebep]].
     */
    public static function sendToCustomer(HubFirm $firm, array $p, string $stage, ?WhatsappSender $sender = null): array
    {
        $sender ??= app(WhatsappSender::class);
        $text = self::text($firm, $p);
        $sid = (string) config('services.whatsapp.payment_reminder_content_sid');
        $template = $sid !== '' && TemplateApproval::approved($sid);
        $result = ['sent' => [], 'skipped' => []];

        $work = function () use ($firm, $p, $sender, $text, $sid, $template, &$result) {
            foreach (self::recipients($firm) as $phone) {
                if (! $template && ! self::wroteWithin24h($phone)) {
                    $result['skipped'][$phone] = '24 saattir yazmadı, şablon onaylı değil';

                    continue;
                }
                $ok = $template
                    ? $sender->sendTemplate($phone, $sid, ['1' => self::periodWords($firm, $p), '2' => Money::format((float) $firm->plan_amount)], 'odeme_hatirlatma')
                    : $sender->sendText($phone, $text);
                if ($ok) {
                    // Müşterinin asistanı konuşmada görsün: "ödedim" cevabı defterine kayıt sanılmasın (ajan geçmişi okur).
                    WhatsappMessage::create(['phone' => $phone, 'direction' => 'out', 'body' => $text, 'has_media' => false, 'kind' => 'payment_reminder']);
                    $result['sent'][] = $phone;
                } else {
                    $result['skipped'][$phone] = 'gönderilemedi (log)';
                }
            }
        };
        // Tek panel: müşterinin veritabanında (konuşma kaydı + şablon ücreti firmaya). Firma sistemi kapalıysa (yerel / deneme) olduğu yerde.
        Tenancy::enabled() && $firm->database ? Tenancy::run($firm, $work) : $work();

        if ($result['sent'] !== []) {
            self::markSent($firm, $p, $stage);
        }

        return $result;
    }

    /** 7 gün: yalnız yöneticiye (admin_phones) — müşteriye gitmez. */
    public static function notifyOwner(HubFirm $firm, array $p, int $late, ?WhatsappSender $sender = null): bool
    {
        $sender ??= app(WhatsappSender::class);
        $text = '💳 ' . $firm->name . ': ' . FirmPlan::periodLabel($firm, $p) . ' ücreti (' . Money::format((float) $firm->plan_amount) . ' ₺) '
            . $late . " gündür ödenmedi.\nÖdediyse hub'da *Ödedi*, ödemeyecekse *Ödeme yok — durdur*.";
        $sid = (string) config('services.whatsapp.reminder_content_sid');
        $ok = false;
        foreach ((array) config('services.whatsapp.admin_phones', []) as $phone) {
            $ok = ($sid !== '' && TemplateApproval::approved($sid)
                ? $sender->sendTemplate($phone, $sid, ['1' => $text], 'hatirlatma')
                : $sender->sendText($phone, $text)) || $ok;
        }
        if ($ok) {
            self::markSent($firm, $p, self::OWNER);
        }

        return $ok;
    }

    public static function sent(HubFirm $firm, array $p): array
    {
        return (array) ((((array) $firm->settings)['payment_reminders'] ?? [])[$p[0]->toDateString()] ?? []);
    }

    private static function markSent(HubFirm $firm, array $p, string $stage): void
    {
        $s = (array) $firm->settings;
        $key = $p[0]->toDateString();
        $all = (array) ($s['payment_reminders'] ?? []);
        $all[$key] = array_merge((array) ($all[$key] ?? []), [$stage => now('Europe/Istanbul')->toDateString()]);
        // Yalnız son 6 dönemin kaydı kalsın.
        krsort($all);
        $s['payment_reminders'] = array_slice($all, 0, 6, true);
        $firm->settings = $s;
        $firm->save();
    }

    private static function wroteWithin24h(string $phone): bool
    {
        return WhatsappMessage::where('phone', Phone::normalize($phone))->where('direction', 'in')
            ->where('created_at', '>=', now()->subDay())->exists();
    }
}
