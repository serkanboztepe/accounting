<?php

namespace Tests\Feature;

use App\Filament\Resources\Parties\Pages\EditParty;
use App\Models\Agreement;
use App\Models\Party;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Unit;
use App\Models\User;
use App\Support\AgreementDesk;
use App\Support\ModuleProfiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Satış/Alım Yaptım "Anlaşmadan" sekmesi (23.12): tablo (Ürün · Kalan · Teslim edilen · Birim fiyat · Tutar); işaret kutusu yok —
 * miktar yazılan kalem teslimata girer; birim fiyat kilitli (gönderilen değil anlaşmadaki fiyat).
 */
class AgreementTabTableTest extends TestCase
{
    use DatabaseTransactions;

    public function test_quantity_selects_the_item_and_price_is_locked(): void
    {
        config(['modules' => ModuleProfiles::resolve('trade', ['agreements' => true]), 'app.profile' => 'trade']);
        $this->actingAs(User::factory()->create());
        $party = Party::create(['name' => 'Anlaşma Tablosu Testi']);
        $unit = Unit::create(['name' => 'AdetAT', 'code' => 'ADAT']);
        $feed = Product::create(['name' => 'Anlaşma Tablosu Yemi', 'type' => Product::TYPE_PRODUCT, 'default_price' => 1300, 'is_active' => true, 'unit_id' => $unit->id]);
        $a = AgreementDesk::create($party, ['direction' => Agreement::DIRECTION_SALE, 'title' => 'YEM',
            'lines' => [['product_id' => $feed->id, 'quantity' => 100, 'unit_price' => '1.200,00']]]);

        $page = Livewire::test(EditParty::class, ['record' => $party->getRouteKey()])->mountAction('newSale');
        $page->assertMountedActionModalSee('Kalan')
            ->assertMountedActionModalSee('100 AdetAT')
            ->assertMountedActionModalSee('1.200,00 ₺')
            ->assertMountedActionModalDontSee('Fiyatı değiştirdiysem');
        $this->assertStringNotContainsString('type="checkbox"', $page->html(), 'işaret kutusu yok');

        $group = array_key_first($page->get('mountedActions.0.data.agreement_lines'));
        $row = array_key_first($page->get("mountedActions.0.data.agreement_lines.$group"));
        $path = "mountedActions.0.data.agreement_lines.$group.$row";
        $page->set("$path.quantity", '20')
            ->assertSet("$path.take", true)
            ->assertMountedActionModalSee('24.000,00 ₺')
            ->assertMountedActionModalSee('Anlaşmadan 24.000,00 ₺ = Toplam 24.000,00 ₺')
            ->set("$path.unit_price", '1,00')        // kilitli: elle gönderilse bile anlaşmadaki fiyat
            ->set('mountedActions.0.data.lines', [])
            ->callMountedAction()->assertHasNoActionErrors();

        $sale = Sale::where('party_id', $party->id)->latest('id')->first();
        $this->assertEqualsWithDelta(24000, (float) $sale->total_amount, 0.01);
        $this->assertEqualsWithDelta(20, $a->fresh()->loadForCard()->items[0]->deliveredQuantity(), 0.001);
        $this->assertEqualsWithDelta(1200, (float) $a->fresh()->loadForCard()->items[0]->unit_price, 0.01, 'anlaşma fiyatı değişmez');

        // Miktar silinince kalem teslimattan çıkar.
        $page2 = Livewire::test(EditParty::class, ['record' => $party->getRouteKey()])->mountAction('newSale');
        $g = array_key_first($page2->get('mountedActions.0.data.agreement_lines'));
        $r = array_key_first($page2->get("mountedActions.0.data.agreement_lines.$g"));
        $page2->set("mountedActions.0.data.agreement_lines.$g.$r.quantity", '5')
            ->set("mountedActions.0.data.agreement_lines.$g.$r.quantity", '')
            ->assertSet("mountedActions.0.data.agreement_lines.$g.$r.take", false);
    }
}
