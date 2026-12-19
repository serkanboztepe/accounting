<?php

namespace Tests\Feature;

use App\Models\Check;
use App\Models\Party;
use App\Support\CheckReminders;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Çek vadesi hatırlatması (şablon mesaj) + "çekler" cevabı. */
class CheckRemindersTest extends TestCase
{
    use DatabaseTransactions;

    private Party $party;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'modules.checks' => true,
            'services.twilio.sid' => 'ACtest',
            'services.twilio.token' => 'tok',
            'services.twilio.verify_signature' => false,
            'services.twilio.allowed_phones' => ['05453606783'],
            'services.whatsapp.from' => '+14786665916',
            'services.whatsapp.check_reminder_content_sid' => 'HXtest',
            'services.whatsapp.reminder_phones' => ['0545 360 67 83'],
            'services.whatsapp.check_reminder_days' => [3, 0],
        ]);
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201), '*' => Http::response('', 200)]);
        // Hafta içi sabit bir gün (pazartesi 10.03.2031): hafta sonu kuralı (vade cumartesi/pazar → pazartesi) testleri günden etkilemesin.
        $this->at('2031-03-10');
        // Testte dev verisindeki gerçek çekler karışmasın.
        Check::query()->update(['status' => 'paid']);
        $this->party = Party::create(['name' => 'Deniz Beton Test']);
    }

    private function at(string $date): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse($date . ' 08:00', 'Europe/Istanbul')->setTimezone(config('app.timezone')));
    }

    /** Kullanıcı 19.12: hafta sonu vadeli çek ilk pazartesi ödenir — cuma "yarın" denmez, pazar "yarın (pazartesi)", pazartesi "bugün". */
    public function test_weekend_due_check_is_reminded_for_monday(): void
    {
        config(['services.whatsapp.check_reminder_days' => [1, 0]]);
        $this->check(5, 176000); // 15.03.2031 cumartesi

        $this->at('2031-03-14'); // cuma
        $this->artisan('checks:remind')->assertSuccessful();
        $this->at('2031-03-15'); // cumartesi (vade günü)
        $this->artisan('checks:remind')->assertSuccessful();
        Http::assertSentCount(0);

        $this->at('2031-03-16'); // pazar
        $this->artisan('checks:remind')->assertSuccessful();
        Http::assertSent(fn (ClientRequest $r) => json_decode($r['ContentVariables'], true)['1'] === 'yarın (17.03.2031)');
        $this->assertStringContainsString('hafta sonu, ödeme 17.03', \App\Models\WhatsappMessage::where('kind', 'check_reminder')->latest('id')->value('body'));

        $this->at('2031-03-17'); // pazartesi
        $this->artisan('checks:remind')->assertSuccessful();
        Http::assertSent(fn (ClientRequest $r) => json_decode($r['ContentVariables'], true)['1'] === 'bugün');
        Http::assertSentCount(2);

        $this->assertStringNotContainsString('gecikmiş', CheckReminders::listText(), 'pazartesi ödeme günü — gecikmiş değil');
        $this->assertStringContainsString('15.03 (ödeme 17.03 pazartesi)', CheckReminders::listText());
        $this->assertTrue(CheckReminders::payDate(\Illuminate\Support\Carbon::parse('2031-03-16'))->isSameDay(\Illuminate\Support\Carbon::parse('2031-03-17')), 'pazar → pazartesi');
        $this->assertTrue(CheckReminders::payDate(\Illuminate\Support\Carbon::parse('2031-03-14'))->isSameDay(\Illuminate\Support\Carbon::parse('2031-03-14')), 'hafta içi aynı gün');
    }

    /** Kullanıcı onayı 19.12: 2027 tatilleri — bayram ve sabit günler sonraki ilk iş gününe kayar, arife kaymaz. */
    public function test_holidays_move_pay_date_to_next_working_day(): void
    {
        $pay = fn (string $d) => CheckReminders::payDate(\Illuminate\Support\Carbon::parse($d))->toDateString();
        foreach ([
            '2027-01-01' => '2027-01-04', '2027-01-03' => '2027-01-04',
            '2027-03-08' => '2027-03-08', '2027-03-09' => '2027-03-12', '2027-03-11' => '2027-03-12',
            '2027-04-23' => '2027-04-26', '2027-05-01' => '2027-05-03',
            '2027-05-15' => '2027-05-20', '2027-05-16' => '2027-05-20', '2027-05-19' => '2027-05-20',
            '2027-07-15' => '2027-07-16', '2027-08-28' => '2027-08-31', '2027-08-30' => '2027-08-31',
            '2027-10-28' => '2027-10-28', '2027-10-29' => '2027-11-01', '2027-10-31' => '2027-11-01',
            '2027-06-09' => '2027-06-09',
        ] as $due => $expected) {
            $this->assertSame($expected, $pay($due), $due);
        }

        // Kurban: 15–19 Mayıs vadeliler 19 Mayıs "yarın", 20 Mayıs "bugün"; bayram içinde hatırlatma yok.
        config(['services.whatsapp.check_reminder_days' => [1, 0]]);
        Check::create(['party_id' => $this->party->id, 'due_date' => '2027-05-17', 'amount' => 50000, 'status' => 'issued', 'check_number' => 'K1']);
        $this->at('2027-05-14');
        $this->artisan('checks:remind')->assertSuccessful();
        Http::assertSentCount(0);
        $this->at('2027-05-19');
        $this->artisan('checks:remind')->assertSuccessful();
        Http::assertSent(fn (ClientRequest $r) => json_decode($r['ContentVariables'], true)['1'] === 'yarın (20.05.2027)');
        $this->assertStringContainsString('vade 17.05 resmi tatil, ödeme 20.05', \App\Models\WhatsappMessage::where('kind', 'check_reminder')->latest('id')->value('body'));
        $this->at('2027-05-20');
        $this->artisan('checks:remind')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertStringContainsString('17.05 (ödeme 20.05 perşembe)', CheckReminders::listText());
    }

    private function check(int $daysFromToday, float $amount, string $status = 'issued', array $extra = []): Check
    {
        return Check::create(array_merge([
            'party_id' => $this->party->id,
            'due_date' => CheckReminders::today()->addDays($daysFromToday)->toDateString(),
            'amount' => $amount,
            'status' => $status,
            'check_number' => 'T' . random_int(1000, 9999),
        ], $extra));
    }

    public function test_sends_template_for_checks_due_in_3_days_and_today(): void
    {
        $this->check(3, 100000);
        $this->check(3, 20000.5);
        $this->check(0, 5000);
        $this->check(3, 999, 'paid');      // ödenmiş → sayılmaz
        $this->check(5, 777);              // 5 gün → bugün hatırlatılmaz

        $this->artisan('checks:remind')->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(function (ClientRequest $r) {
            $vars = json_decode($r['ContentVariables'], true);

            return str_contains($r->url(), '/Accounts/ACtest/Messages.json')
                && $r['To'] === 'whatsapp:+905453606783'
                && $r['From'] === 'whatsapp:+14786665916'
                && $r['ContentSid'] === 'HXtest'
                && $vars['2'] === '2' && $vars['3'] === '120.000,50'
                && str_ends_with($vars['1'], 'tarihinde');
        });
        Http::assertSent(fn (ClientRequest $r) => json_decode($r['ContentVariables'], true)['1'] === 'bugün');
    }

    public function test_does_not_send_twice_same_day(): void
    {
        $this->check(0, 5000);

        $this->artisan('checks:remind')->assertSuccessful();
        $this->artisan('checks:remind')->assertSuccessful();

        Http::assertSentCount(1);
    }

    public function test_dry_run_and_missing_config_send_nothing(): void
    {
        $this->check(0, 5000);

        $this->artisan('checks:remind --dry-run')->assertSuccessful();
        config(['services.whatsapp.check_reminder_content_sid' => null]);
        $this->artisan('checks:remind')->assertSuccessful();

        Http::assertNothingSent();
    }

    /** Yıldız 23.10: müşteriden aldığımız çek de vadesinde hatırlatılır (bankaya vermeyi unutmasın); tahsil edilmişse hatırlatılmaz. */
    public function test_received_customer_checks_are_reminded(): void
    {
        $entry = \App\Models\PartyLedgerEntry::create([
            'party_id' => $this->party->id, 'entry_date' => now(), 'type' => \App\Models\PartyLedgerEntry::TYPE_COLLECTION,
            'payment_type' => 'check', 'amount' => 8000, 'description' => 'Müşteri çeki',
        ]);
        $this->check(0, 8000, 'portfolio', ['party_ledger_entry_id' => $entry->id]);
        $this->check(0, 500, 'collected');   // tahsil edildi → sayılmaz

        $this->artisan('checks:remind')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $r) => json_decode($r['ContentVariables'], true)['3'] === '8.000,00');
    }

    public function test_cekler_reply_separates_given_and_received(): void
    {
        $this->check(2, 3000);
        $this->check(5, 45000, 'portfolio');

        $res = $this->post('/whatsapp/webhook', ['From' => 'whatsapp:+905453606783', 'Body' => 'Çekler', 'NumMedia' => 0])
            ->assertOk()->getContent();

        $this->assertStringContainsString('Verdiğin çekler', $res);
        $this->assertStringContainsString('Aldığın çekler', $res);
        $this->assertStringContainsString('3.000,00', $res);
        $this->assertStringContainsString('45.000,00', $res);
        $this->assertTrue(mb_strpos($res, '3.000,00') < mb_strpos($res, 'Aldığın çekler'), 'verilen çek kendi bölümünde');
    }

    public function test_cekler_reply_lists_upcoming_and_overdue_checks(): void
    {
        $this->check(-3, 3000); // cuma vadeli — pazartesi gecikmiş (cumartesi vadeli olsaydı ödemesi bugün olurdu)
        $this->check(4, 45000);
        $this->check(30, 1);  // 14 günden sonra → listede yok

        $res = $this->post('/whatsapp/webhook', ['From' => 'whatsapp:+905453606783', 'Body' => 'Çekler', 'NumMedia' => 0])
            ->assertOk()->getContent();

        $this->assertStringContainsString('Deniz Beton Test', $res);
        $this->assertStringContainsString('gecikmiş', $res);
        $this->assertStringContainsString('48.000,00', $res);
        $this->assertStringNotContainsString('1,00 ₺', $res);
    }
}
