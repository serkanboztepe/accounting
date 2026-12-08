<?php

namespace Tests\Feature;

use App\Filament\Resources\Parties\Pages\EditParty;
use App\Models\Agreement;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\Product;
use App\Models\Project;
use App\Models\Unit;
use App\Models\User;
use App\Support\AgreementBalances;
use App\Support\AgreementDesk;
use App\Support\AgreementSummary;
use App\Support\Forms\AgreementPaymentChoice;
use App\Support\ModuleProfiles;
use App\Support\PartyStatement;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Toplu ödeme (kullanıcı 08.12): "Kapıda 80 kaldı, mermerde 120 — 200 ödedim; parça parça girince sonra '120'yi ne ara ödedim' diyorum".
 * "Hepsi — en eski borçtan": ekstrede TEK satır, anlaşmalara en eski borçtan başlayarak gösterimde dağılır; artan "Diğer"de kalır.
 * Hazır seçim: tutar tek anlaşmanın kalanına eşitse o, değilse Hepsi. Eski kayıtlar (spread=false) aynen.
 */
class AgreementSpreadPaymentTest extends TestCase
{
    use DatabaseTransactions;

    private Party $party;

    private Project $site;

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('muteahhit', ['agreements' => true]), 'app.env' => 'local']);
        $this->actingAs(User::factory()->create());
        $this->party = Party::create(['name' => 'SP Test Yapı Market']);
        $this->site = Project::create(['name' => 'SP Test Şantiye', 'status' => 'active']);
    }

    private function agreement(string $title, float $price, int $daysAgo, string $direction = Agreement::DIRECTION_PURCHASE): Agreement
    {
        $product = Product::create(['name' => 'SP ' . $title, 'type' => Product::TYPE_SERVICE, 'is_active' => true,
            'unit_id' => Unit::firstOrCreate(['name' => 'adet'], ['code' => 'sp_adet'])->id]);
        $a = AgreementDesk::create($this->party, [
            'direction' => $direction, 'agreement_date' => now()->subDays($daysAgo)->toDateString(), 'title' => $title,
            'project_id' => $this->site->id, 'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => $price]],
        ])->loadForCard();
        AgreementDesk::deliver($this->party, $direction, [['agreement_item_id' => $a->items[0]->id, 'quantity' => 1]], now()->toDateString());

        return $a;
    }

    /** Kapı (eski) 80.000, Mermer (yeni) 120.000 borç. */
    private function twoDebts(): array
    {
        return [$this->agreement('Kapı', 80000, 20), $this->agreement('Mermer', 120000, 10)];
    }

    private function pay(float $amount, bool $spread = true, ?Agreement $a = null, int $daysAgo = 0): PartyLedgerEntry
    {
        return PartyLedgerEntry::create(['party_id' => $this->party->id, 'entry_date' => now()->subDays($daysAgo)->toDateString(),
            'type' => PartyLedgerEntry::TYPE_PAYMENT, 'amount' => $amount, 'agreement_id' => $a?->id, 'spread' => $spread]);
    }

    private function balanceOf(Agreement $a): float
    {
        return AgreementBalances::balance($a->fresh()->loadForCard());
    }

    private function page()
    {
        return Livewire::test(EditParty::class, ['record' => $this->party->getRouteKey()]);
    }

    private function choiceOptions($page): array
    {
        $out = [];
        $page->assertFormFieldExists('agreement_choice', function ($field) use (&$out) {
            $out = $field->getOptions();

            return true;
        });

        return $out;
    }

    // ── Hesap ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_spread_pays_oldest_first_and_excess_stays_other(): void
    {
        [$kapi, $mermer] = $this->twoDebts();
        $this->pay(150000);

        $this->assertEqualsWithDelta(0, $this->balanceOf($kapi), 0.01, 'en eski önce kapanır');
        $this->assertEqualsWithDelta(50000, $this->balanceOf($mermer), 0.01);
        $this->assertEqualsWithDelta(80000, AgreementBalances::paid($kapi->fresh()), 0.01);

        $this->pay(100000);                                     // 50.000 Mermer'i kapatır, 50.000 artar
        $this->assertEqualsWithDelta(0, $this->balanceOf($mermer), 0.01);
        $data = AgreementBalances::forParty($this->party);
        $this->assertEqualsWithDelta(-50000, $data['other'][Agreement::DIRECTION_PURCHASE], 0.01, 'fazlası Diğer alışlarda (alacaklıyız)');
        $net = collect($data['rows'])->sum(fn ($r) => -$r['balance']);
        $this->assertEqualsWithDelta(PartyStatement::build($this->party)['balance'], $net + $data['other'][Agreement::DIRECTION_SALE], 0.01,
            'parçaların toplamı cari bakiyesi');
    }

    public function test_linked_payments_count_first_and_old_records_unchanged(): void
    {
        [$kapi, $mermer] = $this->twoDebts();
        $this->pay(30000, false, $kapi);                        // eski usul bağlı ödeme
        $this->pay(10000, false);                               // eski usul anlaşma dışı — dağıtılmaz
        $this->pay(60000);                                      // Kapı'da 50.000 kalmıştı → kapanır, 10.000 Mermer'e

        $this->assertEqualsWithDelta(0, $this->balanceOf($kapi), 0.01);
        $this->assertEqualsWithDelta(110000, $this->balanceOf($mermer), 0.01);
        $this->assertEqualsWithDelta(-10000, AgreementBalances::forParty($this->party)['other'][Agreement::DIRECTION_PURCHASE], 0.01);
    }

    public function test_statement_single_row_with_tag_and_agreement_filters_match(): void
    {
        [$kapi, $mermer] = $this->twoDebts();
        $entry = $this->pay(200000);

        $rows = collect(PartyStatement::build($this->party)['rows'])->where('entry_id', $entry->id);
        $this->assertCount(1, $rows, 'ekstrede tek satır');
        $this->assertSame('Toplu: Kapı 80.000 · Mermer 120.000', $rows->first()['agreement_title']);

        $full = PartyStatement::build($this->party)['balance'];
        $k = PartyStatement::build($this->party, ['agreement' => (string) $kapi->id])['balance'];
        $m = PartyStatement::build($this->party, ['agreement' => (string) $mermer->id])['balance'];
        $o = PartyStatement::build($this->party, ['agreement' => 'other'])['balance'];
        $this->assertEqualsWithDelta(-$this->balanceOf($kapi), $k, 0.01);
        $this->assertEqualsWithDelta(-$this->balanceOf($mermer), $m, 0.01);
        $this->assertEqualsWithDelta($full, $k + $m + $o, 0.01, 'süzgeç parçaları = cari bakiyesi');

        $this->page()->assertSee('Toplu: Kapı 80.000 · Mermer 120.000')
            ->assertDontSeeHtml("mountAction('linkAgreement', { entry: " . $entry->id . ' })');
    }

    public function test_agreement_page_lists_share_and_total_matches_paid(): void
    {
        [, $mermer] = $this->twoDebts();
        $this->pay(150000);

        $summary = AgreementSummary::build($mermer->fresh());
        $this->assertCount(1, $summary['payments']);
        $this->assertEqualsWithDelta(70000, $summary['payments'][0]['amount'], 0.01);
        $this->assertStringContainsString('Toplu ödemeden pay (toplam 150.000 ₺)', $summary['payments'][0]['desc']);
        $this->assertEqualsWithDelta($summary['paid'], collect($summary['payments'])->sum('amount'), 0.01);
    }

    // ── Pencere ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_window_preselects_all_and_previews_distribution(): void
    {
        [$kapi, $mermer] = $this->twoDebts();
        $page = $this->page()->mountAction('newLedgerEntry', ['type' => PartyLedgerEntry::TYPE_PAYMENT])
            ->assertSet('mountedActions.0.data.agreement_choice', AgreementPaymentChoice::ALL);
        $this->assertSame('Hepsi — en eski borçtan başla: 2 kalemde toplam 200.000 borcun var', $this->choiceOptions($page)[AgreementPaymentChoice::ALL]);

        $page->set('mountedActions.0.data.amount', '250.000,00');
        $this->assertSame('Hepsi — en eski borçtan başla: Kapı (SP Test Şantiye): 80.000 kapanır ✅ · Mermer (SP Test Şantiye): 120.000 kapanır ✅'
            . ' · 50.000 fazla — alacaklı olacaksın', $this->choiceOptions($page)[AgreementPaymentChoice::ALL]);

        $page->set('mountedActions.0.data.amount', '150.000,00');
        $this->assertSame('Hepsi — en eski borçtan başla: Kapı (SP Test Şantiye): 80.000 kapanır ✅ · Mermer (SP Test Şantiye): 70.000 düşer, 50.000 kalır',
            $this->choiceOptions($page)[AgreementPaymentChoice::ALL]);
        $page->callMountedAction()->assertHasNoActionErrors();

        $entry = PartyLedgerEntry::where('party_id', $this->party->id)->where('type', PartyLedgerEntry::TYPE_PAYMENT)->sole();
        $this->assertTrue($entry->spread);
        $this->assertNull($entry->agreement_id);
        $this->assertEqualsWithDelta(0, $this->balanceOf($kapi), 0.01);
        $this->assertEqualsWithDelta(50000, $this->balanceOf($mermer), 0.01);
    }

    public function test_amount_equal_to_one_remaining_selects_it_and_manual_choice_is_kept(): void
    {
        [$kapi, $mermer] = $this->twoDebts();
        $page = $this->page()->mountAction('newLedgerEntry', ['type' => PartyLedgerEntry::TYPE_PAYMENT])
            ->set('mountedActions.0.data.amount', '120.000,00')
            ->assertSet('mountedActions.0.data.agreement_choice', (string) $mermer->id)
            ->set('mountedActions.0.data.amount', '100.000,00')
            ->assertSet('mountedActions.0.data.agreement_choice', AgreementPaymentChoice::ALL);

        // Elle Kapı seçildikten sonra tutar değişse de seçim kalır.
        $page->set('mountedActions.0.data.agreement_choice', (string) $kapi->id)
            ->set('mountedActions.0.data.amount', '120.000,00')
            ->assertSet('mountedActions.0.data.agreement_choice', (string) $kapi->id);
    }

    public function test_no_all_option_with_single_owing_agreement(): void
    {
        $this->agreement('Kapı', 80000, 20);
        $page = $this->page()->mountAction('newLedgerEntry', ['type' => PartyLedgerEntry::TYPE_PAYMENT])
            ->assertSet('mountedActions.0.data.agreement_choice', null)
            ->set('mountedActions.0.data.amount', '80.000,00');
        $this->assertArrayNotHasKey(AgreementPaymentChoice::ALL, $this->choiceOptions($page));
    }

    /** Serkan Usulli (Muhasebe, 08.12): tek anlaşma 35.000 + anlaşma dışı borç 45.000 → "Hepsi" çıkar, artan en son Diğer'i kapatır. */
    public function test_single_agreement_plus_other_debt_offers_all(): void
    {
        $cam = $this->agreement('Cam Balkon', 35000, 20);
        PartyLedgerEntry::create(['party_id' => $this->party->id, 'entry_date' => now()->subDays(30)->toDateString(),
            'type' => PartyLedgerEntry::TYPE_PURCHASE, 'amount' => 45000, 'description' => 'Anlaşma dışı alış']);

        $page = $this->page()->mountAction('newLedgerEntry', ['type' => PartyLedgerEntry::TYPE_PAYMENT])
            ->assertSet('mountedActions.0.data.agreement_choice', AgreementPaymentChoice::ALL);
        $this->assertSame('Hepsi — en eski borçtan başla: 2 kalemde toplam 80.000 borcun var', $this->choiceOptions($page)[AgreementPaymentChoice::ALL]);

        $page->set('mountedActions.0.data.amount', '90.000,00');
        $this->assertSame('Hepsi — en eski borçtan başla: Cam Balkon (SP Test Şantiye): 35.000 kapanır ✅ · Diğer alışlar: 45.000 kapanır ✅'
            . ' · 10.000 fazla — alacaklı olacaksın', $this->choiceOptions($page)[AgreementPaymentChoice::ALL]);

        $page->set('mountedActions.0.data.amount', '50.000,00');
        $this->assertSame('Hepsi — en eski borçtan başla: Cam Balkon (SP Test Şantiye): 35.000 kapanır ✅ · Diğer alışlar: 15.000 düşer, 30.000 kalır',
            $this->choiceOptions($page)[AgreementPaymentChoice::ALL]);
        $page->callMountedAction()->assertHasNoActionErrors();

        $this->assertEqualsWithDelta(0, $this->balanceOf($cam), 0.01);
        $this->assertEqualsWithDelta(30000, AgreementBalances::forParty($this->party)['other'][Agreement::DIRECTION_PURCHASE], 0.01);
        $this->assertEqualsWithDelta(-30000, PartyStatement::build($this->party)['balance'], 0.01, 'cari toplamı');
        $tag = collect(PartyStatement::build($this->party)['rows'])->firstWhere('ledger_type', PartyLedgerEntry::TYPE_PAYMENT)['agreement_title'];
        $this->assertSame('Toplu: Cam Balkon 35.000 · Diğer alışlar 15.000', $tag, 'Diğer\'e düşen de etikette');
    }

    /** Düzgün Yıldırım (08.12): üç "Su Tesisatı" — aynı adlı anlaşmalar tarihle ayrılır (liste, önizleme, ekstre); tek ad değişmez. */
    public function test_same_name_agreements_get_date(): void
    {
        $old = $this->agreement('Su Tesisatı', 100000, 40);
        $new = $this->agreement('Su Tesisatı', 300000, 10);
        $kapi = $this->agreement('Kapı', 50000, 5);
        $d1 = $old->agreement_date->format('d.m');
        $d2 = $new->agreement_date->format('d.m');

        $this->assertSame("Su Tesisatı ($d1, SP Test Şantiye)", AgreementBalances::label($old));
        $this->assertSame('Kapı (SP Test Şantiye)', AgreementBalances::label($kapi), 'ad tekse tarih yok');

        $this->pay(250000);
        $tag = collect(PartyStatement::build($this->party)['rows'])->firstWhere('ledger_type', PartyLedgerEntry::TYPE_PAYMENT)['agreement_title'];
        $this->assertSame("Toplu: Su Tesisatı ($d1) 100.000 · Su Tesisatı ($d2) 150.000", $tag);

        $page = $this->page()->mountAction('newLedgerEntry', ['type' => PartyLedgerEntry::TYPE_PAYMENT])
            ->set('mountedActions.0.data.amount', '200.000,00');
        $options = $this->choiceOptions($page);
        $this->assertStringStartsWith("Su Tesisatı ($d2, SP Test Şantiye): 150.000 borcun vardı", $options[$new->id]);
        $this->assertSame("Hepsi — en eski borçtan başla: Su Tesisatı ($d2, SP Test Şantiye): 150.000 kapanır ✅ · Kapı (SP Test Şantiye): 50.000 kapanır ✅",
            $options[AgreementPaymentChoice::ALL]);
    }

    public function test_amount_equal_to_other_debt_selects_other(): void
    {
        $this->agreement('Cam Balkon', 35000, 20);
        PartyLedgerEntry::create(['party_id' => $this->party->id, 'entry_date' => now()->subDays(30)->toDateString(),
            'type' => PartyLedgerEntry::TYPE_PURCHASE, 'amount' => 45000]);
        $this->page()->mountAction('newLedgerEntry', ['type' => PartyLedgerEntry::TYPE_PAYMENT])
            ->set('mountedActions.0.data.amount', '45.000,00')
            ->assertSet('mountedActions.0.data.agreement_choice', AgreementPaymentChoice::OTHER);
    }

    public function test_collection_window_spreads_sale_agreements(): void
    {
        $daire = $this->agreement('Daire 1', 300000, 30, Agreement::DIRECTION_SALE);
        $dukkan = $this->agreement('Dükkan', 200000, 15, Agreement::DIRECTION_SALE);
        $this->page()->mountAction('newCollection')
            ->assertSet('mountedActions.0.data.agreement_choice', AgreementPaymentChoice::ALL)
            ->set('mountedActions.0.data.amount', '350.000,00')
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertTrue(PartyLedgerEntry::where('party_id', $this->party->id)->where('type', PartyLedgerEntry::TYPE_COLLECTION)->sole()->spread);
        $this->assertEqualsWithDelta(0, $this->balanceOf($daire), 0.01);
        $this->assertEqualsWithDelta(150000, $this->balanceOf($dukkan), 0.01);
    }

    public function test_edit_spread_entry_shows_balances_before_it_and_can_switch_to_one_agreement(): void
    {
        [$kapi, $mermer] = $this->twoDebts();
        $entry = $this->pay(150000);

        $page = $this->page()->mountAction('editLedgerEntry', ['entry' => $entry->id])
            ->assertSet('mountedActions.0.data.agreement_choice', AgreementPaymentChoice::ALL);
        $options = $this->choiceOptions($page);
        $this->assertSame('Kapı (SP Test Şantiye): 80.000 borcun vardı, 70.000 alacaklı olacaksın', $options[$kapi->id], 'öncesi = bu ödeme yokmuş gibi');
        $this->assertStringContainsString('Mermer (SP Test Şantiye): 120.000 borcun vardı', $options[$mermer->id]);
        $this->assertStringContainsString('Kapı (SP Test Şantiye): 80.000 kapanır ✅ · Mermer (SP Test Şantiye): 70.000 düşer, 50.000 kalır',
            $options[AgreementPaymentChoice::ALL]);

        $page->set('mountedActions.0.data.agreement_choice', (string) $mermer->id)->callMountedAction()->assertHasNoActionErrors();
        $entry->refresh();
        $this->assertFalse($entry->spread);
        $this->assertSame($mermer->id, (int) $entry->agreement_id);
        $this->assertEqualsWithDelta(80000, $this->balanceOf($kapi), 0.01);
        $this->assertEqualsWithDelta(-30000, $this->balanceOf($mermer), 0.01);
    }

    public function test_link_old_payment_as_all(): void
    {
        [$kapi, $mermer] = $this->twoDebts();
        $old = $this->pay(100000, false);
        $this->page()->mountAction('linkAgreement', ['entry' => $old->id])
            ->set('mountedActions.0.data.agreement_choice', AgreementPaymentChoice::ALL)
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertTrue($old->fresh()->spread);
        $this->assertEqualsWithDelta(0, $this->balanceOf($kapi), 0.01);
        $this->assertEqualsWithDelta(100000, $this->balanceOf($mermer), 0.01);
    }
}
