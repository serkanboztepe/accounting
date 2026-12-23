<?php

namespace Tests\Feature;

use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\Ops\AgentProposal;
use App\Support\ModuleProfiles;
use App\Support\PartyStatement;
use App\Support\StockReporting;
use App\Support\TradeDesk;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Satışta toplama indirim (23.12 Boztepe Ticaret: "500 ₺ indirim yaptım"). Ürün satırları aynen kalır; satış toplamı, müşterinin
 * borcu ve satış raporu indirimli. Ekstre ve çıktıda ayrı satır. WhatsApp kartında "İndirim: −500".
 */
class SaleDiscountTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880066';

    private Party $party;

    private Product $feed;

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('trade', ['smart_assistant' => true]), 'app.profile' => 'trade']);
        $this->actingAs(User::factory()->create());
        $this->party = Party::create(['name' => 'İndirim Testi Çiftçi']);
        $this->feed = Product::create(['name' => 'İndirim Testi Yem', 'type' => Product::TYPE_PRODUCT, 'default_price' => 450, 'is_active' => true]);
    }

    private function sale(float $discount): Sale
    {
        $sale = Sale::create(['party_id' => $this->party->id, 'sale_date' => now(), 'discount_amount' => $discount]);
        $sale->rebuildFromLines([['product_id' => $this->feed->id, 'quantity' => 20, 'unit_price' => '450,00', 'amount' => '9.000,00']]);

        return $sale->fresh();
    }

    public function test_discount_lowers_total_and_debt_but_keeps_line_prices(): void
    {
        $sale = $this->sale(500);

        $this->assertEqualsWithDelta(8500, (float) $sale->total_amount, 0.01);
        $this->assertEqualsWithDelta(9000, (float) $sale->lines()->sum('amount'), 0.01, 'satır fiyatları değişmez');
        $this->assertEqualsWithDelta(8500, (float) PartyLedgerEntry::where('sale_id', $sale->id)->value('amount'), 0.01);
        $this->assertEqualsWithDelta(8500, (float) PartyStatement::build($this->party)['balance'], 0.01);
    }

    public function test_sale_without_discount_is_unchanged(): void
    {
        $this->assertEqualsWithDelta(9000, (float) $this->sale(0)->total_amount, 0.01);
    }

    public function test_discount_larger_than_total_is_capped_and_desk_rejects_it(): void
    {
        $sale = $this->sale(12000);
        $this->assertEqualsWithDelta(0, (float) $sale->total_amount, 0.01);
        $this->assertEqualsWithDelta(9000, (float) $sale->discount_amount, 0.01);

        $this->expectException(ValidationException::class);
        TradeDesk::saveSale(['mode' => 'party', 'party_id' => $this->party->id, 'discount_amount' => '10.000,00',
            'lines' => [['product_id' => $this->feed->id, 'quantity' => 20, 'unit_price' => '450,00', 'amount' => '9.000,00']]]);
    }

    public function test_statement_shows_discount_line_and_sales_report_nets_it(): void
    {
        $this->sale(500);

        $row = collect(PartyStatement::build($this->party, ['detailed' => true])['rows'])->firstWhere('ledger_type', PartyLedgerEntry::TYPE_SALE);
        $this->assertContains('İndirim = −500,00 ₺', $row['lines']);
        $sale = Sale::where('party_id', $this->party->id)->latest('id')->first();
        $this->assertSame('Satış #' . $sale->id, $row['desc'], '23.12: "Direkt satış" yazmaz');
        // Eski satırlar ("Direkt satış #N") gösterimde "Satış #N"; veri değişmez.
        PartyLedgerEntry::where('sale_id', $sale->id)->update(['description' => 'Direkt satış #' . $sale->id]);
        $old = collect(PartyStatement::build($this->party)['rows'])->firstWhere('ledger_type', PartyLedgerEntry::TYPE_SALE);
        $this->assertSame('Satış #' . $sale->id, $old['desc']);

        $sale = Sale::where('party_id', $this->party->id)->latest('id')->first();
        $this->get(route('sale.print', $sale))->assertOk()
            ->assertSee('Ara Toplam')->assertSee('9.000,00')->assertSee('−500,00')->assertSee('8.500,00');

        $report = collect(StockReporting::salesSummary('party'))->firstWhere('id', $this->party->id);
        $this->assertEqualsWithDelta(9000, $report['gross'], 0.01);
        $this->assertEqualsWithDelta(500, $report['disc'], 0.01);
        $this->assertEqualsWithDelta(8500, $report['net'], 0.01);
    }

    public function test_party_sale_window_saves_discount_and_shows_subtotal(): void
    {
        \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $this->party->getRouteKey()])
            ->mountAction('newSale')
            ->set('mountedActions.0.data.lines', ['x' => ['product_id' => $this->feed->id, 'quantity' => 20, 'unit_price' => '450,00', 'amount' => '9.000,00']])
            ->set('mountedActions.0.data.discount_amount', '500,00')
            ->assertMountedActionModalSeeHtml('x-on:keydown.capture="(e => {') // ↓/↑ ile satır gezme betiği tabloya bağlı
            ->assertMountedActionModalSee('Ara toplam: 9.000,00 ₺ · İndirim: −500,00 ₺ · Toplam: 8.500,00 ₺')
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $sale = Sale::where('party_id', $this->party->id)->latest('id')->first();
        $this->assertEqualsWithDelta(500, (float) $sale->discount_amount, 0.01);
        $this->assertEqualsWithDelta(8500, (float) $sale->total_amount, 0.01);
    }

    /** İndirim tarihin yanında (grid içinde) — toplamdan büyükse pencere kaydetmez. */
    public function test_party_sale_window_rejects_discount_above_total(): void
    {
        \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $this->party->getRouteKey()])
            ->mountAction('newSale')
            ->set('mountedActions.0.data.lines', ['x' => ['product_id' => $this->feed->id, 'quantity' => 2, 'unit_price' => '450,00', 'amount' => '900,00']])
            ->set('mountedActions.0.data.discount_amount', '1.000,00')
            ->callMountedAction()
            ->assertHasActionErrors(['discount_amount']);
        $this->assertSame(0, Sale::where('party_id', $this->party->id)->count());
    }

    /** 23.12: adetli üründe miktar virgülsüz ve tam sayı; düzenlemede "20.00" değil "20". */
    public function test_count_unit_quantity_is_whole_and_shown_without_decimals(): void
    {
        $adet = \App\Models\Unit::create(['name' => 'adet', 'code' => 'ADT-T']);
        $this->feed->update(['unit_id' => $adet->id]);
        $this->assertSame('20', \App\Support\Forms\TradeLines::inputQuantity('20.00'));
        $this->assertSame('2.5', \App\Support\Forms\TradeLines::inputQuantity('2.50'));

        $page = \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $this->party->getRouteKey()])
            ->mountAction('newSale')
            ->set('mountedActions.0.data.lines', ['x' => ['product_id' => $this->feed->id, 'quantity' => '2.5', 'unit_price' => '450,00', 'amount' => '1.125,00']])
            ->callMountedAction();
        $page->assertHasActionErrors(['lines.x.quantity']);
        $this->assertSame(0, Sale::where('party_id', $this->party->id)->count());
    }

    public function test_whatsapp_sale_with_discount_shows_it_on_the_card_and_saves_it(): void
    {
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);
        $p = AgentProposal::propose(self::PHONE, [['type' => 'record', 'entry' => ['kind' => 'trade_sale', 'party_id' => $this->party->id,
            'amount' => 0, 'discount' => 500,
            'items' => [['description' => 'İndirim Testi Yem', 'product_id' => $this->feed->id, 'quantity' => 20, 'unit_price' => 450, 'amount' => null]]]]], 'test');
        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('İndirim: −500,00 ₺', $p['card']);
        $this->assertStringContainsString('Toplam: 8.500,00 ₺', $p['card']);

        AgentProposal::markSent($p['proposal_id']);
        $r = AgentProposal::confirm(self::PHONE, $p['proposal_id'], 'evet');
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));

        $sale = Sale::where('party_id', $this->party->id)->latest('id')->first();
        $this->assertEqualsWithDelta(500, (float) $sale->discount_amount, 0.01);
        $this->assertEqualsWithDelta(8500, (float) $sale->total_amount, 0.01);
        $this->assertNull($sale->manual_amount, 'indirim ürünsüz tutar sanılmaz');
        $this->assertEqualsWithDelta(8500, (float) PartyStatement::build($this->party)['balance'], 0.01);
    }
}
