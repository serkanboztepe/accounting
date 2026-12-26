<?php

namespace Tests\Feature;

use App\Models\PartyLedgerEntry;
use App\Models\WhatsappMessage;
use App\Services\Whatsapp\ChatAssistant;
use App\Services\Whatsapp\ExpenseExtractor;
use App\Services\Whatsapp\WorkChoice;
use App\Support\ModuleProfiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Sohbet asistanı (firma bazında "Akıllı WhatsApp asistanı" modülü): varsayılan kapalı; açıkken
 * taslak/onay yine kontrolcüde, AI onayı mesajda onay kelimesi yoksa kayda dönüşmez. AI mock'lanır.
 */
class WhatsappChatAssistantTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905557771234';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.twilio.verify_signature' => false,
            'services.twilio.allowed_phones' => ['0555 777 12 34'],
            'services.anthropic.chat_assistant' => false,
            'modules.expenses' => true,
            'modules.cari_supplier' => true,
            'modules.projects' => false,
            'modules.smart_assistant' => true,
        ]);
        Http::fake();
        WhatsappMessage::create(['phone' => '905557771234', 'direction' => 'in', 'body' => 'önceki']);
    }

    private function sale(float $amount, string $party, ?string $next = null): array
    {
        return [
            'kind' => ExpenseExtractor::KIND_SALE, 'items' => [], 'totals_side' => null, 'date_from' => null, 'date_to' => null,
            'payment_type' => null, 'amount' => $amount, 'date' => now()->format('Y-m-d'), 'due_date' => null,
            'description' => 'İş', 'project_id' => null, 'project_name' => null, 'party_id' => null, 'party_name' => $party,
            'category_id' => null, 'category_name' => null, 'paid' => null, 'confidence' => 'high', 'question' => null,
            'is_new_entry' => true, 'debt_side' => null, 'reply' => null, 'payment_purpose' => null, 'settles_expense_id' => null,
            'next_items' => $next,
        ];
    }

    private function chat(array ...$results): void
    {
        $mock = Mockery::mock(ChatAssistant::class);
        $mock->shouldReceive('respond')->andReturn(...$results);
        $this->app->instance(ChatAssistant::class, $mock);
    }

    private function send(string $body): string
    {
        return html_entity_decode($this->post('/whatsapp/webhook', ['From' => self::PHONE, 'Body' => $body, 'NumMedia' => 0])
            ->assertOk()->getContent(), ENT_QUOTES | ENT_XML1);
    }

    public function test_module_is_off_by_default_in_every_profile(): void
    {
        foreach ([null, 'mimar', 'muteahhit', 'trade', 'alacak_verecek'] as $profile) {
            $this->assertFalse(ModuleProfiles::resolve($profile)['smart_assistant'], (string) $profile);
        }
        $this->assertTrue(ModuleProfiles::resolve('mimar', ['smart_assistant' => true])['smart_assistant']);
    }

    public function test_module_off_uses_old_extractor_and_never_calls_chat(): void
    {
        config(['modules.smart_assistant' => false]);
        $chat = Mockery::mock(ChatAssistant::class);
        $chat->shouldNotReceive('respond');
        $this->app->instance(ChatAssistant::class, $chat);
        $extractor = Mockery::mock(ExpenseExtractor::class);
        $extractor->shouldReceive('extract')->once()->andReturn($this->sale(30000, 'Eski Yol Ali'));
        $this->app->instance(ExpenseExtractor::class, $extractor);

        $reply = $this->send("Ali'ye 30 bin iş yaptım");

        $this->assertStringContainsString('Onaylamak için *evet*', $reply);
    }

    public function test_chat_entry_shows_summary_and_plain_evet_saves(): void
    {
        $this->chat(['type' => 'entry', 'data' => $this->sale(30000, 'Sohbet Ali'), 'text' => '']);

        $reply = $this->send("Ali'ye 30 bin iş yaptım");
        $this->assertStringContainsString('Kaydedeyim mi?', $reply);
        $this->assertSame(0, PartyLedgerEntry::whereHas('party', fn ($q) => $q->where('name', 'Sohbet Ali'))->count());

        $this->assertStringContainsString('Kaydedildi', $this->send('Evet'));
        $this->assertSame(1, PartyLedgerEntry::whereHas('party', fn ($q) => $q->where('name', 'Sohbet Ali'))->count());
    }

    public function test_ai_confirm_without_assent_word_does_not_save(): void
    {
        // Gerçekte ChatAssistant "Sılajcı yusuf" için confirm yerine ask_confirm döner (hasAssent).
        $this->chat(
            ['type' => 'entry', 'data' => $this->sale(67000, 'Onaysız Yusuf'), 'text' => ''],
            ['type' => 'ask_confirm'],
        );
        $this->send('Yusuf 67000');

        $reply = $this->send('Sılajcı yusuf');

        $this->assertStringContainsString('Kaydedeyim mi?', $reply);
        $this->assertSame(0, PartyLedgerEntry::whereHas('party', fn ($q) => $q->where('name', 'Onaysız Yusuf'))->count());
    }

    /** Erkan, Doktor (13 Ekim): tutar sorulunca taslak açılır; "Tamam" → neyin eksik olduğu söylenir, kayıt kaybolmaz. */
    public function test_missing_amount_question_keeps_draft_and_tamam_says_what_is_missing(): void
    {
        $draft = ['amount' => 0, 'description' => '10 kg peynir, 2 kavurma, mumbar',
            'question' => 'Toplam ne kadar tuttu?'] + $this->sale(0, 'Doktor Test');
        $this->chat(
            ['type' => 'entry', 'data' => $draft, 'text' => ''],
            ['type' => 'entry', 'data' => ['amount' => 8500, 'question' => null, 'is_new_entry' => false] + $draft, 'text' => ''],
        );

        $this->assertStringContainsString('Toplam ne kadar tuttu?', $this->send('Doktora 10 kilo peynir 2 kavurma mumbar verdim veresiye'));
        $this->assertStringContainsString('Satış — Doktor Test, 10 kg peynir, 2 kavurma, mumbar: tutar olmadan kaydedemiyorum', $this->send('Tamam'));
        $this->assertSame(0, PartyLedgerEntry::whereHas('party', fn ($q) => $q->where('name', 'Doktor Test'))->count());

        $this->assertStringContainsString('Kaydedeyim mi?', $this->send('8500 lira'));
        $this->send('evet');
        $this->assertSame(1, PartyLedgerEntry::whereHas('party', fn ($q) => $q->where('name', 'Doktor Test'))->count());
    }

    /** Oktay 20.10: kart "doğru mu?" (olağandışı tutar) diye sordu, iki kez "Dogru" yazdı — kart yeniden soruldu, kayıt olmadı. */
    public function test_dogru_answers_card_warning_and_saves(): void
    {
        $party = \App\Models\Party::create(['name' => 'Doğru Testi Ali']);
        foreach ([1000, 1200, 900] as $i => $amt) {
            PartyLedgerEntry::create(['party_id' => $party->id, 'type' => PartyLedgerEntry::TYPE_SALE, 'amount' => $amt,
                'entry_date' => now()->subDays($i + 10)->toDateString(), 'description' => 'Eski satış']);
        }
        $this->chat(
            ['type' => 'entry', 'data' => ['party_id' => $party->id, 'party_name' => null] + $this->sale(100000, 'Doğru Testi Ali'), 'text' => ''],
            ['type' => 'ask_confirm'],
        );

        $this->assertStringContainsString('doğru mu?', $this->send('Ali 100000 satış'));
        $this->send('Dogru');

        $this->assertSame(4, PartyLedgerEntry::where('party_id', $party->id)->count());
    }

    /** Uyarı yokken "doğru" tek başına onay sayılmaz — eski davranış ("Kaydedeyim mi?"). */
    public function test_dogru_without_card_warning_still_asks(): void
    {
        $this->chat(
            ['type' => 'entry', 'data' => $this->sale(5000, 'Uyarısız Veli'), 'text' => ''],
            ['type' => 'ask_confirm'],
        );
        $this->send('Veli 5000');

        $this->assertStringContainsString('Kaydedeyim mi?', $this->send('doğru'));
        $this->assertSame(0, $this->ledgerCount('Uyarısız Veli'));
    }

    /** Kullanıcı kuralı 20.10: yalnız ad → cari varsa bakiye, yoksa "ne yapmamı istersin?". */
    public function test_name_only_shows_balance_or_asks_when_no_party(): void
    {
        $party = \App\Models\Party::create(['name' => 'Ad Testi Özkan']);
        $query = fn (string $name, ?int $id) => ['type' => 'entry', 'data' => ['kind' => ExpenseExtractor::KIND_BALANCE_QUERY, 'amount' => 0,
            'party_id' => $id, 'party_name' => $id ? null : $name, 'is_new_entry' => true] + $this->sale(0, $name), 'text' => ''];
        $this->chat($query('Ad Testi Özkan', $party->id), $query('Ad Testi Yok', null), $query('AD TESTİ ÖZKAN', null));

        $this->assertStringContainsString('📊 Ad Testi Özkan', $this->send('Ad testi özkan cari'));
        $this->assertStringContainsString('"Ad Testi Yok" adında birini bulamadım. Ne yapmamı istersin?', $this->send('Ad testi yok cari'));
        // AI kimliği vermeyip yalnız adı yazdı (Yakup taş durum) → adı birebir tutan cari bulunur
        $this->assertStringContainsString('📊 Ad Testi Özkan', $this->send('ad testi özkan durum'));
    }

    /** Firma 7, 20.10: az önce açılan "Asansörcü"ye 1 milyon avans → "500.000 iş yaptı" AI yalnız adı verdi → avans görülmedi. */
    public function test_purchase_by_name_only_sees_advance_of_same_party(): void
    {
        $party = \App\Models\Party::create(['name' => 'Asansörcü Test']);
        PartyLedgerEntry::create(['party_id' => $party->id, 'type' => PartyLedgerEntry::TYPE_PAYMENT, 'amount' => 1000000,
            'entry_date' => now()->toDateString(), 'description' => 'Avans — Asansörcüye ödeme']);
        $this->chat(['type' => 'entry', 'data' => ['kind' => ExpenseExtractor::KIND_PURCHASE, 'party_id' => null, 'party_name' => 'asansörcü test',
            'paid' => true, 'description' => 'Asansör işi'] + $this->sale(500000, 'asansörcü test'), 'text' => '']);

        $reply = $this->send('500.000 tl lik iş yaptı');

        $this->assertStringContainsString('500.000,00 ₺ · önceki ödemeden düşüldü', $reply);
        $this->assertStringNotContainsString('yeni para', $reply);
        $this->assertStringNotContainsString('avans', mb_strtolower($reply));
    }

    /** Kontrol sorusunun cevabı ("Avanstan düşecek") onay sanılınca aynı soru kartla tekrar geliyordu — artık kart gelir. */
    public function test_cross_question_answer_shows_card_not_same_question(): void
    {
        $q = 'Önceden yaptığınız ödemeden mi düşülsün, yoksa ayrıca ödeme mi yaptınız?';
        $draft = $this->sale(500000, 'Döngü Testi');
        \App\Models\WhatsappPendingExpense::create(['phone' => self::PHONE, 'status' => 'awaiting_confirmation', 'summary' => '❓ ' . $q,
            'extracted' => ['cross_question' => $q, 'question' => $q, 'cross_asked' => ['x']] + $draft]);
        $this->chat(['type' => 'ask_confirm']);

        $reply = $this->send('Avanstan düşecek');

        $this->assertStringNotContainsString($q, $reply);
        $this->assertStringContainsString('Döngü Testi', $reply);
        $this->assertSame(0, $this->ledgerCount('Döngü Testi'));
    }

    /** Kullanıcı 20.10 "cevaplar çok uzun": kart kısa — bugünün tarihi, "yeni para", uzun kapanış ve 4 satırlık menü yok. */
    public function test_card_is_short(): void
    {
        config(['app.place_ask' => ['sale' => true, 'purchase' => true, 'expense' => true]]); // 26.12: alışta yer sorusu hub ayarı — soran firma
        config(['modules.projects' => true, 'app.profile' => 'muteahhit']);
        \App\Models\Project::create(['name' => 'Kısa Kart Fatih', 'status' => 'active']);
        \App\Models\Project::create(['name' => 'Kısa Kart Atatürk', 'status' => 'active']);
        $party = \App\Models\Party::create(['name' => 'Kısa Kart Seramik']);
        PartyLedgerEntry::create(['party_id' => $party->id, 'type' => PartyLedgerEntry::TYPE_PAYMENT, 'amount' => 2500000,
            'entry_date' => now()->toDateString(), 'description' => 'Avans — fayans']);
        $this->chat(['type' => 'entry', 'data' => ['kind' => ExpenseExtractor::KIND_PURCHASE, 'party_id' => $party->id, 'party_name' => null,
            'paid' => true, 'description' => '200 m² fayans (600 TL/m²)', 'date' => now('Europe/Istanbul')->toDateString(),
            'meaning' => "Kısa Kart Seramik'ten 200 m² fayans geldi, m²'si 600 TL"] + $this->sale(120000, 'x'), 'text' => ''], ['type' => 'ask_confirm']);

        $card = $this->send('Seramik parktan 200 m2 fayans geldi');

        $this->assertStringContainsString('120.000,00 ₺ — 200 m² fayans (600 TL/m²) · önceki ödemeden düşüldü', $card);
        $this->assertMatchesRegularExpression('/🏗 Hangi proje\? \*1\* .+ · \*0\* Genel/u', $card);
        // Menü sorudur: numara seçince kayıt — ayrıca "Kaydedeyim mi?" yok; anlam cümlesi (🗣) yok.
        foreach (['Kaydedeyim mi?', '🗣', 'Tarih:', 'yeni para', 'Açıklama:', 'düzeltmeyi yazman yeterli', 'avans'] as $no) {
            $this->assertStringNotContainsString($no, $card, $no);
        }
        $this->assertLessThanOrEqual(6, substr_count(trim($card), "\n") + 1, $card);

        // Onay anlaşılmadı → kartın tamamı değil tek satır
        $again = $this->send('hmm');
        $this->assertStringContainsString('⏳ Alış — Kısa Kart Seramik 120.000,00 ₺', $again);
        $this->assertStringNotContainsString('Hangi proje', $again);
    }

    /** Müteahhitte proje maliyeti tek hesap: gider + cari alış, dönem yoksa baştan bugüne (firma 7, 20.10 iki farklı cevap). */
    public function test_project_cost_answer_matches_report(): void
    {
        config(['app.profile' => 'muteahhit', 'modules.projects' => true]);
        $project = \App\Models\Project::create(['name' => 'Maliyet Cevabı Fatih', 'status' => 'active']);
        $party = \App\Models\Party::create(['name' => 'Maliyet Cevabı Usta']);
        \App\Models\Expense::create(['amount' => 8000000, 'expense_date' => now()->subMonths(2), 'project_id' => $project->id,
            'description' => 'Arsa', 'payment_status' => 'paid']);
        PartyLedgerEntry::create(['party_id' => $party->id, 'project_id' => $project->id, 'type' => PartyLedgerEntry::TYPE_PURCHASE,
            'amount' => 800000, 'entry_date' => now()->toDateString(), 'description' => 'İş']);

        $text = \App\Support\ExpenseSummary::text(null, null, $project->id);

        $this->assertStringContainsString('Maliyet Cevabı Fatih maliyeti (şu ana kadar): 8.800.000,00 ₺', $text);
        $this->assertStringContainsString('Alışlar (iş / malzeme): 800.000,00 ₺', $text);
        $this->assertStringNotContainsString('gidere dahil değil', $text);

        // Projesiz soru: firma toplamı (şu ana kadar) + proje dökümü; dönem söylenince yalnız o dönem
        $firm = \App\Support\ExpenseSummary::text(null, null);
        $this->assertStringContainsString('Toplam maliyet (şu ana kadar):', $firm);
        $this->assertStringContainsString('• Maliyet Cevabı Fatih: 8.800.000,00 ₺', $firm);
        $month = \App\Support\ExpenseSummary::text(now()->startOfMonth()->toDateString(), now()->toDateString(), $project->id);
        $this->assertStringContainsString('800.000,00 ₺', $month);
        $this->assertStringNotContainsString('8.800.000', $month);
    }

    /** Önerilen proje "başkaysa" listesinde tekrar yazılmaz (firma 7, 20.10 23:33: "Deneme Fatih (son) — başkaysa: *1* Deneme Fatih …"). */
    public function test_suggested_project_is_not_repeated(): void
    {
        config(['app.place_ask' => ['sale' => true, 'purchase' => true, 'expense' => true]]); // 26.12: alışta yer sorusu hub ayarı — soran firma
        config(['modules.projects' => true, 'app.profile' => 'muteahhit']);
        $a = \App\Models\Project::create(['name' => 'Öneri Testi Fatih', 'status' => 'active']);
        \App\Models\Project::create(['name' => 'Öneri Testi Atatürk', 'status' => 'active']);

        $line = implode("\n", \App\Services\Whatsapp\ProjectChoice::lines(['kind' => ExpenseExtractor::KIND_PURCHASE,
            'project_suggested' => true, 'project_id' => $a->id]));

        $this->assertStringContainsString('🏗 Hangi proje?', $line);
        $this->assertStringContainsString('Öneri Testi Fatih (son)', $line);
        $this->assertSame(1, substr_count($line, 'Öneri Testi Fatih'));
        $this->assertStringContainsString('Öneri Testi Atatürk', $line);
    }

    /** Hızlı kayıt (kullanıcı 20.10 "pratik tak tak"): soru yoksa beklemeden kaydeder; soru / proje menüsü / uyarı varsa beklerr. */
    public function test_fast_save_saves_when_nothing_to_ask(): void
    {
        config(['modules.fast_save' => true]);
        $this->chat(['type' => 'entry', 'data' => $this->sale(7000, 'Hızlı Kayıt Ali'), 'text' => '']);

        $reply = $this->send('Ali 7000');

        $this->assertStringContainsString('✅ *Kaydedildi*', $reply);
        $this->assertStringContainsString('Hızlı Kayıt Ali', $reply);
        $this->assertStringContainsString('Yanlışsa düzeltmeyi yaz ya da *geri al*', $reply);
        $this->assertStringNotContainsString('Kaydedeyim mi?', $reply);
        $this->assertSame(1, $this->ledgerCount('Hızlı Kayıt Ali'));
    }

    public function test_fast_save_off_or_question_waits(): void
    {
        $this->chat(['type' => 'entry', 'data' => $this->sale(7000, 'Hızlı Kapalı Ali'), 'text' => '']);
        $this->assertStringContainsString('Kaydedeyim mi?', $this->send('Ali 7000'), 'modül kapalı → eskisi gibi');
        $this->assertSame(0, $this->ledgerCount('Hızlı Kapalı Ali'));

        config(['modules.fast_save' => true]);
        $this->chat(['type' => 'entry', 'data' => ['question' => 'Peynir mi, kaşar mı?'] + $this->sale(5000, 'Hızlı Soru Veli'), 'text' => '']);
        $this->assertStringContainsString('Peynir mi, kaşar mı?', $this->send('Veli 5000'));
        $this->assertSame(0, $this->ledgerCount('Hızlı Soru Veli'), 'soru varken kaydetmez');
    }

    /** Numaralı iş durumu sorusu: "*1* Mal geldi · *2* Bağlantı / peşin · *3* Eski borcu ödedim"; "2" → önceden ödeme. */
    public function test_work_choice_numbers(): void
    {
        $party = \App\Models\Party::create(['name' => 'Seçim Testi Beton']);
        $this->chat(['type' => 'entry', 'data' => ['kind' => ExpenseExtractor::KIND_PAYMENT, 'party_id' => $party->id, 'party_name' => null,
            'work_status' => null, 'work_status_known' => false, 'is_service' => false, 'question' => 'Beton geldi mi?'] + $this->sale(100000, 'x'), 'text' => '']);

        $ask = $this->send('Kuşak betona 100 bin verdim');
        $this->assertStringContainsString("Seçim Testi Beton'a 100.000,00 ₺ — ne için?", $ask);
        $this->assertStringContainsString('*1* Mal geldi · *2* Bağlantı / peşin (mal sonra) · *3* Eski borcu ödedim', $ask);
        $this->assertStringNotContainsString('Beton geldi mi?', $ask);

        $card = $this->send('2');
        $this->assertStringContainsString('· önceden ödeme (iş/mal sonra)', $card);
        $this->assertStringContainsString('Kaydedeyim mi?', $card);
        $this->assertSame(0, PartyLedgerEntry::where('party_id', $party->id)->count());
    }

    public function test_work_choice_wrong_number_asks_again(): void
    {
        $party = \App\Models\Party::create(['name' => 'Seçim Testi Usta']);
        $this->chat(['type' => 'entry', 'data' => ['kind' => ExpenseExtractor::KIND_PAYMENT, 'party_id' => $party->id, 'party_name' => null,
            'work_status' => null, 'work_status_known' => false, 'is_service' => true] + $this->sale(50000, 'x'), 'text' => '']);

        $this->assertStringContainsString('*1* Yaptığı işin parası · *2* İşe başlamadan, peşin · *3* Eski borcu ödedim', $this->send('Ustaya 50 bin verdim'));
        $this->assertStringContainsString('Listede o numara yok', $this->send('7'));
        $this->assertStringContainsString('· önceden ödeme (iş/mal sonra)', $this->send('2'));
    }

    /** Firma 7, 21.10: "Başlantı" (yazım hatası) anlaşılmadı, soru tekrarlandı — seçeneğin kelimesine benzeyen kısa cevap seçim sayılır. */
    public function test_work_choice_typed_word_with_typo(): void
    {
        $party = \App\Models\Party::create(['name' => 'Seçim Testi Seramik']);
        $this->chat(['type' => 'entry', 'data' => ['kind' => ExpenseExtractor::KIND_PAYMENT, 'party_id' => $party->id, 'party_name' => null,
            'work_status' => null, 'work_status_known' => false, 'is_service' => false] + $this->sale(400000, 'x'), 'text' => '']);
        $this->send('Seramiğe 400 bin verdim');

        $this->assertStringContainsString('· önceden ödeme (iş/mal sonra)', $this->send('Başlantı'));

        $d = ['kind' => ExpenseExtractor::KIND_PAYMENT, 'is_service' => false];
        $this->assertSame(2, WorkChoice::match($d, 'peşin'));
        $this->assertSame(3, WorkChoice::match($d, 'eski borç'));
        $this->assertNull(WorkChoice::match($d, 'evet'));
        $this->assertNull(WorkChoice::match($d, 'ödedim'));
        $this->assertNull(WorkChoice::match($d, 'Takılmadı, asansör sonra gelecek ama parası verildi'), 'uzun cevap AI\'a');
    }

    public function test_affirms_check_words(): void
    {
        foreach (['Dogru', 'doğru', 'Evet doğru', 'DOĞRU.', 'aynen'] as $yes) {
            $this->assertTrue(ChatAssistant::affirmsCheck($yes), $yes);
        }
        foreach (['doğru değil', 'yanlış', 'hayır doğru değil', 'doğru ama tutar 10 bin olacak aslında', '10000'] as $no) {
            $this->assertFalse(ChatAssistant::affirmsCheck($no), $no);
        }
    }

    public function test_assent_words_and_typos(): void
    {
        foreach (['Evet', 'Evert', 'evt', 'Tmam', 'tmm', 'ok', 'Evet gider yaz', 'Ödendi evet', 'olur'] as $yes) {
            $this->assertTrue(ChatAssistant::hasAssent($yes), $yes);
        }
        foreach (['Sılajcı yusuf', 'Kg 600', 'hayır', 'iptal', 'ödendi'] as $no) {
            $this->assertFalse(ChatAssistant::hasAssent($no), $no);
        }
    }

    private function ledgerCount(string $party): int
    {
        return PartyLedgerEntry::whereHas('party', fn ($q) => $q->where('name', $party))->count();
    }

    public function test_undo_last_shows_record_and_deletes_after_evet(): void
    {
        $this->chat(
            ['type' => 'entry', 'data' => $this->sale(10000, 'Geri Al Yakup'), 'text' => ''],
            ['type' => 'undo'],
        );
        $this->send('Yakup 10000 EKB');
        $this->send('Evet');
        $this->assertSame(1, $this->ledgerCount('Geri Al Yakup'));

        $reply = $this->send('son kaydı sil');
        $this->assertStringContainsString('Geri alayım mı?', $reply);
        $this->assertStringContainsString('Geri Al Yakup', $reply);
        $this->assertSame(1, $this->ledgerCount('Geri Al Yakup'), 'onaysız silinmemeli');

        $this->assertStringContainsString('Silindi', $this->send('Evet'));
        $this->assertSame(0, $this->ledgerCount('Geri Al Yakup'));
    }

    public function test_undo_of_debt_payment_reopens_debt(): void
    {
        $bill = \App\Models\Expense::create(['amount' => 3500, 'description' => 'Geri Al Elektrik', 'expense_date' => now(), 'payment_status' => 'unpaid']);
        $pay = ['kind' => ExpenseExtractor::KIND_EXPENSE, 'amount' => 2000, 'settles_expense_id' => $bill->id, 'paid' => true, 'description' => 'Elektrik'] + $this->sale(2000, 'x');
        $pay['party_name'] = null;
        $this->chat(['type' => 'entry', 'data' => $pay, 'text' => ''], ['type' => 'undo']);

        $this->send('elektriğin 2000 ini ödedim');
        $this->send('evet');
        $this->assertSame(['2000.00', 'paid'], [$bill->fresh()->amount, $bill->fresh()->payment_status]);
        $this->assertTrue(\App\Models\Expense::where('description', 'like', 'Geri Al Elektrik (kalan)')->exists());

        $this->assertStringContainsString('Şu ödemeyi geri alayım mı?', $this->send('son kaydı sil'));
        $this->assertStringContainsString('Ödeme geri alındı', $this->send('evet'));
        $this->assertSame(['3500.00', 'unpaid'], [$bill->fresh()->amount, $bill->fresh()->payment_status]);
        $this->assertFalse(\App\Models\Expense::where('description', 'like', 'Geri Al Elektrik (kalan)')->exists());
    }

    public function test_correction_replaces_last_record_in_one_confirm(): void
    {
        $this->chat(
            ['type' => 'entry', 'data' => $this->sale(8000, 'Düzelt Erol'), 'text' => ''],
            ['type' => 'undo', 'replacement' => $this->sale(10000, 'Düzelt Erol')],
        );
        $this->send("Erol'a 8000 EKB yaptım");
        $this->send('Evet');

        $reply = $this->send('8000 değil 10000 olacaktı');
        $this->assertStringContainsString('Yerine yazacağım', $reply);
        $this->assertStringContainsString('10.000,00', $reply);

        $this->assertStringContainsString('Düzeltildi', $this->send('Evet'));
        $amounts = PartyLedgerEntry::whereHas('party', fn ($q) => $q->where('name', 'Düzelt Erol'))->pluck('amount')->map(fn ($a) => (float) $a)->all();
        $this->assertSame([10000.0], $amounts, 'eski 8000 silinmeli, yalnız 10000 kalmalı');
    }

    public function test_undo_cancelled_keeps_record(): void
    {
        $this->chat(
            ['type' => 'entry', 'data' => $this->sale(10000, 'Kalsın Yakup'), 'text' => ''],
            ['type' => 'undo'],
        );
        $this->send('Yakup 10000 EKB');
        $this->send('Evet');
        $this->send('son kaydı sil');

        $this->send('iptal');

        $this->assertSame(1, $this->ledgerCount('Kalsın Yakup'));
    }

    public function test_undo_without_recent_record_explains(): void
    {
        $this->chat(['type' => 'undo']);

        $this->assertStringContainsString('geri alabileceğim bir kayıt bulamadım', $this->send('son kaydı sil'));
    }

    public function test_large_amount_is_shown_in_words(): void
    {
        $this->chat(['type' => 'entry', 'data' => $this->sale(17017000, 'Tosun Satan'), 'text' => '']);

        $this->assertStringContainsString('on yedi milyon on yedi bin lira', $this->send('96 tosun 17.017000 tl'));
    }

    public function test_money_words(): void
    {
        $this->assertSame('on yedi milyon on yedi bin', \App\Support\Money::words(17017000));
        $this->assertSame('bin beş yüz', \App\Support\Money::words(1500));
        $this->assertSame('yüz bir bin', \App\Support\Money::words(101000));
    }

    public function test_next_item_is_proposed_after_confirm(): void
    {
        $this->chat(
            ['type' => 'entry', 'data' => $this->sale(5400, 'Kalem Bir', '10.000 TL ustalık'), 'text' => ''],
            ['type' => 'entry', 'data' => $this->sale(10000, 'Kalem Bir'), 'text' => ''],
        );
        $this->send('5400 parça 10.000 ustalık');

        $reply = $this->send('Evet');

        $this->assertStringContainsString('Kaydedildi', $reply);
        $this->assertStringContainsString('Sıradaki', $reply);
        $this->assertStringContainsString('10.000,00', $reply);
    }

    /** Erkan, Recep takası (13 Ekim): ikinci kalem özette görünür, düzeltmede kaybolmaz, onaydan sonra sorulur. */
    public function test_next_item_that_cannot_be_proposed_is_not_silently_lost(): void
    {
        // Oktay 19.10: "Ekle" → düzenli gider kuruldu, 18 Ekim kalemi boş cevapla kayboldu ("…durdur* yaz.\n\n" ve hiçbir şey).
        $this->chat(
            ['type' => 'entry', 'data' => $this->sale(5000, 'Sıra Testi Ayşe', '18 Ekim çoban ekmeği 34,60 gider'), 'text' => ''],
            ['type' => 'confirm', 'paid' => null],
            ['type' => 'review_ok', 'verdict' => 'correct', 'text' => ''],
        );

        $this->send('Ayşe 5000 iş yaptım ve 18 Ekim ekmeği de ekle');
        $out = $this->send('evet');

        $this->assertStringContainsString('Kaydedildi', $out);
        $this->assertStringContainsString('diğer kalemi', $out);
        $this->assertStringContainsString('18 Ekim çoban ekmeği', $out);
    }

    public function test_swap_second_item_shown_kept_on_correction_and_proposed(): void
    {
        $purchase = ['kind' => ExpenseExtractor::KIND_PURCHASE, 'description' => 'Yemleme aleti', 'paid' => false]
            + $this->sale(12000, 'Takas Recep', '5 kg peynir verdim × 600 = 3.000');
        $this->chat(
            ['type' => 'entry', 'data' => $purchase, 'text' => ''],
            ['type' => 'entry', 'data' => ['next_items' => null, 'is_new_entry' => false, 'description' => 'Yemleme makinesi'] + $purchase, 'text' => ''],
            ['type' => 'entry', 'data' => ['description' => '5 kg peynir'] + $this->sale(3000, 'Takas Recep'), 'text' => ''],
        );

        $this->assertStringContainsString('➡️ Sırada: 5 kg peynir', $this->send('Recepten yemleme aleti aldım 12 bin, 5 kilo peynir verdim 600den'));
        $this->assertStringContainsString('➡️ Sırada: 5 kg peynir', $this->send('adı yemleme makinesi'));

        $reply = $this->send('evet');
        $this->assertStringContainsString('Sıradaki', $reply);
        $this->assertStringContainsString('3.000,00', $reply);
        $this->send('evet');

        $party = \App\Models\Party::where('name', 'Takas Recep')->sole();
        $this->assertSame(-9000.0, \App\Support\PartyStatement::build($party)['balance']); // 12.000 borç − 3.000 peynir
    }

    /** Kod emniyeti: AI takasın ikinci kalemini unutsa da "… peynir verdim" sıraya eklenir; para sözleri takas sayılmaz. */
    public function test_swap_guard_adds_missed_second_item_but_not_money_words(): void
    {
        $purchase = ['kind' => ExpenseExtractor::KIND_PURCHASE, 'paid' => false, 'next_items' => null];
        $recep = "Demirci recep'e bir tane otomatik kuzu yemleme kurunu aldım 12.000 lira 5 kilo da peynir verdim parasını almadım hesaptan düşülecek";
        $d = ExpenseExtractor::guardSwap($purchase, $recep);
        $this->assertStringContainsString('5 kilo da peynir verdim', (string) $d['next_items']);
        $this->assertSame('… 5 kilo da peynir verdim', '… ' . ExpenseExtractor::nextItemsLabel(substr($d['next_items'], strpos($d['next_items'], '5 kilo'))));

        foreach (["Ahmet'ten çimento aldım parasını verdim", "Ali'den yem aldım 5 bin nakit verdim", "Mehmetten un aldım"] as $t) {
            $this->assertNull(ExpenseExtractor::guardSwap($purchase, $t)['next_items'], $t);
        }
        $sale = ['kind' => ExpenseExtractor::KIND_SALE, 'paid' => true, 'next_items' => null];
        $this->assertNull(ExpenseExtractor::guardSwap($sale, "Ali'ye bal verdim parasını aldım")['next_items']);
        $this->assertNotNull(ExpenseExtractor::guardSwap($sale, "Veli'ye 10 kilo bal verdim, ondan 2 çuval yem aldım")['next_items']);

        $this->chat(['type' => 'entry', 'data' => $purchase + $this->sale(12000, 'Emniyet Recep'), 'text' => '']);
        $reply = $this->send($recep);
        $this->assertStringContainsString('➡️ Sırada:', $reply);
        $this->assertStringContainsString('peynir verdim (bunu onaylayınca sorarım)', $reply);
    }
}
