<?php

namespace Tests\Feature;

use App\Models\HubFirm;
use App\Models\HubLedgerEntry;
use App\Models\HubPhone;
use App\Models\WhatsappMessage;
use App\Support\PaymentReminder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Abonelik ödeme hatırlatması (02.01.2027): ödeme günü → 3 gün sonra bir daha → 7. gün yalnız yöneticiye; "Ödedi" ile durur. */
class PaymentReminderTest extends TestCase
{
    use DatabaseTransactions;

    private const MANAGER = '905551112233';

    private const STAFF = '905551114455';

    private string $approval = 'approved';

    private HubFirm $firm;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.enabled' => false,
            'services.twilio.sid' => 'ACtest', 'services.twilio.token' => 'tok', 'services.whatsapp.from' => '+14786665916',
            'services.whatsapp.payment_reminder_content_sid' => 'HXpay',
            'services.whatsapp.reminder_content_sid' => 'HXrem',
            'services.whatsapp.admin_phones' => ['905009998877'],
            'services.billing.iban' => 'TR00 TEST', 'services.billing.holder' => 'Test Kişi',
        ]);
        Cache::flush();
        Http::fake([
            'content.twilio.com/*' => fn () => Http::response(['whatsapp' => ['status' => $this->approval]]),
            'api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201),
        ]);
        HubFirm::query()->update(['is_active' => false]); // yereldeki firmalar komuta karışmasın
        $this->firm = HubFirm::create(['name' => 'Ödeme Test', 'url' => 'https://odeme.test', 'is_active' => true,
            'plan' => 'monthly', 'plan_amount' => 2500, 'plan_started_on' => '2027-01-01', 'plan_day' => 1,
            'settings' => ['payment_reminder' => true]]);
        HubPhone::create(['phone' => self::MANAGER, 'hub_firm_id' => $this->firm->id, 'name' => 'Yönetici', 'is_manager' => true]);
        HubPhone::create(['phone' => self::STAFF, 'hub_firm_id' => $this->firm->id, 'name' => 'Şube', 'is_manager' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function on(string $day): void
    {
        Carbon::setTestNow(Carbon::parse($day . ' 10:00', 'Europe/Istanbul'));
        Artisan::call('hub:payment-reminders');
        $this->firm->refresh();
    }

    /** @return list<array{to:string, vars:?array, body:?string}> */
    private function sentMessages(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), 'api.twilio.com'))
            ->map(fn (Request $r) => ['to' => $r['To'], 'sid' => $r['ContentSid'] ?? null,
                'vars' => isset($r['ContentVariables']) ? json_decode($r['ContentVariables'], true) : null, 'body' => $r['Body'] ?? null])
            ->values()->all();
    }

    public function test_due_day_then_three_days_then_owner_then_stops_when_paid(): void
    {
        $this->on('2026-12-31');
        $this->assertSame([], $this->sentMessages(), 'ödeme gününden önce gitmez');

        $this->on('2027-01-01');
        $sent = $this->sentMessages();
        $this->assertCount(1, $sent, 'yalnız yönetici numarasına');
        $this->assertSame('whatsapp:+' . self::MANAGER, $sent[0]['to']);
        $this->assertSame('HXpay', $sent[0]['sid']);
        $this->assertSame(['1' => 'Ocak 2027 aylık', '2' => '2.500,00'], $sent[0]['vars']);
        $this->assertSame(1, WhatsappMessage::where('kind', 'payment_reminder')->where('phone', self::MANAGER)->count(), 'asistan konuşmada görsün');

        $this->on('2027-01-02');
        $this->assertCount(1, $this->sentMessages(), 'ertesi gün tekrar yok');

        $this->on('2027-01-04');
        $this->assertCount(2, $this->sentMessages(), '3 gün sonra ikinci hatırlatma');

        $this->on('2027-01-08');
        $sent = $this->sentMessages();
        $this->assertCount(3, $sent);
        $this->assertSame('whatsapp:+905009998877', $sent[2]['to'], '7. gün yalnız yöneticiye (Serkan)');
        $this->assertSame('HXrem', $sent[2]['sid']);
        $this->assertStringContainsString('Ödeme Test: Ocak 2027 ücreti (2.500,00 ₺) 7 gündür ödenmedi', $sent[2]['vars']['1']);

        $this->on('2027-01-15');
        $this->assertCount(3, $this->sentMessages(), 'daha fazla gitmez');

        // Ocak ödendi → Şubat ödeme gününe kadar sessiz; Şubat 1'de yeniden başlar.
        HubLedgerEntry::create(['kind' => HubLedgerEntry::PAYMENT, 'hub_firm_id' => $this->firm->id, 'amount' => 2500, 'currency' => 'TRY',
            'starts_on' => '2027-01-01', 'ends_on' => '2027-01-31', 'paid_on' => '2027-01-15']);
        $this->on('2027-01-20');
        $this->assertCount(3, $this->sentMessages());
        $this->on('2027-02-01');
        $this->assertCount(4, $this->sentMessages());
        $this->assertSame(['1' => 'Şubat 2027 aylık', '2' => '2.500,00'], $this->sentMessages()[3]['vars']);
    }

    public function test_off_by_default_and_not_for_suspended(): void
    {
        $this->firm->update(['settings' => []]);
        $this->on('2027-01-01');
        $this->assertSame([], $this->sentMessages(), 'anahtar kapalı');

        $this->firm->update(['settings' => ['payment_reminder' => true], 'suspended_at' => now()]);
        $this->on('2027-01-02');
        $this->assertSame([], $this->sentMessages(), 'durdurulmuş firmaya gitmez');
    }

    public function test_without_approved_template_plain_text_only_if_wrote_in_24h(): void
    {
        $this->approval = 'pending';
        $this->on('2027-01-01');
        $this->assertSame([], $this->sentMessages(), '24 saattir yazmadı → gönderilmez');
        $this->assertSame([], PaymentReminder::sent($this->firm, PaymentReminder::due($this->firm)[0]), 'gitmediyse gitti sayılmaz');

        WhatsappMessage::create(['phone' => self::MANAGER, 'direction' => 'in', 'body' => 'kasa']);
        $this->on('2027-01-02');
        $sent = $this->sentMessages();
        $this->assertCount(1, $sent);
        $this->assertNull($sent[0]['sid']);
        $this->assertStringContainsString('*Hesap Asistanım* Ocak 2027 aylık ücretiniz *2.500,00 ₺*', $sent[0]['body']);
        $this->assertStringContainsString('IBAN: TR00 TEST (Alıcı: Test Kişi)', $sent[0]['body']);
        $this->assertStringNotContainsString('tamam* yaz', $sent[0]['body'], 'genel hatırlatma şablonunun "ödediysen yaz" cümlesi yok');
    }

    public function test_manual_reminder_counts_as_first(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 12:00', 'Europe/Istanbul'));
        $r = PaymentReminder::sendToCustomer($this->firm, PaymentReminder::due($this->firm)[0], PaymentReminder::MANUAL);
        $this->assertSame([self::MANAGER], $r['sent']);

        $this->on('2027-01-03');
        $this->assertCount(1, $this->sentMessages(), 'elle gönderilen ilk hatırlatma sayılır');
        $this->on('2027-01-05');
        $this->assertCount(2, $this->sentMessages(), 'elle gönderimden 3 gün sonra ikinci');
    }

    public function test_very_old_unpaid_period_is_not_reminded_automatically(): void
    {
        $this->on('2027-02-15'); // Ocak 45 gün gecikmiş (en eski ödenmemiş) → kendiliğinden gitmez
        $this->assertSame([], $this->sentMessages());
    }
}
