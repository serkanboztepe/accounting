<?php

namespace Tests\Feature;

use App\Filament\Resources\Parties\Pages\EditParty;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\User;
use App\Support\ModuleProfiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Kişi sayfası hesap dökümü (23.12): satış / alış satırına tıklayınca düzenleme penceresi; "Düzenle" / "Aç" yazıları yok;
 * satış penceresinde "Satışı iptal et" → onay → satış, kalemleri ve hesap kaydı silinir.
 */
class StatementRowClickTest extends TestCase
{
    use DatabaseTransactions;

    private Party $party;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('trade', []), 'app.profile' => 'trade']);
        $this->actingAs(User::factory()->create());
        $this->party = Party::create(['name' => 'Satır Tıklama Testi']);
        $this->product = Product::create(['name' => 'Satır Tıklama Ürünü', 'type' => Product::TYPE_PRODUCT, 'default_price' => 10, 'is_active' => true]);
    }

    private function sale(): Sale
    {
        $sale = Sale::create(['party_id' => $this->party->id, 'sale_date' => now()]);
        $sale->rebuildFromLines([['product_id' => $this->product->id, 'quantity' => 3, 'unit_price' => '10,00']]);

        return $sale->fresh();
    }

    public function test_rows_open_windows_without_edit_or_open_links(): void
    {
        $sale = $this->sale();
        $purchase = Purchase::create(['party_id' => $this->party->id, 'purchase_date' => now()]);
        $purchase->rebuildFromLines([['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => '5,00']]);

        $html = Livewire::test(EditParty::class, ['record' => $this->party->getRouteKey()])->html();
        $this->assertStringContainsString("mountAction('editSale', { sale: {$sale->id} })", $html);
        $this->assertStringContainsString("mountAction('editPurchase', { purchase: {$purchase->id} })", $html);
        $this->assertStringNotContainsString('/sales/' . $sale->id . '/edit', $html, 'Aç linki yok');
        $this->assertStringNotContainsString('/purchases/' . $purchase->id . '/edit', $html, 'Aç linki yok');
        $this->assertStringNotContainsString('>Düzenle</button>', $html);
    }

    public function test_edit_window_hides_productless_amount_unless_the_sale_has_one(): void
    {
        $sale = $this->sale();
        Livewire::test(EditParty::class, ['record' => $this->party->getRouteKey()])
            ->mountAction('editSale', ['sale' => $sale->id])
            ->assertMountedActionModalDontSee('Ürünsüz tutar')
            ->set('mountedActions.0.data.notes', 'not')
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertEqualsWithDelta(30, (float) $sale->fresh()->total_amount, 0.01);

        // Eski toplu ciro (yalnız ürünsüz tutar): alan görünür, toplam korunur.
        $till = Sale::create(['party_id' => $this->party->id, 'sale_date' => now(), 'manual_amount' => 500]);
        $till->rebuildFromLines([]);
        Livewire::test(EditParty::class, ['record' => $this->party->getRouteKey()])
            ->mountAction('editSale', ['sale' => $till->id])
            ->assertMountedActionModalSee('Ürünsüz tutar')
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertEqualsWithDelta(500, (float) $till->fresh()->total_amount, 0.01);
    }

    /** 23.12: ürün seçilince "×" (seçimi temizle) düğmesi araya giriyordu, miktara iki Tab gerekiyordu. */
    public function test_line_product_select_has_no_clear_button(): void
    {
        Livewire::test(EditParty::class, ['record' => $this->party->getRouteKey()])
            ->mountAction('newSale')
            ->assertMountedActionModalSeeHtml('canSelectPlaceholder: false')
            ->assertMountedActionModalDontSeeHtml('canSelectPlaceholder: true');
    }

    public function test_cancel_sale_from_the_window_asks_and_deletes(): void
    {
        $sale = $this->sale();
        $this->assertTrue(PartyLedgerEntry::where('sale_id', $sale->id)->exists());

        Livewire::test(EditParty::class, ['record' => $this->party->getRouteKey()])
            ->mountAction('editSale', ['sale' => $sale->id])
            ->assertMountedActionModalSee('Satışı iptal et')
            ->call('mountAction', 'cancelSale', [], ['parentAction' => 'editSale'])
            ->assertActionMounted('deleteDocument')
            ->assertMountedActionModalSee('emin misin')
            ->callMountedAction();

        $this->assertNull(Sale::find($sale->id));
        $this->assertFalse(PartyLedgerEntry::where('sale_id', $sale->id)->exists());
    }
}
