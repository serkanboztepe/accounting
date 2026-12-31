<?php

namespace Tests\Feature\Products;

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/** Ambalaj bilgisi + "Toplu ürün gir" (31.12 Yen Yapı sayım kâğıtları). */
class BulkProductEntryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local']);
        $this->actingAs(User::factory()->create());
    }

    public function test_package_label_uses_card_unit(): void
    {
        $torba = Unit::findOrCreateByName('Torba');
        $palet = Unit::findOrCreateByName('Palet');
        $p = Product::create(['name' => 'BPE Yapıştırıcı', 'type' => Product::TYPE_PRODUCT, 'unit_id' => $torba->id,
            'package_unit_id' => $palet->id, 'package_quantity' => 64]);

        $this->assertSame('1 Palet = 64 Torba', $p->packageLabel());
        $this->assertNull(Product::create(['name' => 'BPE Ambalajsız', 'type' => Product::TYPE_PRODUCT])->packageLabel());
        $this->assertSame('1 Palet = 64 Torba', $p->activityDetails()['Ambalaj'] ?? null);
    }

    public function test_unit_search_offers_new_option_only_without_exact_match(): void
    {
        Unit::findOrCreateByName('Torba');
        $select = (new \ReflectionMethod(\App\Filament\Resources\Products\Actions\BulkCreateProductsAction::class, 'unitPick'))->invoke(null, 'u', 'x');

        $results = $this->searchResults($select, 'tor');
        $this->assertContains('Torba', $results);
        $this->assertContains('tor (yeni)', $results);
        $this->assertNotContains('torba (yeni)', $this->searchResults($select, 'torba'));
        $this->assertContains('BPE Bağ (yeni)', $this->searchResults($select, 'BPE Bağ'));
    }

    private function searchResults($select, string $q): array
    {
        $prop = new \ReflectionProperty($select, 'getSearchResultsUsing');

        return array_values(($prop->getValue($select))($q));
    }

    public function test_unit_find_or_create_is_case_insensitive_and_unique_code(): void
    {
        $a = Unit::findOrCreateByName('Teneke');
        $this->assertSame($a->id, Unit::findOrCreateByName('teneke')->id);
        $this->assertSame($a->id, Unit::findOrCreateByName('  TENEKE ')->id);
    }

    public function test_list_page_shows_bulk_button_and_package_note(): void
    {
        $torba = Unit::findOrCreateByName('Torba');
        $palet = Unit::findOrCreateByName('Palet');
        Product::create(['name' => 'BPE Mineral sıva', 'type' => Product::TYPE_PRODUCT, 'unit_id' => $torba->id,
            'package_unit_id' => $palet->id, 'package_quantity' => 64]);

        $this->get('/admin/products')->assertOk()
            ->assertSee('Toplu ürün gir')
            ->assertSee('1 Palet = 64 Torba');
    }

    public function test_bulk_entry_creates_cards_units_package_and_opening_count(): void
    {
        config(['modules.stock' => true]);
        $torba = Unit::findOrCreateByName('Torba');
        $palet = Unit::findOrCreateByName('Palet');

        Livewire::test(ListProducts::class)
            ->callAction('bulkCreateProducts', data: [
                'count_date' => '2026-12-23',
                'rows' => [
                    ['name' => 'BPE Famori yapıştırıcı', 'unit_name' => $torba->id, 'package_unit_name' => $palet->id, 'package_quantity' => 64, 'counted' => 688, 'default_price' => '65,00'],
                    ['name' => 'BPE Silikonlu boya Mix 1', 'unit_name' => 'new:BPE Teneke', 'counted' => 218],
                    ['name' => '', 'unit_name' => null],
                ],
            ])
            ->assertHasNoActionErrors();

        $y = Product::where('name', 'BPE Famori yapıştırıcı')->firstOrFail();
        $this->assertSame(Product::TYPE_PRODUCT, $y->type);
        $this->assertSame('1 Palet = 64 Torba', $y->packageLabel());
        $this->assertSame(688.0, $y->currentStock());
        $this->assertSame(65.0, (float) $y->default_price);
        $m = $y->stockMovements()->first();
        $this->assertSame(StockMovement::REASON_ADJUSTMENT, $m->reason);
        $this->assertSame('2026-12-23', $m->movement_date->toDateString());
        $this->assertSame('Açılış sayımı', $m->notes);

        $boya = Product::where('name', 'BPE Silikonlu boya Mix 1')->firstOrFail();
        $this->assertSame(218.0, $boya->currentStock());
        // Yazılan birim yoksa eklenir; varsa (büyük/küçük harf fark etmez) o kullanılır.
        $this->assertSame('BPE Teneke', $boya->unit->name);
        $this->assertSame($torba->id, $y->unit_id);
        $this->assertSame($palet->id, $y->package_unit_id);
        $this->assertSame(0, Product::where('name', '')->count());
    }

    public function test_bulk_entry_refuses_existing_name_and_duplicate_rows(): void
    {
        Product::create(['name' => 'BPE Var olan', 'type' => Product::TYPE_PRODUCT]);

        Livewire::test(ListProducts::class)
            ->callAction('bulkCreateProducts', data: [
                'count_date' => now()->toDateString(),
                'rows' => [
                    ['name' => 'bpe var olan'],
                    ['name' => 'BPE İkiz'],
                    ['name' => 'bpe ikiz'],
                ],
            ])
            ->assertHasActionErrors();

        $this->assertSame(1, Product::whereRaw('LOWER(name) LIKE ?', ['bpe%'])->count());
    }

    public function test_package_must_differ_from_unit(): void
    {
        $torba = Unit::findOrCreateByName('Torba');

        Livewire::test(ListProducts::class)
            ->callAction('bulkCreateProducts', data: [
                'count_date' => now()->toDateString(),
                'rows' => [['name' => 'BPE Hatalı ambalaj', 'unit_name' => $torba->id, 'package_unit_name' => 'new:torba', 'package_quantity' => 10]],
            ])
            ->assertHasActionErrors();

        $this->assertFalse(Product::where('name', 'BPE Hatalı ambalaj')->exists());
    }
}
