<?php

namespace Tests\Feature\Agent;

use App\Models\Party;
use App\Models\Product;
use App\Models\Project;
use App\Models\Sale;
use App\Models\User;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\Ops\AgentProposal;
use App\Support\ModuleProfiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Satışta yeri ürün belirler (23.12, Çiftlik: süt hep "Çiftlik · 2026" — her satışta 11 seçenekli liste soruluyordu):
 * ürün bugüne kadar tek yerden satıldıysa sorulmaz; birden çok yer / Genel / ilk satış → bugünkü gibi sorulur.
 */
class SalePlaceFromProductTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880066';

    private Project $farm;

    private Project $field;

    private Party $bakery;

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('trade', ['smart_assistant' => true, 'projects' => true]), 'app.profile' => 'trade',
            'app.project_label' => 'Yer', 'app.place_sale' => 'every']); // Çiftlik: her satışta (26.12)
        $this->actingAs(User::factory()->create());
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);
        $this->farm = Project::create(['name' => 'Yer Testi Çiftlik', 'status' => 'active']);
        $this->field = Project::create(['name' => 'Yer Testi Tarla', 'status' => 'active']);
        $this->bakery = Party::create(['name' => 'Yer Testi Fırın']);
    }

    private function product(string $name, array $placesSoldAt): Product
    {
        $p = Product::create(['name' => $name, 'type' => Product::TYPE_PRODUCT, 'default_price' => 35, 'is_active' => true]);
        foreach ($placesSoldAt as $place) {
            $sale = Sale::create(['party_id' => Party::create(['name' => 'Yer Testi Eski Müşteri ' . uniqid()])->id, 'project_id' => $place?->id, 'sale_date' => now()->subDay()]);
            $sale->rebuildFromLines([['product_id' => $p->id, 'quantity' => 10, 'unit_price' => '35,00']]);
        }

        return $p;
    }

    private function propose(Product $p): array
    {
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);

        return AgentProposal::propose(self::PHONE, [['type' => 'record', 'entry' => ['kind' => 'trade_sale', 'party_id' => $this->bakery->id, 'amount' => 0,
            'items' => [['description' => $p->name, 'product_id' => $p->id, 'quantity' => 29, 'unit_price' => null, 'amount' => null]]]]], 'test');
    }

    private function decide(Product $p): array
    {
        return \App\Services\Whatsapp\ProjectChoice::prepare(['kind' => 'trade_sale', 'party_id' => $this->bakery->id,
            'items' => [['product_id' => $p->id, 'description' => $p->name]]], self::PHONE);
    }

    public function test_product_always_sold_from_one_place_is_not_asked(): void
    {
        $milk = $this->product('Yer Testi Süt', [$this->farm, $this->farm]);

        $d = $this->decide($milk);
        $this->assertSame($this->farm->id, $d['project_id']);
        $this->assertTrue($d['project_from_product']);
        $this->assertArrayNotHasKey('project_needed', $d);

        $p = $this->propose($milk);
        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Yer: Yer Testi Çiftlik (yer testi süt hep buradan', $p['card']);
    }

    public function test_product_from_several_places_or_general_or_new_is_asked(): void
    {
        foreach ([
            $this->product('Yer Testi Buğday', [$this->farm, $this->field]),
            $this->product('Yer Testi Saman', [$this->farm, null]),
            $this->product('Yer Testi Yeni', []),
        ] as $product) {
            $d = $this->decide($product);
            $this->assertArrayNotHasKey('project_from_product', $d, $product->name);
            $this->assertTrue(! empty($d['project_needed']) || ! empty($d['project_suggested']), $product->name . ': bugünkü gibi sorulur');
            $this->assertStringNotContainsString('hep buradan', $this->propose($product)['card'] ?? '', $product->name);
        }
    }
}
