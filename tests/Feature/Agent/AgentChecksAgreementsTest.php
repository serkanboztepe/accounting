<?php

namespace Tests\Feature\Agent;

use App\Models\Agreement;
use App\Models\Check;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\AgentToolbox;
use App\Services\Agent\AgentTurn;
use App\Services\Agent\Ops\AgentProposal;
use App\Services\Agent\Tools\Report;
use App\Support\ModuleProfiles;
use App\Support\PartyStatement;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Çek, anlaşma, teslim, iade, ekstre — ajan yolunda (10.11 "hepsi yeni ajanda olsun"). Kayıt kuralları eski sınıflardan
 * (IssuedChecks, CheckSplit, AgreementDraft, AgreementDeliveryDraft, ReturnDraft); burada ajan önerisiyle uçtan uca doğrulanır.
 */
class AgentChecksAgreementsTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880045';

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('muteahhit', ['smart_assistant' => true, 'agreements' => true]), 'app.profile' => 'muteahhit',
            'app.agreement_direction' => 'purchase']);
        $this->travelTo(now('Europe/Istanbul')->setDate(2026, 11, 10)->setTime(12, 0)->setTimezone(config('app.timezone')));
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);
    }

    private function propose(array ...$ops): array
    {
        return AgentProposal::propose(self::PHONE, $ops, 'test');
    }

    private function save(string $raw, array ...$ops): array
    {
        $p = $this->propose(...$ops);
        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        AgentProposal::markSent($p['proposal_id']);

        return AgentProposal::confirm(self::PHONE, $p['proposal_id'], $raw) + ['card' => $p['card']];
    }

    private function rec(array $e): array
    {
        return ['type' => 'record', 'entry' => $e];
    }

    private function supplier(float $debt = 200000): Party
    {
        $party = Party::create(['name' => 'Çek Testi Demirci']);
        PartyLedgerEntry::create(['party_id' => $party->id, 'type' => 'alis', 'amount' => $debt, 'entry_date' => '2026-11-01', 'description' => 'Demir']);

        return $party;
    }

    /** "Demirci Ali'ye 50 bin çek verdim, vadesi 15 Aralık" — borç bugün düşer, çek vadesiyle kaydedilir; soru yok. */
    public function test_payment_by_check_lowers_the_debt_now_and_stores_the_check(): void
    {
        $party = $this->supplier();
        $r = $this->save('evet', $this->rec(['kind' => 'payment', 'party_id' => $party->id, 'amount' => 50000,
            'checks' => [['number' => null, 'due_date_text' => '15.12.2026', 'amount' => 50000]]]));

        $this->assertTrue($r['ok'], ($r['reason'] ?? '') . $r['card']);
        $this->assertStringContainsString('borcun 200.000,00 → *150.000,00 ₺*', $r['card']);
        $this->assertStringContainsString('15.12.2026', $r['card']);
        $this->assertStringContainsString('çek', mb_strtolower($r['card']));
        $check = Check::where('party_id', $party->id)->sole();
        $this->assertSame(['issued', '2026-12-15', 50000.0], [$check->status, $check->due_date->toDateString(), (float) $check->amount]);
        $this->assertSame('check', PartyLedgerEntry::where('party_id', $party->id)->where('type', 'odeme')->value('payment_type'));
        $this->assertEqualsWithDelta(-150000, (float) PartyStatement::build($party)['balance'], 0.01);
    }

    public function test_check_plan_is_split_by_the_system_and_a_mismatch_is_an_issue(): void
    {
        $party = $this->supplier(300000);
        // Kural: 3 çek, aylık, Aralık'tan — bölmeyi kod yapar.
        $r = $this->save('evet', $this->rec(['kind' => 'payment', 'party_id' => $party->id, 'amount' => 90000,
            'check_plan' => ['count' => 3, 'first_month' => '2026-12', 'due_day' => 15, 'each_amount' => 30000]]));
        $this->assertTrue($r['ok'], ($r['reason'] ?? '') . $r['card']);
        $this->assertEquals([30000.0, 30000.0, 30000.0], Check::where('party_id', $party->id)->orderBy('due_date')->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->assertSame(['2026-12-15', '2027-01-15', '2027-02-15'], Check::where('party_id', $party->id)->orderBy('due_date')->get()->map(fn ($c) => $c->due_date->toDateString())->all());

        // Çeklerin toplamı ödemeyle tutmuyor → kart yok, bulgu.
        $p = $this->propose($this->rec(['kind' => 'payment', 'party_id' => $party->id, 'amount' => 100000, 'allow_duplicate' => true,
            'checks' => [['due_date_text' => '15.03.2027', 'amount' => 40000], ['due_date_text' => '15.04.2027', 'amount' => 40000]]]));
        $this->assertFalse($p['ok']);
        $this->assertStringContainsString('80.000,00', $p['issues'][0]);
    }

    /** "Çek ödendi": yeni ödeme yazılmaz, çek işaretlenir, bakiye değişmez. */
    public function test_check_cleared_marks_the_check_without_a_new_payment(): void
    {
        $party = $this->supplier();
        $this->save('evet', $this->rec(['kind' => 'payment', 'party_id' => $party->id, 'amount' => 50000,
            'checks' => [['due_date_text' => '12.11.2026', 'amount' => 50000]]]));
        $check = Check::where('party_id', $party->id)->sole();
        $rows = PartyLedgerEntry::where('party_id', $party->id)->count();

        $open = Report::run(['kind' => 'open_checks']);
        $this->assertContains($check->id, array_column($open['liste'], 'id'));

        $r = $this->save('evet', ['type' => 'check_cleared', 'check_ids' => [$check->id]]);
        $this->assertTrue($r['ok'], ($r['reason'] ?? '') . $r['card']);
        $this->assertStringContainsString('ödendi', $r['card']);
        $this->assertStringContainsString('Çek Testi Demirci', $r['card']);
        $this->assertSame('paid', $check->fresh()->status);
        $this->assertSame($rows, PartyLedgerEntry::where('party_id', $party->id)->count(), 'yeni para kaydı yok');
        $this->assertEqualsWithDelta(-150000, (float) PartyStatement::build($party)['balance'], 0.01);

        $this->assertStringContainsString('zaten işaretlenmiş', $this->propose(['type' => 'check_cleared', 'check_ids' => [$check->id]])['issues'][0]);
        $this->assertStringContainsString('boş', $this->propose(['type' => 'check_cleared', 'check_ids' => []])['issues'][0]);
    }

    /** "Kuşak Beton'la 500 m³ betonu 3.800'den anlaştık" → anlaşma (borç değil); "40 m³ döktü" → teslim, borç doğar. */
    public function test_agreement_then_delivery(): void
    {
        $party = Party::create(['name' => 'Anlaşma Testi Beton']);

        $this->assertStringContainsStringIgnoringCase('fiyat', $this->propose($this->rec(['kind' => 'agreement', 'party_id' => $party->id, 'amount' => 0,
            'agreement_items' => [['description' => 'Beton', 'quantity' => 500, 'unit' => 'm³']]]))['issues'][0]);

        $r = $this->save('evet', $this->rec(['kind' => 'agreement', 'party_id' => $party->id, 'amount' => 1900000, 'no_project' => true, 'has_payments' => false,
            'agreement_items' => [['description' => 'Beton', 'quantity' => 500, 'unit' => 'm³', 'unit_price' => 3800, 'amount' => 1900000]]]));
        $this->assertTrue($r['ok'], ($r['reason'] ?? '') . $r['card']);
        $this->assertStringContainsString('1.900.000,00', $r['card']);
        $agreement = Agreement::where('party_id', $party->id)->sole();
        $this->assertSame(Agreement::DIRECTION_PURCHASE, $agreement->direction);
        $this->assertEqualsWithDelta(0, (float) PartyStatement::build($party)['balance'], 0.01, 'anlaşma tek başına borç doğurmaz');

        $item = $agreement->items()->first();
        $r = $this->save('evet', $this->rec(['kind' => 'agreement_delivery', 'party_id' => $party->id, 'amount' => 0, 'no_project' => true,
            'delivery_lines' => [['agreement_item_id' => $item->id, 'quantity' => 40, 'description' => 'beton']]]));
        $this->assertTrue($r['ok'], ($r['reason'] ?? '') . $r['card']);
        $this->assertStringContainsString('152.000,00', $r['card']);
        $this->assertEqualsWithDelta(-152000, (float) PartyStatement::build($party)['balance'], 0.01, '40 × 3.800');
    }

    /** Açık anlaşması olan kişiye para: hangi anlaşmaya sayılacağı sorulur; seçilince ona bağlanır, proje anlaşmadan gelir. */
    public function test_payment_to_a_party_with_an_agreement_asks_which_one(): void
    {
        $party = Party::create(['name' => 'Anlaşmalı Ödeme Testi']);
        $project = \App\Models\Project::create(['name' => 'Anlaşmalı Şantiye', 'status' => 'active']);
        $agreement = Agreement::create(['party_id' => $party->id, 'direction' => 'purchase', 'project_id' => $project->id, 'title' => 'Tesisat', 'agreement_date' => '2026-11-01', 'status' => 'open']);
        $product = \App\Models\Product::firstOrCreate(['name' => 'Anlaşmalı Tesisat'], ['type' => \App\Models\Product::TYPE_SERVICE, 'is_active' => true]);
        $agreement->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100000, 'amount' => 100000, 'is_lump' => true, 'sort' => 0]);

        $p = $this->propose($this->rec(['kind' => 'payment', 'party_id' => $party->id, 'amount' => 20000]));
        $this->assertFalse($p['ok']);
        $this->assertStringContainsString('agreement_id ' . $agreement->id, $p['issues'][0]);
        $this->assertStringContainsString('no_agreement', $p['issues'][0]);

        $r = $this->save('evet', $this->rec(['kind' => 'payment', 'party_id' => $party->id, 'amount' => 20000, 'agreement_id' => $agreement->id, 'purpose' => 'advance']));
        $this->assertTrue($r['ok'], ($r['reason'] ?? '') . $r['card']);
        $this->assertStringContainsString('anlaşma: Tesisat', $r['card']);
        $this->assertStringNotContainsString('avans', $r['card']);
        $row = PartyLedgerEntry::where('party_id', $party->id)->where('type', 'odeme')->sole();
        $this->assertSame([$agreement->id, $project->id], [$row->agreement_id, $row->project_id]);
    }

    /** Toplu ödeme (08.12, panelle aynı): borçlu 2+ anlaşma, anlaşma söylenmedi → sorulmaz, en eski borçtan; tam eşit tutar → o anlaşma. */
    public function test_payment_without_agreement_spreads_oldest_first_or_picks_exact_match(): void
    {
        $party = Party::create(['name' => 'Toplu Ödeme Testi Yapı']);
        $make = function (string $title, float $price, string $date) use ($party): Agreement {
            $product = \App\Models\Product::create(['name' => 'Toplu ' . $title, 'type' => \App\Models\Product::TYPE_SERVICE, 'is_active' => true]);
            $a = \App\Support\AgreementDesk::create($party, ['direction' => 'purchase', 'agreement_date' => $date, 'title' => $title,
                'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => $price]]])->loadForCard();
            \App\Support\AgreementDesk::deliver($party, 'purchase', [['agreement_item_id' => $a->items[0]->id, 'quantity' => 1]], '2026-11-09');

            return $a;
        };
        $kapi = $make('Kapı', 80000, '2026-10-01');
        $mermer = $make('Mermer', 120000, '2026-10-15');

        $p = $this->propose($this->rec(['kind' => 'payment', 'party_id' => $party->id, 'amount' => 120000]));
        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('anlaşma: Mermer', $p['card'], 'tutar Mermer\'in kalanına eşit');

        $r = $this->save('evet', $this->rec(['kind' => 'payment', 'party_id' => $party->id, 'amount' => 150000]));
        $this->assertTrue($r['ok'], ($r['reason'] ?? '') . $r['card']);
        $this->assertStringContainsString('toplu (en eski borçtan): Kapı: 80.000 kapanır ✅ · Mermer: 70.000 düşer, 50.000 kalır', $r['card']);
        $this->assertStringNotContainsStringIgnoringCase('avans', $r['card']);
        $row = PartyLedgerEntry::where('party_id', $party->id)->where('type', 'odeme')->sole();
        $this->assertTrue($row->spread);
        $this->assertNull($row->agreement_id);
        $this->assertEqualsWithDelta(0, \App\Support\AgreementBalances::balance($kapi->fresh()), 0.01);
        $this->assertEqualsWithDelta(50000, \App\Support\AgreementBalances::balance($mermer->fresh()), 0.01);
    }

    /** Satılan iş/mal geri geldi: asıl satış durur, yanına iade yazılır. */
    public function test_return_adds_a_return_row_next_to_the_original_sale(): void
    {
        $party = Party::create(['name' => 'İade Testi Müşteri']);
        PartyLedgerEntry::create(['party_id' => $party->id, 'type' => 'satis', 'amount' => 9000, 'entry_date' => '2026-11-05', 'description' => 'Yem satışı']);

        $r = $this->save('evet', ['type' => 'return', 'party' => 'İade Testi Müşteri', 'text' => 'yem', 'side' => 'sale', 'amount' => 3000]);
        $this->assertTrue($r['ok'], ($r['reason'] ?? '') . $r['card']);
        $this->assertStringContainsString('3.000,00', $r['card']);
        $this->assertSame(['satis', 'satis_iade'], PartyLedgerEntry::where('party_id', $party->id)->orderBy('id')->pluck('type')->all());
        $this->assertEqualsWithDelta(6000, (float) PartyStatement::build($party)['balance'], 0.01);

        $this->assertNotSame('', $this->propose(['type' => 'return', 'party' => 'Olmayan Kişi Xyz', 'side' => 'sale'])['issues'][0]);
    }

    public function test_statement_goes_out_as_a_pdf_link_with_the_balance_written_by_the_system(): void
    {
        $party = $this->supplier(80281.24);
        $toolbox = new AgentToolbox(self::PHONE, 'demirci ekstre');
        $this->assertTrue($toolbox->run('send_statement', ['party_id' => $party->id])['gönderildi']);
        $this->assertTrue($toolbox->finished());

        [$text, $url] = AgentTurn::replies('Buyur ekstre, borcun 99.999 ₺', $toolbox->outcome)[0];
        $this->assertSame("📄 Çek Testi Demirci — Hesap Dökümü\nÇek Testi Demirci: borcun 80.281,24 ₺", $text);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('.pdf', $url);
        $this->assertArrayHasKey('hata', (new AgentToolbox(self::PHONE, 'x'))->run('send_statement', ['party_id' => 999999999]));
    }

    /**
     * 21.11 Seramik Park (firma 2): fişte "ödeme 2. aydan 12. aya" vardı; ajan sonraki önerilerde has_payments'ı ve birimleri düşürdü →
     * kart "Ödeme: yok" çıktı, 5 ürün kartı birimsiz açıldı, 2027 vadeli çekler ekstrede "Peşinat" göründü, not 90 harfte kesildi.
     */
    public function test_seramik_park_agreement_asks_payments_and_units_and_labels_future_checks(): void
    {
        $party = Party::create(['name' => 'Anlaşma Testi Seramik']);
        $unit = \App\Models\Unit::firstOrCreate(['code' => 'adet-test-sp'], ['name' => 'adet']);
        $old = \App\Models\Product::create(['name' => 'Klozet Testi SP', 'type' => 'service', 'unit_id' => $unit->id, 'is_active' => true]);
        $note = 'Nakliye ve KDV dahil. Ödeme 2. aydan 12. aya. Fişteki 1.425.384 toplamı çizilmiş, elle 1.187.820 TL yazılmış.';
        $items = [['description' => 'Core Mat Testi SP', 'quantity' => 1502, 'unit_price' => 565, 'amount' => 848630],
            ['description' => 'Klozet Testi SP', 'quantity' => 9, 'unit_price' => 7900, 'amount' => 71100]];
        $base = ['kind' => 'agreement', 'party_id' => $party->id, 'amount' => 0, 'date' => '2026-10-16', 'no_project' => true, 'agreement_notes' => $note];

        // 1) Ödeme bilgisi verilmedi → kart yok, ajan has_payments'ı söylemek zorunda.
        $p = $this->propose($this->rec($base + ['agreement_items' => $items]));
        $this->assertFalse($p['ok']);
        $this->assertStringContainsString('has_payments', implode(' ', $p['issues']));

        // 2) has_payments=true ama tutar yok → eski "ödeme var ama tutarını çıkaramadım" sorusu.
        $p = $this->propose($this->rec($base + ['agreement_items' => $items, 'has_payments' => true]));
        $this->assertFalse($p['ok']);
        $this->assertStringContainsString('ödeme var', implode(' ', $p['issues']));

        // 3) Çek planı: bölme sorusunda "kendim yazacağım" seçeneği de var.
        $plan = ['count' => 11, 'first_month' => '2027-02'];
        $p = $this->propose($this->rec($base + ['agreement_items' => $items, 'has_payments' => true, 'check_plan' => $plan]));
        $this->assertFalse($p['ok']);
        $this->assertStringContainsString('kendim yazacağım', implode(' ', $p['issues']));

        // 4) Yeni kartın birimi yok → birim istenir; kayıtlı kartın birimi (adet) kendiliğinden gelir.
        $plan['each_amount'] = 80000;
        $p = $this->propose($this->rec($base + ['agreement_items' => $items, 'has_payments' => true, 'check_plan' => $plan]));
        $this->assertFalse($p['ok']);
        $issues = implode(' ', $p['issues']);
        $this->assertStringContainsString('Birim yok: Core Mat Testi SP', $issues);
        $this->assertStringNotContainsString('Klozet Testi SP', $issues);

        // 5) Birim verildi → kart: birim + "(yeni)" + tam not; kayıtta birimli kart, çekler "Çek (vade …)".
        $items[0]['unit'] = 'm²';
        $r = $this->save('evet', $this->rec($base + ['agreement_items' => $items, 'has_payments' => true, 'check_plan' => $plan]));
        $this->assertTrue($r['ok'], ($r['reason'] ?? '') . $r['card']);
        $this->assertStringContainsString('Core Mat Testi SP (yeni) 1.502 m²', $r['card']);
        $this->assertStringContainsString('Klozet Testi SP 9 adet', $r['card']);
        $this->assertStringNotContainsString('Klozet Testi SP (yeni)', $r['card']);
        $this->assertStringContainsString('elle 1.187.820 TL yazılmış.', $r['card']);

        $agreement = Agreement::where('party_id', $party->id)->sole();
        $this->assertSame('m²', $agreement->items()->orderBy('sort')->first()->product->unit?->name);
        $this->assertSame($old->id, $agreement->items()->orderBy('sort')->get()[1]->product_id, 'aynı adlı eski kart kullanılır');
        $checks = Check::where('party_id', $party->id)->orderBy('due_date')->get();
        $this->assertCount(11, $checks);
        $this->assertSame('2027-02-28', $checks->first()->due_date->toDateString());
        $this->assertStringStartsWith('Çek (vade 28.02.2027) — ', PartyLedgerEntry::whereKey($checks->first()->party_ledger_entry_id)->value('description'));
    }
}
