<?php

namespace Tests\Feature\Products;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/** "Toplu düzenle" (31.12): liste başı (görünen tümü) + seçerek; birim kilidi; yalnız değişen satır kaydedilir. */
class BulkEditProductsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local', 'modules.stock' => true]);
        $this->actingAs(User::factory()->create());
    }

    private function rowsOf($test): array
    {
        return $test->instance()->mountedActions[0]['data']['rows'] ?? [];
    }

    public function test_header_button_loads_all_visible_products_and_saves_only_changed(): void
    {
        $torba = Unit::findOrCreateByName('Torba');
        $palet = Unit::findOrCreateByName('Palet');
        $a = Product::create(['name' => 'BEP Yapıştırıcı', 'type' => Product::TYPE_PRODUCT, 'unit_id' => $torba->id, 'default_price' => 65]);
        $b = Product::create(['name' => 'BEP Sıva', 'type' => Product::TYPE_PRODUCT, 'unit_id' => $torba->id, 'default_price' => 80]);
        $logs = ActivityLog::count();

        $t = Livewire::test(ListProducts::class)->set('tableSearch', 'BEP')->mountAction('bulkEditProducts');
        $rows = $this->rowsOf($t);
        $this->assertCount(2, $rows); // aramaya uyar: yalnız 'BEP' kartları

        $keyA = collect($rows)->search(fn ($r) => $r['id'] === $a->id);
        $rows[$keyA]['name'] = 'BEP Famori yapıştırıcı';
        $rows[$keyA]['package_unit_id'] = $palet->id;
        $rows[$keyA]['package_quantity'] = 64;
        $rows[$keyA]['default_price'] = '70,00';

        $t->setActionData(['rows' => $rows])->callMountedAction()->assertHasNoActionErrors();

        $a->refresh();
        $this->assertSame('BEP Famori yapıştırıcı', $a->name);
        $this->assertSame('1 Palet = 64 Torba', $a->packageLabel());
        $this->assertSame(70.0, (float) $a->default_price);
        $this->assertSame(80.0, (float) $b->fresh()->default_price);
        $this->assertSame(1, ActivityLog::count() - $logs); // dokunulmayan satır kaydedilmez
    }

    public function test_unit_locked_when_product_has_stock_movement(): void
    {
        $torba = Unit::findOrCreateByName('Torba');
        $palet = Unit::findOrCreateByName('Palet');
        $p = Product::create(['name' => 'BEP Stoklu', 'type' => Product::TYPE_PRODUCT, 'unit_id' => $torba->id]);
        $p->countTo(688, now()->toDateString());
        $free = Product::create(['name' => 'BEP Stoksuz', 'type' => Product::TYPE_PRODUCT, 'unit_id' => $torba->id]);

        $t = Livewire::test(ListProducts::class)->set('tableSearch', 'BEP')->mountAction('bulkEditProducts');
        $rows = $this->rowsOf($t);
        foreach ($rows as &$r) {
            $r['unit_id'] = $palet->id;
        }
        $t->setActionData(['rows' => $rows])->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame($torba->id, $p->fresh()->unit_id);     // kilitli
        $this->assertSame($palet->id, $free->fresh()->unit_id);  // serbest
        $this->assertSame(688.0, $p->fresh()->currentStock());
    }

    public function test_rename_to_existing_name_is_refused(): void
    {
        Product::create(['name' => 'BEP Bir', 'type' => Product::TYPE_PRODUCT]);
        $two = Product::create(['name' => 'BEP İki', 'type' => Product::TYPE_PRODUCT]);

        $t = Livewire::test(ListProducts::class)->set('tableSearch', 'BEP')->mountAction('bulkEditProducts');
        $rows = $this->rowsOf($t);
        $k = collect($rows)->search(fn ($r) => $r['id'] === $two->id);
        $rows[$k]['name'] = 'bep bir';
        $t->setActionData(['rows' => $rows])->callMountedAction()->assertHasActionErrors();

        $this->assertSame('BEP İki', $two->fresh()->name);
    }

    public function test_selected_only_bulk_action(): void
    {
        $a = Product::create(['name' => 'BEP Seçili', 'type' => Product::TYPE_PRODUCT, 'default_price' => 10]);
        Product::create(['name' => 'BEP Seçilmedi', 'type' => Product::TYPE_PRODUCT]);

        $t = Livewire::test(ListProducts::class)->mountTableBulkAction('bulkEditSelected', [$a]);
        $rows = $this->rowsOf($t);
        $this->assertCount(1, $rows);
        $rows[array_key_first($rows)]['default_price'] = '12,50';
        $t->setTableBulkActionData(['rows' => $rows])->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();

        $this->assertSame(12.5, (float) $a->fresh()->default_price);
    }
}
