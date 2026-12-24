<?php

namespace Tests\Feature;

use App\Filament\Resources\Agreements\Pages\CreateAgreement;
use App\Filament\Resources\Parties\Pages\EditParty;
use App\Models\Agreement;
use App\Models\Party;
use App\Models\PartyPrice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\Ops\AgentProposal;
use App\Services\Whatsapp\AgreementDraft;
use App\Support\ModuleProfiles;
use App\Support\SpecialPrices;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Özel fiyat (23.12 Boztepe Ticaret, party_prices): "Özalkan'a arpa 16,50" — anlaşma değil, kişi + ürün + fiyat.
 * Kişi sayfasında tek satır (Değiştir / Sil); o kişiye satışta fiyat kendiliğinden gelir (panel + WhatsApp), başkasına karttaki.
 */
class SpecialPriceTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880077';

    private Party $party;

    private Party $other;

    private Product $barley;

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('trade', ['smart_assistant' => true, 'agreements' => true]), 'app.profile' => 'trade']);
        $this->actingAs(User::factory()->create());
        $this->party = Party::create(['name' => 'Özel Fiyat Testi Özalkan']);
        $this->other = Party::create(['name' => 'Özel Fiyat Testi Başka']);
        $kg = Unit::create(['name' => 'kgÖF', 'code' => 'KGOF']);
        $this->barley = Product::create(['name' => 'Özel Fiyat Testi Arpa', 'type' => Product::TYPE_PRODUCT, 'default_price' => 17, 'is_active' => true, 'unit_id' => $kg->id]);
    }

    private function page(Party $p)
    {
        return Livewire::test(EditParty::class, ['record' => $p->getRouteKey()]);
    }

    public function test_window_has_sale_keyboard_navigation_and_no_clear_button(): void
    {
        $this->page($this->party)->mountAction('specialPrices')
            ->assertMountedActionModalSeeHtml('x-on:keydown.capture')
            ->assertMountedActionModalSeeHtml('canSelectPlaceholder: false') // × yok: Tab tek basışta fiyata geçer
            ->assertMountedActionModalDontSeeHtml('canSelectPlaceholder: true');
    }

    public function test_window_creates_when_empty_lists_when_present_and_syncs(): void
    {
        // Yokken: boş bir satırla oluşturma; sayfada ayrı satır yok.
        $this->page($this->party)->mountAction('specialPrices')
            ->assertSet('mountedActions.0.data.prices', fn ($rows) => count($rows) === 1 && empty(array_values($rows)[0]['product_id']))
            ->set('mountedActions.0.data.prices', ['a' => ['product_id' => $this->barley->id, 'unit_price' => '16,50']])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(16.5, SpecialPrices::price($this->party->id, $this->barley->id));
        $this->assertNull(SpecialPrices::price($this->other->id, $this->barley->id));
        $this->assertSame(0, Agreement::where('party_id', $this->party->id)->count(), 'anlaşma açılmaz');

        $html = $this->page($this->party)->html();
        $this->assertStringContainsString('Özel fiyatlar (1)', $html);
        $this->assertStringNotContainsString('🏷️ Özel fiyatlar', $html, 'kalemler sayfanın üstünde görünmez');

        // Varken: mevcutlar gelir; karttaki fiyat değişse de özel fiyat aynı; fiyatı değiştir.
        $this->barley->update(['default_price' => 18]);
        $this->assertSame(16.5, SpecialPrices::price($this->party->id, $this->barley->id));
        $page = $this->page($this->party)->mountAction('specialPrices')
            ->assertSet('mountedActions.0.data.prices', fn ($rows) => count($rows) === 1 && array_values($rows)[0]['unit_price'] === '16,50');
        $key = array_key_first($page->get('mountedActions.0.data.prices'));
        $page->set("mountedActions.0.data.prices.$key.unit_price", '16,00')->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(16.0, SpecialPrices::price($this->party->id, $this->barley->id));
        $this->assertSame(1, PartyPrice::where('party_id', $this->party->id)->count());

        // Aynı ürün iki kez olmaz; satır silinince özel fiyat silinir.
        $this->expectsValidation(fn () => SpecialPrices::sync($this->party, [['product_id' => $this->barley->id, 'unit_price' => '1'], ['product_id' => $this->barley->id, 'unit_price' => '2']]));
        $this->page($this->party)->mountAction('specialPrices')->set('mountedActions.0.data.prices', [])->callMountedAction();
        $this->assertNull(SpecialPrices::price($this->party->id, $this->barley->id));
        $this->assertStringNotContainsString('Özel fiyatlar (', $this->page($this->party)->html());
    }

    private function expectsValidation(\Closure $fn): void
    {
        try {
            $fn();
            $this->fail('doğrulama hatası bekleniyordu');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_sale_window_fills_the_special_price_only_for_that_party_and_past_sales_stay(): void
    {
        SpecialPrices::set($this->party, $this->barley->id, '16,50');
        $sale = fn (Party $p) => $this->page($p)->mountAction('newSale')
            ->set('mountedActions.0.data.lines', ['x' => ['product_id' => null, 'quantity' => 500]])
            ->set('mountedActions.0.data.lines.x.product_id', $this->barley->id);

        $page = $sale($this->party);
        $page->assertSet('mountedActions.0.data.lines.x.unit_price', '16,50')
            ->assertSet('mountedActions.0.data.lines.x.amount', '8.250,00')
            ->assertMountedActionModalSeeHtml('title="Özel fiyat · karttaki 17,00 ₺"')
            ->assertMountedActionModalDontSee('🏷️ özel fiyat')
            ->assertMountedActionModalDontSee('Anlaşmadan');
        $page->callMountedAction()->assertHasNoActionErrors();
        $saleId = Sale::where('party_id', $this->party->id)->latest('id')->value('id');
        $this->assertEqualsWithDelta(8250, (float) Sale::find($saleId)->total_amount, 0.01);

        $sale($this->other)->assertSet('mountedActions.0.data.lines.x.unit_price', '17,00');

        // Fiyat değişse / silinse de yapılmış satış aynen.
        SpecialPrices::set($this->party, $this->barley->id, '15,00');
        PartyPrice::where('party_id', $this->party->id)->delete();
        $this->assertEqualsWithDelta(8250, (float) Sale::find($saleId)->total_amount, 0.01);
    }

    public function test_price_only_agreement_page_saves_a_special_price_instead(): void
    {
        Livewire::test(CreateAgreement::class)
            ->set('data.party_id', $this->party->id)
            ->set('data.direction', Agreement::DIRECTION_SALE)
            ->set('data.lines', [['product_id' => $this->barley->id, 'unit_price' => '16,50']])
            ->call('save');

        $this->assertSame(16.5, SpecialPrices::price($this->party->id, $this->barley->id));
        $this->assertSame(0, Agreement::where('party_id', $this->party->id)->count());

        // Miktarlı anlaşma eskisi gibi anlaşma.
        Livewire::test(CreateAgreement::class)
            ->set('data.party_id', $this->party->id)
            ->set('data.direction', Agreement::DIRECTION_SALE)
            ->set('data.lines', [['product_id' => $this->barley->id, 'quantity' => 100, 'unit_price' => '16,00']])
            ->call('save');
        $this->assertSame(1, Agreement::where('party_id', $this->party->id)->count());
    }

    public function test_whatsapp_price_only_agreement_becomes_special_price(): void
    {
        [$text] = AgreementDraft::commit(['party_id' => $this->party->id, 'agreement_direction' => 'sale',
            'agreement_items' => [['description' => 'Özel Fiyat Testi Arpa', 'product_id' => $this->barley->id, 'quantity' => null,
                'unit_price' => 16.5, 'amount' => null, 'unit' => null, 'free' => false]]]);

        $this->assertStringContainsString('Özel fiyat kaydedildi', $text);
        $this->assertSame(16.5, SpecialPrices::price($this->party->id, $this->barley->id));
        $this->assertSame(0, Agreement::where('party_id', $this->party->id)->count());
    }

    /** 23.12: satış anlaşmasında yazılar yöne göre genel dil (iş/mal/avans yok). */
    public function test_sale_agreement_box_uses_delivery_wording(): void
    {
        $a = \App\Support\AgreementDesk::create($this->party, ['direction' => Agreement::DIRECTION_SALE, 'title' => 'YEM',
            'advance' => true, 'advance_amount' => '1.000,00', 'advance_payment_type' => 'cash',
            'lines' => [['product_id' => $this->barley->id, 'quantity' => 100, 'unit_price' => '10,00']]]);
        $this->assertNotNull($a);

        $html = $this->page($this->party)->html();
        foreach (['Peşin alınan', 'Teslim edilecek', 'Teslim edilen', 'Tahsil edilen', '1.000 peşin', 'teslim edince Satış Yaptım'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        foreach (['Avans aldık', 'Yapılacak iş', 'Gelecek mal', 'borçlusun', 'mal/iş gelince'] as $text) {
            $this->assertStringNotContainsString($text, $html, $text);
        }
    }

    public function test_whatsapp_sale_uses_the_special_price(): void
    {
        SpecialPrices::set($this->party, $this->barley->id, '16,50');
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);
        $p = AgentProposal::propose(self::PHONE, [['type' => 'record', 'entry' => ['kind' => 'trade_sale', 'party_id' => $this->party->id, 'amount' => 0,
            'items' => [['description' => 'Özel Fiyat Testi Arpa', 'product_id' => $this->barley->id, 'quantity' => 500, 'unit_price' => null, 'amount' => null]]]]], 'test');

        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('8.250,00', $p['card']);
        $this->assertStringContainsString('🏷️ özel fiyat 16,50', $p['card']);
        $this->assertEqualsWithDelta(17, (float) $this->barley->fresh()->default_price, 0.01, 'karttaki fiyat değişmez');
    }
}
