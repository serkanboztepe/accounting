<?php

namespace Tests\Feature;

use App\Filament\Pages\PersonalBudgetReport;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\HubFirm;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Services\Agent\Tools\Report;
use App\Support\PersonalBudget;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Kişisel hesap "Aylık Durum" (01.01.2027): gelir (Para aldım) − gider = kalan; ödeme sonuca girmez. "Şimdi": 2031-05-20. */
class PersonalBudgetTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2031-05-20 10:00', 'Europe/Istanbul'));
        config(['modules.expenses' => true, 'app.personal_budget' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedMay(): void
    {
        $salary = Party::create(['name' => 'PB Maaş']);
        $tenant = Party::create(['name' => 'PB Kiracı']);
        $friend = Party::create(['name' => 'PB Arkadaş']);
        $entry = fn (Party $p, string $type, float $amount, string $date, ?string $desc = null) => PartyLedgerEntry::create(
            ['party_id' => $p->id, 'type' => $type, 'amount' => $amount, 'entry_date' => $date, 'description' => $desc]);

        $entry($salary, PartyLedgerEntry::TYPE_COLLECTION, 60000, '2031-05-01');
        $entry($tenant, PartyLedgerEntry::TYPE_COLLECTION, 15000, '2031-05-05');
        $entry($tenant, PartyLedgerEntry::TYPE_CHECK_BOUNCED, 5000, '2031-05-10');          // karşılıksız → gelirden düşer
        $entry($tenant, PartyLedgerEntry::TYPE_COLLECTION, 9999, '2031-05-02', 'Alacak kaydı — devir'); // devir satırı sayılmaz
        $entry($salary, PartyLedgerEntry::TYPE_COLLECTION, 60000, '2031-04-01');           // başka ay
        $entry($friend, PartyLedgerEntry::TYPE_PAYMENT, 7000, '2031-05-12');               // ödeme: yalnız bilgi

        $market = ExpenseCategory::create(['name' => 'PB Market']);
        $fuel = ExpenseCategory::create(['name' => 'PB Akaryakıt']);
        Expense::create(['expense_date' => '2031-05-03', 'amount' => 4000, 'expense_category_id' => $market->id, 'payment_status' => 'paid', 'description' => 'Market']);
        Expense::create(['expense_date' => '2031-05-15', 'amount' => 2500, 'expense_category_id' => $market->id, 'payment_status' => 'paid', 'description' => 'Market']);
        Expense::create(['expense_date' => '2031-05-18', 'amount' => 3000, 'expense_category_id' => $fuel->id, 'payment_status' => 'paid', 'description' => 'Benzin']);
        Expense::create(['expense_date' => '2031-04-28', 'amount' => 800, 'expense_category_id' => $fuel->id, 'payment_status' => 'paid', 'description' => 'Nisan']);
    }

    public function test_month_is_income_minus_expenses_and_payments_are_info_only(): void
    {
        $this->seedMay();

        $r = PersonalBudget::forMonth(Carbon::parse('2031-05-01'));

        $this->assertSame('Mayıs 2031', $r['label']);
        $this->assertEqualsWithDelta(70000, $r['income'], 0.001);      // 60.000 + 15.000 − 5.000 (devir hariç)
        $this->assertEqualsWithDelta(9500, $r['expenses'], 0.001);     // 4.000 + 2.500 + 3.000
        $this->assertEqualsWithDelta(60500, $r['result'], 0.001);
        $this->assertEqualsWithDelta(7000, $r['payments'], 0.001);
        $this->assertSame([['name' => 'PB Maaş', 'amount' => 60000.0], ['name' => 'PB Kiracı', 'amount' => 10000.0]], $r['income_by_source']);
        $this->assertSame([['name' => 'PB Market', 'amount' => 6500.0], ['name' => 'PB Akaryakıt', 'amount' => 3000.0]], $r['expenses_by_category']);
    }

    public function test_last_months_newest_first(): void
    {
        $this->seedMay();

        $months = PersonalBudget::lastMonths(2);

        $this->assertSame(['Mayıs 2031', 'Nisan 2031'], array_column($months, 'label'));
        $this->assertEqualsWithDelta(59200, $months[1]['result'], 0.001); // Nisan: 60.000 − 800
    }

    public function test_page_only_in_personal_account(): void
    {
        $this->assertFalse(PersonalBudgetReport::canAccess());
        config(['app.personal_budget' => true]);
        $this->assertTrue(PersonalBudgetReport::canAccess());
    }

    public function test_page_renders_month_breakdown_and_switches_month(): void
    {
        $this->seedMay();
        config(['app.personal_budget' => true]);
        $this->actingAs(\App\Models\User::factory()->create());

        $this->get(PersonalBudgetReport::getUrl())->assertOk()
            ->assertSee('Mayıs 2031 (bu ay)')->assertSee('60.500,00')->assertSee('PB Market')->assertSee('PB Kiracı')
            ->assertSee('kişilere ödenen', false);

        \Livewire\Livewire::test(PersonalBudgetReport::class)->call('select', 1)
            ->assertSee('Nisan 2031')->assertSee('59.200,00')->assertDontSee('PB Kiracı');
    }

    public function test_page_is_forbidden_in_business_account(): void
    {
        $this->actingAs(\App\Models\User::factory()->create());
        $this->get(PersonalBudgetReport::getUrl())->assertForbidden();
    }

    public function test_whatsapp_period_answers_personal_numbers_only_in_personal_account(): void
    {
        $this->seedMay();

        $business = Report::run(['kind' => 'period', 'date_from' => '2031-05-01', 'date_to' => '2031-05-31']);
        $this->assertArrayHasKey('ciro', $business);                  // işletmede eskisi gibi
        $this->assertArrayNotHasKey('kalan (gelir − gider)', $business);

        config(['app.personal_budget' => true]);
        $personal = Report::run(['kind' => 'period', 'date_from' => '2031-05-01', 'date_to' => '2031-05-31']);
        $this->assertArrayNotHasKey('ciro', $personal);
        $this->assertEqualsWithDelta(70000, $personal['gelir (kişilerden Para aldım)'], 0.001);
        $this->assertEqualsWithDelta(60500, $personal['kalan (gelir − gider)'], 0.001);
    }

    public function test_hub_setting_round_trips_and_defaults_off(): void
    {
        $firm = new HubFirm(['settings' => []]);
        $this->assertFalse($firm->settingsWithDefaults()['personal_budget']);

        $firm->settings = HubFirm::settingsFromFeaturesForm(['personal_budget' => true, 'feat_expenses' => true]);
        $this->assertTrue($firm->settingsWithDefaults()['personal_budget']);
        $this->assertTrue($firm->featuresFormData()['personal_budget']);

        // Kutu kapatılınca kapanır; diğer ayarlar korunur.
        $firm->settings = HubFirm::settingsFromFeaturesForm(['feat_expenses' => true, 'business_note' => 'Kişisel'], (array) $firm->settings);
        $this->assertFalse($firm->settingsWithDefaults()['personal_budget']);
        $this->assertSame('Kişisel', $firm->settingsWithDefaults()['business_note']);
    }
}
