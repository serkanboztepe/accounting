<?php

namespace Tests\Feature;

use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Models\Party;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Support\ModuleProfiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/** 24.12: Stok hareketlerinde Yön / Sebep rozetleri boş çıkıyordu (closure parametresi $s — Filament değeri yalnız $state'e verir). */
class StockMovementLabelsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_direction_and_reason_badges_show_labels(): void
    {
        config(['modules' => ModuleProfiles::resolve('trade', []), 'app.profile' => 'trade']);
        $this->actingAs(User::factory()->create());
        $p = Product::create(['name' => 'Yön Sebep Testi Ürünü', 'type' => Product::TYPE_PRODUCT, 'default_price' => 5, 'is_active' => true]);
        $sale = Sale::create(['party_id' => Party::create(['name' => 'Yön Sebep Testi'])->id, 'sale_date' => now()]);
        $sale->rebuildFromLines([['product_id' => $p->id, 'quantity' => 2, 'unit_price' => '5,00']]);

        $m = $sale->lines()->sole();
        Livewire::test(ListStockMovements::class)
            ->loadTable()
            ->assertTableColumnFormattedStateSet('direction', 'Çıkan', $m)
            ->assertTableColumnFormattedStateSet('reason', 'Satış', $m);
    }
}
