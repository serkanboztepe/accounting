<?php

namespace Tests\Feature;

use App\Models\Party;
use App\Models\Reminder;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\AgentContext;
use App\Services\Agent\AgentToolbox;
use App\Support\DailyAgenda;
use App\Support\ModuleProfiles;
use App\Support\Phone;
use App\Support\Reminders;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Yapılacaklar + hatırlatma birleşik (kullanıcı kararları 03.12): yeni hatırlatma sorusuz kurulur, "bitti" denene kadar takip edilir,
 * sabah 09:00 tek listede Bugün / Yarın / Bekleyenler (7 gün). Eski hatırlatmalar, maaş, her gün tekrar eden ve düzenli gider değişmez.
 */
class DailyAgendaTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880077';

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('trade', ['smart_assistant' => true]), 'app.profile' => 'trade']);
        $this->at('2026-11-10 12:00'); // Salı
        WhatsappPendingExpense::where('phone', Phone::normalize(self::PHONE))->update(['status' => 'superseded']);
        Reminder::where('tracked', true)->update(['status' => 'cancelled']); // yerelde kalmış takipli kayıtlar listeye karışmasın (geri alınır)
    }

    private function at(string $istanbul): void
    {
        $this->travelTo(Carbon::parse($istanbul, 'Europe/Istanbul')->setTimezone(config('app.timezone')));
    }

    private function propose(string $raw, array $entry): array
    {
        $tb = new AgentToolbox(self::PHONE, $raw);
        $res = $tb->run('propose', ['ops' => [['type' => 'record', 'entry' => $entry]]]);

        return [$res, $tb->outcome];
    }

    private function tracked(array $d): Reminder
    {
        $r = Reminders::fromDraft($d + ['tracked' => true], self::PHONE);
        $r->status ??= 'active';
        $r->save();

        return $r->fresh();
    }

    private function agenda(string $day): ?string
    {
        return DailyAgenda::build(Carbon::parse($day, 'Europe/Istanbul'))[Phone::normalize(self::PHONE)] ?? null;
    }

    public function test_new_reminder_is_saved_without_a_card_and_tracked_until_done(): void
    {
        [$res, $out] = $this->propose('Yarın Fuat Alkan a taslak yapılacak', ['kind' => 'reminder', 'description' => "Fuat Alkan'a taslak", 'event_date' => '2026-11-11']);

        $this->assertTrue($res['kaydedildi'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertNull($out['card']);
        $this->assertStringContainsString("⏰ Kurdum: 11 Kasım Çarşamba — Fuat Alkan'a taslak", $out['confirmed']);
        $this->assertStringContainsString('geri al', $out['confirmed']);
        $this->assertStringContainsString('*her ay* yaz', $out['confirmed']); // tek seferlik: tekrar isterse tek kelime
        $r = Reminder::where('phone', Phone::normalize(self::PHONE))->latest('id')->first();
        $this->assertTrue($r->tracked);
        $this->assertNull($r->repeat);
        $this->assertSame('2026-11-11 09:00', $r->next_fire_at->timezone('Europe/Istanbul')->format('Y-m-d H:i'));
    }

    public function test_task_for_today_written_after_the_morning_list_waits_as_todays_pending(): void
    {
        [$res, $out] = $this->propose('bugün belediyeye ruhsat dosyası', ['kind' => 'reminder', 'description' => 'Belediyeye ruhsat dosyası', 'event_date' => '2026-11-10']);

        $this->assertTrue($res['kaydedildi'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Bugünün işlerine ekledim', $out['confirmed']);
        $r = Reminder::where('phone', Phone::normalize(self::PHONE))->latest('id')->first();
        $this->assertSame('2026-11-10', $r->pending_on->toDateString());
        $this->assertStringContainsString('Belediyeye ruhsat dosyası (dün)', (string) $this->agenda('2026-11-11'));

        // Saatli ve geçmişse yine sorulur (geçersiz).
        [$res] = $this->propose('bugün 10da toplantı', ['kind' => 'reminder', 'description' => 'Toplantı', 'event_date' => '2026-11-10', 'event_time' => '10:00']);
        $this->assertArrayHasKey('bulgular', $res);
    }

    public function test_daily_salary_and_changes_keep_their_old_behaviour(): void
    {
        [$res] = $this->propose('her gün 17de kasayı kapat', ['kind' => 'reminder', 'description' => 'Kasayı kapat', 'event_date' => '2026-11-10', 'event_time' => '17:00', 'is_alarm' => true, 'repeat' => 'daily']);
        $this->assertTrue($res['kaydedildi'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE)); // sorusuz kurulur…
        $this->assertFalse(Reminder::where('phone', Phone::normalize(self::PHONE))->latest('id')->first()->tracked); // …ama takip edilmez

        [$res] = $this->propose('her ayın 5i Yusuf maaş', ['kind' => 'reminder', 'description' => 'Yusuf maaş günü', 'event_date' => '2026-12-05', 'repeat' => 'monthly']);
        $this->assertFalse(Reminder::where('phone', Phone::normalize(self::PHONE))->latest('id')->first()->tracked);

        // Kayıtlı hatırlatmayı değiştirmek kartla kalır.
        $r = $this->tracked(['description' => 'QNB kredi', 'event_date' => '2026-11-20']);
        [$res, $out] = $this->propose('QNB yi 10 da hatırlat', ['kind' => 'reminder', 'updates_reminder_id' => $r->id, 'notify_time' => '10:00']);
        $this->assertTrue($res['kabul'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertNotNull($out['card']);
        $this->assertNull($out['confirmed']);
    }

    public function test_morning_list_shows_today_tomorrow_and_pending_for_seven_days(): void
    {
        $this->at('2026-11-10 08:00');
        $fuat = $this->tracked(['description' => "Fuat Alkan'a taslak", 'event_date' => '2026-11-12']);
        $meeting = $this->tracked(['description' => 'Toplantı', 'event_date' => '2026-11-12', 'event_time' => '14:00']);
        Reminders::fromDraft(['description' => 'Eski düzen hatırlatma', 'event_date' => '2026-11-12'], self::PHONE)->forceFill(['status' => 'active'])->save();

        $this->assertNull($this->agenda('2026-11-10')); // günü gelmemiş iş görünmez, mesaj yok

        $this->at('2026-11-11 09:00');
        $text = (string) $this->agenda('2026-11-11');
        $this->assertStringContainsString('📋 *Yarın* (12 Kasım Perşembe)', $text);
        $this->assertStringContainsString("• Fuat Alkan'a taslak", $text);
        $this->assertStringContainsString('• 14:00 Toplantı', $text);
        $this->assertStringNotContainsString('Eski düzen', $text); // takip edilmeyen eski hatırlatma bugünkü gibi ayrı gider
        DailyAgenda::consume(Carbon::parse('2026-11-11', 'Europe/Istanbul'));
        $this->assertSame('2026-11-12 09:00', $fuat->fresh()->next_fire_at->timezone('Europe/Istanbul')->format('Y-m-d H:i')); // "bir gün önce" listeyle gitti

        $this->at('2026-11-12 09:00');
        $text = (string) $this->agenda('2026-11-12');
        $this->assertStringContainsString('📋 *Bugün* (12 Kasım Perşembe)', $text);
        $this->assertStringContainsString('bitti', $text);
        DailyAgenda::consume(Carbon::parse('2026-11-12', 'Europe/Istanbul'));
        $this->assertSame('2026-11-12', $fuat->fresh()->pending_on->toDateString());
        $this->assertSame('2026-11-12', $meeting->fresh()->pending_on->toDateString());
        $this->assertNull($fuat->fresh()->next_fire_at);

        $this->at('2026-11-13 09:00');
        $text = (string) $this->agenda('2026-11-13');
        $this->assertStringContainsString("*Bekleyenler*\n• Fuat Alkan'a taslak (dün)", $text);

        $fuat->fresh()->markDone();
        $text = (string) $this->agenda('2026-11-14');
        $this->assertStringNotContainsString('Fuat', $text);
        $this->assertStringContainsString('Toplantı (2 gündür)', $text);

        $this->assertStringContainsString('Toplantı (7 gündür — gerek yoksa *sil* yaz)', (string) $this->agenda('2026-11-19'));
        $this->assertNull($this->agenda('2026-11-20')); // 7 günden sonra listeden düşer
    }

    public function test_send_reminders_leaves_list_reminders_to_the_morning_list_but_falls_back(): void
    {
        $this->at('2026-11-10 08:00');
        $this->tracked(['description' => 'Liste işi Ahmet parayı al', 'event_date' => '2026-11-11']);
        $this->tracked(['description' => 'Saatli Toplantı', 'event_date' => '2026-11-11', 'event_time' => '10:00']);

        $this->at('2026-11-10 09:05');
        $this->artisan('reminders:send --dry-run')->doesntExpectOutputToContain('Liste işi')->assertSuccessful();
        $this->at('2026-11-10 09:45'); // liste çalışmadıysa kaybolmasın
        $this->artisan('reminders:send --dry-run')->expectsOutputToContain('Liste işi')->assertSuccessful();
        $this->at('2026-11-11 09:05'); // saatlinin 1 saat önceki ayrı mesajı etkilenmez
        $this->artisan('reminders:send --dry-run')->expectsOutputToContain('Saatli Toplantı')->assertSuccessful();
    }

    public function test_morning_command_sends_the_list_even_when_proactive_alerts_are_off(): void
    {
        $this->at('2026-11-10 08:00');
        $this->tracked(['description' => 'Komut listesi işi', 'event_date' => '2026-11-11']);

        $this->artisan('alerts:morning --dry-run --date=2026-11-11')->expectsOutputToContain('Komut listesi işi')->assertSuccessful();
    }

    public function test_reminder_done_tool_marks_done_and_deletes_only_on_request(): void
    {
        $a = $this->tracked(['description' => 'Belediye dosyası', 'event_date' => '2026-11-12']);
        $b = $this->tracked(['description' => 'Logar kapağı', 'event_date' => '2026-11-12']);
        $other = Reminders::fromDraft(['description' => 'Başkasının işi', 'event_date' => '2026-11-12', 'tracked' => true], 'whatsapp:+905558880078');
        $other->save();

        $tb = new AgentToolbox(self::PHONE, 'belediye bitti');
        $this->assertArrayHasKey('hata', $tb->run('reminder_done', ['reminder_ids' => [$other->id], 'action' => 'done']));
        $this->assertArrayHasKey('hata', $tb->run('reminder_done', ['reminder_ids' => [$b->id], 'action' => 'delete'])); // silme sözü yok
        $res = $tb->run('reminder_done', ['reminder_ids' => [$a->id], 'action' => 'done']);
        $this->assertTrue($res['yapıldı'] ?? false);
        $this->assertStringContainsString('Bitti olarak işaretledim: Belediye dosyası', $tb->outcome['confirmed']);
        $this->assertSame('done', $a->fresh()->status);
        $this->assertNotNull($a->fresh()->done_at);

        $tb = new AgentToolbox(self::PHONE, 'logar geri al');
        $tb->run('reminder_done', ['reminder_ids' => [$b->id], 'action' => 'delete']);
        $this->assertSame('cancelled', $b->fresh()->status);
        $this->assertStringContainsString('Sildim: Logar kapağı', $tb->outcome['confirmed']);
    }

    public function test_monthly_task_done_before_its_day_skips_only_that_month(): void
    {
        $r = $this->tracked(['description' => 'QNB kredi ödemesi', 'event_date' => '2026-11-15', 'repeat' => 'monthly']);
        $r->markDone();
        $this->assertSame('2026-12-15', $r->fresh()->event_date->toDateString());
        $this->assertSame('active', $r->fresh()->status);
    }

    /** Kullanıcı 19.12 (Ferhat sondaj kamyonu, panelden "her gün"): her gün tekrarlanan iş "bitti" → tamamen durur; aylık yalnız bu ay. */
    public function test_daily_reminder_stops_when_done_monthly_only_this_month(): void
    {
        $this->at('2026-12-18 10:01');
        $truck = Reminder::create(['phone' => '905558880077', 'text' => 'SONDAJ KAMYONU MUAYENE BİTİYOR', 'event_date' => '2026-12-18',
            'event_time' => '10:00', 'is_alarm' => true, 'repeat' => 'daily', 'status' => 'active']);
        $truck->scheduleNext(now()->subMinute());
        $truck->save();
        $qnb = $this->tracked(['description' => 'QNB kredi ödemesi', 'event_date' => '2027-01-05', 'repeat' => 'monthly']);
        $bread = Reminder::create(['phone' => '905558880077', 'text' => 'Çobanlar ekmek', 'amount' => 69.20, 'event_date' => '2026-12-19',
            'event_time' => '16:00', 'is_alarm' => true, 'repeat' => 'daily', 'status' => 'active']);

        $tb = new AgentToolbox(self::PHONE, 'ikisi de bitti');
        $tb->run('reminder_done', ['reminder_ids' => [$truck->id, $qnb->id], 'action' => 'done']);
        $this->assertSame('done', $truck->fresh()->status);
        $this->assertNull($truck->fresh()->next_fire_at, 'bir daha gelmez');
        $this->assertSame('active', $qnb->fresh()->status, 'aylık sürer');
        $this->assertSame('2027-02-05', $qnb->fresh()->event_date->toDateString());
        $this->assertStringContainsString('SONDAJ KAMYONU MUAYENE BİTİYOR (hatırlatmayı durdurdum)', $tb->outcome['confirmed']);
        $this->assertStringContainsString('QNB kredi ödemesi (bu ayki — sonraki 5 Şubat)', $tb->outcome['confirmed']);

        $this->assertFalse($bread->stopsWhenDone(), 'düzenli gider "bitti" ile durmaz');
    }

    public function test_agent_sees_open_and_pending_items_with_ids(): void
    {
        $r = $this->tracked(['description' => 'Ruhsat dosyası', 'event_date' => '2026-11-12']);
        $r->forceFill(['pending_on' => '2026-11-09'])->save();

        $state = AgentContext::state(self::PHONE);
        $this->assertStringContainsString('HATIRLATMALAR / YAPILACAKLAR', $state);
        $this->assertStringContainsString('#' . $r->id . ': Ruhsat dosyası', $state);
        $this->assertStringContainsString('BEKLİYOR', $state);
        $this->assertStringContainsString('reminder_done', json_encode(AgentToolbox::definitions(), JSON_UNESCAPED_UNICODE));
    }
}
