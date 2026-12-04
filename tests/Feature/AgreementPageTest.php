<?php

namespace Tests\Feature;

use App\Models\Agreement;
use App\Models\Party;
use App\Models\Product;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\User;
use App\Support\AgreementDesk;
use App\Support\ModuleProfiles;
use App\Support\PartyStatement;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Anlaşma sayfası (kullanıcı kararı 04.12, Muhasebe garaj/apartman kapısı): fiyat yanlış yazılmışsa "gelmiş olanlar da düzeltilsin"
 * (correctPrice) — gelmiş teslimler yeni fiyattan, borç kendiliğinden doğru; "yalnız bundan sonra" (changePrice, zam) aynen.
 */
class AgreementPageTest extends TestCase
{
    use DatabaseTransactions;

    private Party $party;

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('muteahhit', ['agreements' => true])]);
        $this->actingAs(User::factory()->create());
        $this->party = Party::create(['name' => 'Sayfa Testi Kapıcı']);
    }

    private function product(string $name): Product
    {
        return Product::create(['name' => $name, 'type' => Product::TYPE_SERVICE, 'is_active' => true]);
    }

    /** Garaj 40.000 + Apartman 53.333,33 (yanlış) fiyat listesi; 3 teslim, her biri 1+1. */
    private function garage(): Agreement
    {
        $a = AgreementDesk::create($this->party, ['direction' => Agreement::DIRECTION_PURCHASE, 'agreement_date' => '2026-08-25',
            'lines' => [['product_id' => $this->product('Sayfa Testi Garaj Kapısı')->id, 'unit_price' => 40000],
                ['product_id' => $this->product('Sayfa Testi Apartman Kapısı')->id, 'unit_price' => 53333.33]]])->loadForCard();
        foreach (['2026-09-16', '2026-10-30', '2026-10-30'] as $day) {
            AgreementDesk::deliver($this->party, Agreement::DIRECTION_PURCHASE, [
                ['agreement_item_id' => $a->items[0]->id, 'quantity' => 1], ['agreement_item_id' => $a->items[1]->id, 'quantity' => 1],
            ], $day, null);
        }

        return $a->fresh()->loadForCard();
    }

    private function balance(): float
    {
        return round((float) PartyStatement::build($this->party->fresh())['balance'], 2);
    }

    public function test_correcting_a_wrong_price_rewrites_delivered_documents_and_the_balance(): void
    {
        $a = $this->garage();
        $this->assertSame(-279999.99, $this->balance());

        $preview = AgreementDesk::correctPrice($a->items[1], 50000, dryRun: true);
        $this->assertSame(-9999.99, $preview['diff']);
        $this->assertCount(3, $preview['changed']);
        $this->assertSame(-279999.99, $this->balance(), 'önizleme hiçbir şey yazmaz');

        $r = AgreementDesk::correctPrice($a->items[1]->fresh(), 50000);
        $this->assertCount(3, $r['changed']);
        $this->assertSame(-270000.0, $this->balance());
        $this->assertSame([90000.0, 90000.0, 90000.0], Purchase::where('party_id', $this->party->id)->orderBy('id')->pluck('total_amount')->map(fn ($v) => (float) $v)->all());
        $this->assertSame(50000.0, (float) $a->items[1]->fresh()->unit_price);
        $this->assertSame(270000.0, round($a->fresh()->deliveredTotal(), 2), 'anlaşmada gelen de düzeldi');
        $this->assertSame(1, Agreement::find($a->id)->items()->count() - 1, 'yeni kalem açılmadı (zamdan farkı)');
    }

    public function test_page_shows_items_deliveries_payments_and_fixes_price_from_the_row(): void
    {
        $a = $this->garage();
        \App\Models\PartyLedgerEntry::create(['party_id' => $this->party->id, 'type' => 'odeme', 'amount' => 150000, 'entry_date' => '2026-08-27',
            'description' => 'Sayfa testi EFT', 'agreement_id' => $a->id]);
        $page = \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\AgreementPage::class,
            ['record' => $this->party->getRouteKey(), 'agreement' => $a->id]);

        $page->assertOk()
            ->assertSee('Kalemler')->assertSee('Sayfa Testi Apartman Kapısı')->assertSee('Fiyatı düzelt')
            ->assertSee('Gelen mallar (6)')->assertSee('Ödemeler (1)')->assertSee('Sayfa testi EFT')
            ->assertSee('279.999,99');

        $page->callAction('fixAgreementPrice', ['unit_price' => '50.000,00', 'scope' => 'all'], ['item' => $a->items[1]->id]);
        $this->assertSame(-120000.0, $this->balance(), 'kaydedildi (DB\'den): 270.000 alış − 150.000 ödeme');

        $other = Party::create(['name' => 'Sayfa Testi Başkası']);
        $this->get(\App\Filament\Resources\Parties\PartyResource::getUrl('agreement', ['record' => $other, 'agreement' => $a->id]))->assertNotFound();
    }

    /** 04.12 Muhasebe: kapanmış "eski fiyat" kalemi düzeltilince yerine açık kalem yoksa yeniden açılır; varsa kapalı kalır. */
    public function test_correcting_a_closed_old_price_item_reopens_it_when_nothing_replaces_it(): void
    {
        $a = $this->garage();
        $a->items[1]->update(['closed_at' => now()]); // geçmişte kapanmış, yerine kalem yok
        AgreementDesk::correctPrice($a->items[1]->fresh(), 50000);
        $this->assertFalse($a->items[1]->fresh()->isClosed(), 'yeniden açıldı');

        $b = $this->garage();
        AgreementDesk::changePrice($b->items[1], 55000); // zam: eski kapanır, yeni açık kalem açılır
        $old = \App\Models\AgreementItem::where('agreement_id', $b->id)->whereNotNull('closed_at')->sole();
        AgreementDesk::correctPrice($old, 50000);
        $this->assertTrue($old->fresh()->isClosed(), 'açık kalem varken eski kalem kapalı kalır');
    }

    public function test_raise_keeps_delivered_at_old_price_and_returned_document_is_skipped(): void
    {
        $a = $this->garage();
        AgreementDesk::changePrice($a->items[1], 60000); // zam: gelmiş olan eski fiyatta
        $this->assertSame(-279999.99, $this->balance());

        $b = $this->garage();
        $first = Purchase::where('party_id', $this->party->id)->orderByDesc('id')->skip(2)->first();
        $first->processReturn([['product_id' => $b->items[0]->product_id, 'return_qty' => 1, 'unit_price' => 40000]], '2026-11-01');
        $r = AgreementDesk::correctPrice($b->items[1], 50000);
        $this->assertCount(2, $r['changed']);
        $this->assertCount(1, $r['skipped']);
        $this->assertStringContainsString('iadesi var', $r['skipped'][0]);
    }
}
