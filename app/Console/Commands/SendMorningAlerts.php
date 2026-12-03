<?php

namespace App\Console\Commands;

use App\Models\HubMessageLog;
use App\Models\Reminder;
use App\Models\WhatsappMessage;
use App\Services\Whatsapp\WhatsappSender;
use App\Support\DailyAgenda;
use App\Support\DailyNudge;
use App\Support\MorningAlerts;
use App\Support\TemplateApproval;
use App\Tenancy\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Sabah 09:00 mesajı (firma firma — tenants:run): yapılacaklar listesi (DailyAgenda, her firmada — 03.12) + Faz 4 (B) kendiliğinden
 * haber (yalnız `proactive_alerts` açık firmada). Kişi başına günde tek mesaj; son 24 saatte yazana metin, yazmayana onaylı hatırlatma şablonu.
 *
 *   php artisan alerts:morning              gönder
 *   php artisan alerts:morning --dry-run    yalnız göster
 */
class SendMorningAlerts extends Command
{
    protected $signature = 'alerts:morning {--dry-run : Göndermeden göster} {--date= : Gün (Y-m-d), varsayılan bugün}';

    protected $description = 'Girilmeyen kasa + Pazartesi haftalık özet (kendiliğinden haber)';

    public function handle(WhatsappSender $sender): int
    {
        $today = $this->option('date') ? Carbon::parse($this->option('date'), Reminder::TIMEZONE) : Carbon::now(Reminder::TIMEZONE);
        $dry = (bool) $this->option('dry-run');
        $contentSid = (string) config('services.whatsapp.reminder_content_sid');

        // Yapılacaklar listesi (03.12) her firmada; kendiliğinden haber yalnız modülü açık firmada. Kişiye tek mesaj: önce liste.
        $agenda = DailyAgenda::build($today->copy()->startOfDay());
        $alerts = \App\Support\Features::proactiveAlerts() ? MorningAlerts::build($today->copy()->startOfDay()) : [];
        $messages = [];
        foreach (array_unique([...array_keys($agenda), ...array_keys($alerts)]) as $phone) {
            $messages[$phone] = array_values(array_filter([$agenda[$phone] ?? null, ...($alerts[$phone] ?? [])]));
        }

        foreach ($messages as $phone => $lines) {
            $text = implode("\n\n", $lines);
            $this->line("→ {$phone}:\n{$text}\n");
            if ($dry || ! Cache::add(Tenancy::key('morning-alert:' . $today->toDateString() . ':' . $phone), true, now()->addDays(2))) {
                continue;
            }
            $ok = DailyNudge::inWindow(DailyNudge::lastInbound($phone), now())
                ? $sender->sendText($phone, $text)
                : (TemplateApproval::approved($contentSid)
                    && $sender->sendTemplate($phone, $contentSid, ['1' => mb_substr(preg_replace('/\s*\n+\s*/u', ' · ', str_replace('*', '', $text)), 0, 900)], 'hatirlatma'));
            if ($ok) {
                WhatsappMessage::create(['phone' => $phone, 'direction' => 'out', 'body' => $text, 'kind' => 'reminder']);
                if ($firm = Tenancy::current()) {
                    HubMessageLog::create(['hub_firm_id' => $firm->id, 'phone' => $phone, 'direction' => 'out']);
                }
            }
            $this->line($ok ? '  ✓ gönderildi' : '  ✗ gönderilemedi (pencere dışı ve şablon yok ya da hata)');
        }
        if (! $dry) {
            DailyAgenda::consume($today->copy()->startOfDay()); // bugünün işleri "bekliyor", listenin taşıdığı hatırlatma anları tüketildi
        }

        return self::SUCCESS;
    }
}
