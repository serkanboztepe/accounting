<?php

namespace Tests\Feature;

use App\Models\Agreement;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\Ops\AgentProposal;
use App\Support\AgreementBalances;
use App\Support\AgreementDesk;
use App\Support\AgreementPrices;
use App\Support\ModuleProfiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Özel fiyat (23.12 Boztepe Ticaret: "Özalkan'a arpayı 16,50'ye vereceğim" — miktar yok, para yok). Yalnız fiyat sözü olan anlaşma
 * cari sayfasında tek satır; o kişiye satışta fiyat kendiliğinden 16,50 (panel + WhatsApp); başka kişiye karttaki 17.
 */
class SpecialPriceTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880077';

    private Party $party;

    private Party $other;

    private Product $barley;

    private Agreement $deal;

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('trade', ['smart_assistant' => true, 'agreements' => true]), 'app.profile' => 'trade']);
        $this->actingAs(User::factory()->create());
        $this->party = Party::create(['name' => 'Özel Fiyat Testi Özalkan']);
        $this->other = Party::create(['name' => 'Özel Fiyat Testi Başka']);
        $kg = Unit::create(['name' => 'kgÖF', 'code' => 'KGOF']);
        $this->barley = Product::create(['name' => 'Özel Fiyat Testi Arpa', 'type' => Product::TYPE_PRODUCT, 'default_price' => 17, 'is_active' => true, 'unit_id' => $kg->id]);
        $this->deal = AgreementDesk::create($this->party, ['direction' => Agreement::DIRECTION_SALE, 'title' => 'ARPA',
            'lines' => [['product_id' => $this->barley->id, 'unit_price' => '16,50']]]);
    }

    public function test_price_only_agreement_is_recognised_and_used_only_for_that_party(): void
    {
        $this->assertTrue(AgreementPrices::isPriceOnly($this->deal->fresh()));
        $this->assertSame(16.5, AgreementPrices::price($this->party->id, $this->barley->id));
        $this->assertNull(AgreementPrices::price($this->other->id, $this->barley->id));

        // Karttaki fiyat değişse de söz verilen fiyat aynı.
        $this->barley->update(['default_price' => 18]);
        $this->assertSame(16.5, AgreementPrices::price($this->party->id, $this->barley->id));
    }

    public function test_party_page_shows_one_line_instead_of_the_agreement_boxes(): void
    {
        $html = \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $this->party->getRouteKey()])->html();

        $this->assertStringContainsString('🏷️ Özel fiyatlar', $html);
        $this->assertStringContainsString('16,50 ₺/kgÖF', $html);
        $this->assertStringNotContainsString('Yapılacak iş', $html, 'sıfırlı anlaşma kutuları çıkmaz');
    }

    public function test_sale_window_fills_the_special_price_for_that_party(): void
    {
        $sale = fn (Party $p) => \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $p->getRouteKey()])
            ->mountAction('newSale')
            ->set('mountedActions.0.data.lines', ['x' => ['product_id' => null, 'quantity' => 500]])
            ->set('mountedActions.0.data.lines.x.product_id', $this->barley->id);

        $page = $sale($this->party);
        $page->assertSet('mountedActions.0.data.lines.x.unit_price', '16,50')
            ->assertSet('mountedActions.0.data.lines.x.amount', '8.250,00')
            ->assertMountedActionModalSee('özel fiyat');
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertEqualsWithDelta(8250, (float) Sale::where('party_id', $this->party->id)->latest('id')->value('total_amount'), 0.01);

        $sale($this->other)->assertSet('mountedActions.0.data.lines.x.unit_price', '17,00');
    }

    /** 23.12 canlı: satış "Anlaşmadan" sekmesinden yapılınca kutular geri gelmişti. Sekme fiyat sözünü göstermez; bağlı satış olsa da tek satır kalır. */
    public function test_agreement_tab_hides_price_only_deal_and_a_linked_sale_keeps_it_one_line(): void
    {
        \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $this->party->getRouteKey()])
            ->mountAction('newSale')
            ->assertMountedActionModalDontSee('Anlaşmadan');

        // Eski yoldan bağlanmış satış (canlıdaki Satış #3 gibi): kalem anlaşma kalemine bağlı.
        $sale = Sale::create(['party_id' => $this->party->id, 'sale_date' => now()]);
        $sale->rebuildFromLines([['product_id' => $this->barley->id, 'quantity' => 500, 'unit_price' => '16,50',
            'agreement_item_id' => $this->deal->items()->value('id')]]);
        $this->assertTrue(AgreementPrices::isPriceOnly($this->deal->fresh()));

        $html = \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $this->party->getRouteKey()])->html();
        $this->assertStringContainsString('🏷️ Özel fiyatlar', $html);
        $this->assertStringNotContainsString('Yapılacak iş', $html);
    }

    /** 23.12 canlı: kapatınca büyük kutu geri geliyordu. Kaldır: satış yapıldıysa kapatır, yapılmadıysa siler; ikisinde de sayfadan kalkar. */
    public function test_removing_or_closing_the_price_hides_it_and_stops_the_price(): void
    {
        $sale = Sale::create(['party_id' => $this->party->id, 'sale_date' => now()]);
        $sale->rebuildFromLines([['product_id' => $this->barley->id, 'quantity' => 500, 'unit_price' => '16,50',
            'agreement_item_id' => $this->deal->items()->value('id')]]);

        \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $this->party->getRouteKey()])
            ->callAction('removeSpecialPrice', arguments: ['agreement' => $this->deal->id]);
        $this->assertSame(Agreement::STATUS_CLOSED, $this->deal->fresh()->status, 'satış yapılmış söz silinmez, kapanır');
        $this->assertNull(AgreementPrices::price($this->party->id, $this->barley->id));
        $this->assertEqualsWithDelta(8250, (float) $sale->fresh()->total_amount, 0.01, 'satış aynen');

        $html = \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $this->party->getRouteKey()])->html();
        $this->assertStringNotContainsString('Özel fiyatlar', $html);
        $this->assertStringNotContainsString('Yapılacak iş', $html, 'kapatılan söz büyük kutuya dönmez');

        // Satış yapılmamış söz: silinir.
        $fresh = AgreementDesk::create($this->other, ['direction' => Agreement::DIRECTION_SALE, 'title' => 'ARPA',
            'lines' => [['product_id' => $this->barley->id, 'unit_price' => '16,00']]]);
        \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $this->other->getRouteKey()])
            ->callAction('removeSpecialPrice', arguments: ['agreement' => $fresh->id]);
        $this->assertNull(Agreement::find($fresh->id));
    }

    public function test_price_only_agreement_is_not_offered_for_payments(): void
    {
        $this->assertSame([], AgreementBalances::choices($this->party, PartyLedgerEntry::TYPE_COLLECTION));

        // Miktarlı anlaşma varsa o seçenek olur, fiyat sözü yine olmaz.
        AgreementDesk::create($this->party, ['direction' => Agreement::DIRECTION_SALE, 'title' => 'YEM',
            'lines' => [['product_id' => $this->barley->id, 'quantity' => 100, 'unit_price' => '16,00']]]);
        $labels = array_column(AgreementBalances::choices($this->party, PartyLedgerEntry::TYPE_COLLECTION), 'label');
        $this->assertNotContains(AgreementBalances::label($this->deal->fresh()), $labels);
        $this->assertCount(2, $labels, 'YEM + Diğer');
    }

    public function test_whatsapp_sale_uses_the_special_price(): void
    {
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);
        $p = AgentProposal::propose(self::PHONE, [['type' => 'record', 'entry' => ['kind' => 'trade_sale', 'party_id' => $this->party->id, 'amount' => 0,
            'items' => [['description' => 'Özel Fiyat Testi Arpa', 'product_id' => $this->barley->id, 'quantity' => 500, 'unit_price' => null, 'amount' => null]]]]], 'test');

        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('8.250,00', $p['card']);
        $this->assertStringContainsString('🏷️ özel fiyat 16,50', $p['card']);
        $this->assertEqualsWithDelta(17, (float) $this->barley->fresh()->default_price, 0.01, 'karttaki fiyat değişmez');
    }
}
