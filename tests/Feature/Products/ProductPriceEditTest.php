<?php

namespace Tests\Feature\Products;

use App\Filament\Resources\Products\Actions\UpdateSalePriceBulkAction as U;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/** Listede yerinde satış fiyatı + toplu satış fiyatı güncelleme (31.12; yuvarlama yok, alış fiyatına dokunulmaz). */
class ProductPriceEditTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local']);
        $this->actingAs(User::factory()->create());
    }

    public function test_new_price_math_without_rounding(): void
    {
        $this->assertSame(71.5, U::newPrice(65.0, 'percent_up', 10));
        $this->assertSame(58.5, U::newPrice(65.0, 'percent_down', 10));
        $this->assertSame(115.0, U::newPrice(65.0, 'add', 50));
        $this->assertSame(15.0, U::newPrice(65.0, 'subtract', 50));
        $this->assertNull(U::newPrice(40.0, 'subtract', 50));      // sıfırın altı → atlanır
        $this->assertNull(U::newPrice(null, 'add', 50));           // fiyatı yok → atlanır
        $this->assertSame(50.0, U::newPrice(null, 'set', 50));     // hepsine aynı fiyat boşa da yazar
        $this->assertSame(73.33, U::newPrice(66.66, 'percent_up', 10)); // kuruşa yuvarlanır, TL'ye değil
        // 5 ₺'ye yukarı: 71,50 → 75; 551,50 → 555; tam katı olduğu gibi; indirimde de yukarı.
        $this->assertSame(75.0, U::newPrice(65.0, 'percent_up', 10, 'up5'));
        $this->assertSame(555.0, U::newPrice(501.36, 'percent_up', 10, 'up5'));
        $this->assertSame(75.0, U::newPrice(25.0, 'add', 50, 'up5'));
        $this->assertSame(60.0, U::newPrice(65.0, 'percent_down', 10, 'up5'));
        $this->assertSame(115.0, U::newPrice(65.0, 'add', 50, 'up5'));
    }

    public function test_bulk_add_50_tl_updates_only_sale_price_and_logs_each(): void
    {
        $a = Product::create(['name' => 'PPE Yapıştırıcı', 'type' => Product::TYPE_PRODUCT, 'default_price' => 65, 'purchase_price' => 50]);
        $b = Product::create(['name' => 'PPE Sıva', 'type' => Product::TYPE_PRODUCT, 'default_price' => 80]);
        $c = Product::create(['name' => 'PPE Fiyatsız', 'type' => Product::TYPE_PRODUCT]);
        $logsBefore = ActivityLog::count();
        $d = Product::create(['name' => 'PPE Yuvarlanan', 'type' => Product::TYPE_PRODUCT, 'default_price' => 501.36]);

        Livewire::test(ListProducts::class)
            ->callTableBulkAction('updateSalePrice', [$d], data: ['method' => 'percent_up', 'value' => '10', 'rounding' => 'up5'])
            ->assertHasNoTableBulkActionErrors();
        $this->assertSame(555.0, (float) $d->fresh()->default_price);
        $logsBefore = ActivityLog::count();

        Livewire::test(ListProducts::class)
            ->callTableBulkAction('updateSalePrice', [$a, $b, $c], data: ['method' => 'add', 'value' => '50'])
            ->assertHasNoTableBulkActionErrors();

        $this->assertSame(115.0, (float) $a->fresh()->default_price);
        $this->assertSame(50.0, (float) $a->fresh()->purchase_price); // alış fiyatına dokunulmaz
        $this->assertSame(130.0, (float) $b->fresh()->default_price);
        $this->assertNull($c->fresh()->default_price);
        $this->assertSame(2, ActivityLog::count() - $logsBefore);
    }

    public function test_inline_sale_price_edit_parses_turkish_money(): void
    {
        $p = Product::create(['name' => 'PPE Satır', 'type' => Product::TYPE_PRODUCT, 'default_price' => 65]);

        Livewire::test(ListProducts::class)
            ->call('updateTableColumnState', 'default_price', (string) $p->getKey(), '1.250,50');

        $this->assertSame(1250.5, (float) $p->fresh()->default_price);

        Livewire::test(ListProducts::class)
            ->call('updateTableColumnState', 'default_price', (string) $p->getKey(), '');
        $this->assertNull($p->fresh()->default_price);
    }
}
