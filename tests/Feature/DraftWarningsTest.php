<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\Project;
use App\Models\WhatsappPendingExpense;
use App\Services\Whatsapp\DraftWarnings;
use App\Services\Whatsapp\ExpenseExtractor;
use App\Support\ModuleProfiles;
use App\Support\TradeDesk;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/** Faz 4 — çift kayıt ve olağandışı tutar uyarısı (özete ⚠️, engellemez); normal tutarda sessiz. */
class DraftWarningsTest extends TestCase
{
    use DatabaseTransactions;

    private string $day;

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('trade', ['projects' => true]), 'app.profile' => 'trade']);
        $this->day = now()->addYears(4)->toDateString(); // yerel eski veriden uzak
    }

    public function test_duplicate_expense_in_same_category(): void
    {
        $cat = ExpenseCategory::create(['name' => 'Uyarı Testi Kira']);
        Expense::create(['amount' => 12000, 'expense_date' => $this->day, 'expense_category_id' => $cat->id, 'description' => 'Kira', 'payment_status' => 'paid']);

        $w = DraftWarnings::for(['kind' => 'expense', 'amount' => 12000, 'category_id' => $cat->id, 'date' => $this->day]);

        $this->assertStringContainsString('Aynı tutarda kira', $w[0]);
    }

    public function test_duplicate_payment_to_same_party(): void
    {
        $p = Party::create(['name' => 'Uyarı Testi Usta']);
        PartyLedgerEntry::create(['party_id' => $p->id, 'type' => 'odeme', 'amount' => 5000, 'entry_date' => $this->day, 'description' => 'Ödeme']);

        $this->assertNotEmpty(DraftWarnings::for(['kind' => 'payment', 'amount' => 5000, 'party_id' => $p->id, 'date' => $this->day]));
        $this->assertSame([], DraftWarnings::for(['kind' => 'payment', 'amount' => 5500, 'party_id' => $p->id, 'date' => $this->day]), 'farklı tutar');
    }

    /**
     * 03.12: Tok'ta her gün aynı ücretli ekskavatör günü, Yıldız'da aynı karttaki iki ayrı 10.000'lik iş "iki kez olmasın?" diyordu.
     * Satış/alışta yalnız AYNI GÜN ve açıklaması benzeyen kayıt uyarı alır.
     */
    public function test_sale_and_purchase_duplicate_needs_same_day_and_similar_work(): void
    {
        $p = Party::create(['name' => 'Uyarı Testi Ekskavatör']);
        $next = \Illuminate\Support\Carbon::parse($this->day)->addDay()->toDateString();
        PartyLedgerEntry::create(['party_id' => $p->id, 'type' => 'alis', 'amount' => 15000, 'entry_date' => $this->day, 'description' => 'Ekskavatör çalışması 1 gün - Murat Yurt']);
        PartyLedgerEntry::create(['party_id' => $p->id, 'type' => 'satis', 'amount' => 10000, 'entry_date' => $this->day, 'description' => 'EKB Dilek Yıldırım']);
        $purchase = ['kind' => 'purchase', 'amount' => 15000, 'party_id' => $p->id];

        $this->assertSame([], DraftWarnings::for($purchase + ['date' => $next, 'description' => 'Ekskavatör çalışması 1 gün - Murat Yurt']), 'ertesi günün işi');
        $this->assertNotEmpty(DraftWarnings::for($purchase + ['date' => $this->day, 'description' => 'Murat Yurt ekskavatör çalışması']), 'aynı gün aynı iş');
        $this->assertSame([], DraftWarnings::for(['kind' => 'sale', 'amount' => 10000, 'party_id' => $p->id, 'date' => $this->day,
            'description' => 'Taner Emrah Köse EKB']), 'aynı gün farklı iş');
    }

    public function test_unusual_till_amount_extra_zero(): void
    {
        $branch = Project::create(['name' => 'Uyarı Testi Şube', 'status' => 'active']);
        foreach ([21000, 24000, 26000, 22500] as $i => $amt) {
            TradeDesk::saveSale(['mode' => 'cash', 'manual_amount' => (string) $amt, 'project_id' => $branch->id,
                'sale_date' => now()->addYears(4)->subDays($i + 1)->toDateString()]);
        }
        $base = ['kind' => 'trade_sale', 'project_id' => $branch->id, 'party_id' => null, 'party_name' => null, 'date' => $this->day];

        $w = DraftWarnings::for($base + ['amount' => 244830]);
        $this->assertStringContainsString('genelde ~', $w[0]);
        $this->assertStringContainsString('244.830', $w[0]);
        $this->assertSame([], DraftWarnings::for($base + ['amount' => 27440]), 'normal kasa uyarısız');
        $this->assertSame([], DraftWarnings::for($base + ['amount' => 5000]), 'düşük tutar uyarısız (kullanıcı 20.10)');
        $this->assertSame([], DraftWarnings::for($base + ['amount' => 120000]), '~5 kat: uyarısız, yalnız fazladan sıfır');
    }

    public function test_warning_appears_before_footer_in_reply(): void
    {
        config(['services.twilio.verify_signature' => false, 'services.twilio.allowed_phones' => ['0555 888 00 12'],
            'services.anthropic.chat_assistant' => false, 'modules' => ModuleProfiles::resolve('alacak_verecek')]);
        Http::fake();
        $p = Party::create(['name' => 'Uyarı Testi Recep']);
        PartyLedgerEntry::create(['party_id' => $p->id, 'type' => 'odeme', 'amount' => 8000, 'entry_date' => now()->toDateString(), 'description' => 'Ödeme']);
        $m = Mockery::mock(ExpenseExtractor::class);
        $m->shouldReceive('extract')->andReturn(['kind' => 'payment', 'items' => [], 'amount' => 8000, 'paid' => true, 'date' => now()->toDateString(),
            'description' => 'Ödeme', 'party_id' => $p->id, 'party_name' => null, 'project_id' => null, 'project_name' => null,
            'confidence' => 'high', 'question' => null, 'is_new_entry' => true]);
        $this->app->instance(ExpenseExtractor::class, $m);
        WhatsappPendingExpense::where('phone', 'whatsapp:+905558880012')->update(['status' => 'superseded']);

        $reply = html_entity_decode($this->post('/whatsapp/webhook', ['From' => 'whatsapp:+905558880012', 'Body' => 'Recepe 8000 ödedim', 'NumMedia' => 0])
            ->getContent(), ENT_QUOTES | ENT_XML1);

        $this->assertMatchesRegularExpression('/⚠️ Aynı tutarda[^\n]*\n(\n?Kısaca yaz|\n?Kaydedeyim mi|Vazgeçmek için)/u', $reply);
    }

    /** 21.10: aynı tutarlı ikinci çek sayfası (farklı numaralar) "iki kez olmasın?" uyarısı almaz; aynı numara alır. */
    public function test_different_cheque_numbers_are_not_duplicates(): void
    {
        $p = Party::create(['name' => 'Uyarı Testi Seramik']);
        $entry = PartyLedgerEntry::create(['party_id' => $p->id, 'type' => 'odeme', 'amount' => 400000, 'entry_date' => now()->toDateString(),
            'description' => 'Avans — Seramik 4 adet çek — 4 çek: 2023471 · vade 28.02.2027 · 100.000,00 ₺; uzun liste']);
        \App\Models\Check::create(['party_id' => $p->id, 'party_ledger_entry_id' => $entry->id, 'check_number' => '2023471',
            'issue_date' => now(), 'due_date' => '2027-02-28', 'amount' => 100000, 'status' => 'issued']);
        $draft = fn (string $no) => ['kind' => 'payment', 'amount' => 400000, 'party_id' => $p->id, 'date' => now()->toDateString(),
            'checks' => [['number' => $no, 'due_date_text' => '30.06.2027', 'amount' => 400000]]];

        $this->assertSame([], DraftWarnings::for($draft('2023474')));
        $warn = DraftWarnings::for($draft('2023471'));
        $this->assertStringContainsString('Aynı tutarda avans — seramik 4 adet çek', $warn[0] ?? '');
        $this->assertStringNotContainsString('2023471 · vade', $warn[0] ?? '', 'çek listesi uyarıda tekrar edilmez');
    }

    /** 29.10 (firma 7 Düzgün Yıldırım 300.000 iki kez): aynı kişiye aynı tutarda ödeme varken düz "evet" kaydetmez — *yeni* / *aynı*. */
    public function test_plain_yes_does_not_save_duplicate_payment(): void
    {
        [$p, $send] = $this->duplicatePaymentFlow(8000);

        $card = $send('Recepe 8000 ödedim');
        $this->assertStringContainsString('iki kez olmasın', $card);

        $ask = $send('evet');
        $this->assertStringContainsString('*1* Aynı ödeme, tekrar yazma', $ask);
        $this->assertStringContainsString('*2* Ayrı, yeni bir ödeme, yaz', $ask);
        $this->assertSame(1, PartyLedgerEntry::where('party_id', $p->id)->where('type', 'odeme')->count(), 'düz evet kaydetmedi');

        // 09.11 Kaya (Ümit): soru aynen tekrarlanmaz — 2. kez kısa, 3. kez hesabın şu anki hâli.
        $second = $send('evet');
        $this->assertStringContainsString('rakamla cevap', $second, 'ikinci evet de yetmez');
        $this->assertStringNotContainsString('zaten yazılı', $second);
        $third = $send('kaydet');
        $this->assertStringContainsString('📒 Şu an', $third);
        $this->assertStringContainsString('*1* Aynı ödeme', $third);
        $this->assertSame(1, PartyLedgerEntry::where('party_id', $p->id)->where('type', 'odeme')->count(), 'üç onay da kaydetmedi');
        $this->assertStringContainsString('tekrar yazmadım', $send('1'));
        $this->assertSame(1, PartyLedgerEntry::where('party_id', $p->id)->where('type', 'odeme')->count());
        $this->assertSame('cancelled', WhatsappPendingExpense::where('phone', 'whatsapp:+905558880012')->latest('id')->value('status'));
    }

    public function test_new_answer_saves_second_payment(): void
    {
        [$p, $send] = $this->duplicatePaymentFlow(8000);

        $send('Recepe 8000 ödedim');
        $send('evet');
        $this->assertStringContainsString('Kaydedildi', $send('2'));
        $this->assertSame(2, PartyLedgerEntry::where('party_id', $p->id)->where('type', 'odeme')->count());
    }

    /** Eski kelime cevapları da çalışır (*yeni* / *aynı*). */
    public function test_word_answers_still_work(): void
    {
        [$p, $send] = $this->duplicatePaymentFlow(8000);

        $send('Recepe 8000 ödedim');
        $send('evet');
        $this->assertStringContainsString('Kaydedildi', $send('yeni'));
        $this->assertSame(2, PartyLedgerEntry::where('party_id', $p->id)->where('type', 'odeme')->count());
    }

    public function test_different_amount_saves_with_plain_yes(): void
    {
        [$p, $send] = $this->duplicatePaymentFlow(9000);

        $send('Recepe 9000 ödedim');
        $this->assertStringContainsString('Kaydedildi', $send('evet'));
        $this->assertSame(2, PartyLedgerEntry::where('party_id', $p->id)->where('type', 'odeme')->count());
    }

    /** Önceden 8000 ödeme kayıtlı kişi + taslak tutarı $amount; mesaj gönderen yardımcı. */
    private function duplicatePaymentFlow(float $amount): array
    {
        config(['services.twilio.verify_signature' => false, 'services.twilio.allowed_phones' => ['0555 888 00 12'],
            'services.anthropic.chat_assistant' => false, 'modules' => ModuleProfiles::resolve('alacak_verecek')]);
        Http::fake();
        $p = Party::create(['name' => 'Uyarı Testi Recep']);
        PartyLedgerEntry::create(['party_id' => $p->id, 'type' => 'odeme', 'amount' => 8000, 'entry_date' => now()->toDateString(), 'description' => 'Ödeme']);
        $m = Mockery::mock(ExpenseExtractor::class);
        $m->shouldReceive('extract')->andReturn(['kind' => 'payment', 'items' => [], 'amount' => $amount, 'paid' => true, 'date' => now()->toDateString(),
            'description' => 'Ödeme', 'party_id' => $p->id, 'party_name' => null, 'project_id' => null, 'project_name' => null,
            'confidence' => 'high', 'question' => null, 'is_new_entry' => true,
            'work_status' => \App\Services\Whatsapp\Understanding::OLD_DEBT, 'work_status_known' => true, 'party_certain' => true]);
        $this->app->instance(ExpenseExtractor::class, $m);
        WhatsappPendingExpense::where('phone', 'whatsapp:+905558880012')->update(['status' => 'superseded']);

        return [$p, fn (string $body) => html_entity_decode($this->post('/whatsapp/webhook',
            ['From' => 'whatsapp:+905558880012', 'Body' => $body, 'NumMedia' => 0])->getContent(), ENT_QUOTES | ENT_XML1)];
    }
}
