<?php

namespace Tests\Feature\Agent;

use App\Models\AssistantMemory;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\WhatsappMessage;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\AgentContext;
use App\Services\Agent\AgentLog;
use App\Services\Agent\AgentRunner;
use App\Services\Agent\AgentShadow;
use App\Services\Agent\AgentToolbox;
use App\Services\Agent\AgentTurn;
use App\Services\Agent\Ops\AgentProposal;
use App\Support\ModuleProfiles;
use App\Support\Phone;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use App\Models\Expense;
use App\Models\Reminder;
use App\Services\Whatsapp\RecurringDraft;
use App\Support\SalaryFollowUp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ajan döngüsü uçtan uca (plan v5 Aşama D) — model MOCK (ücretsiz): istek biçimi, araç döngüsü, kartı kodun göndermesi, onay,
 * hata/sınır davranışı, gölge. Modelin gerçekten doğru karar verip vermediği ücretli testlerde (Kapı 1) ölçülür.
 */
class AgentTurnTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880043';

    /** @var list<array<string, mixed>> modele giden istek gövdeleri */
    private array $sent = [];

    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logDir = sys_get_temp_dir() . '/wa-agent-test-' . uniqid();
        config(['modules' => ModuleProfiles::resolve('muteahhit', ['smart_assistant' => true, 'agent_live' => true]), 'app.profile' => 'muteahhit',
            'services.twilio.verify_signature' => false, 'services.twilio.allowed_phones' => ['0555 888 00 43'],
            'services.twilio.sid' => 'ACtest', 'services.twilio.token' => 'tok', 'services.whatsapp.from' => '+14786665916',
            'services.anthropic.api_key' => 'agent-test-key', 'services.anthropic.chat_assistant' => false, 'services.whatsapp.agent' => 'on',
            'agent.log_path' => $this->logDir]);
        $this->travelTo(now('Europe/Istanbul')->setDate(2026, 11, 9)->setTime(12, 0)->setTimezone(config('app.timezone')));
        Cache::flush();
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);
        WhatsappMessage::create(['phone' => Phone::normalize(self::PHONE), 'direction' => 'in', 'body' => 'önceki mesaj']);
        WhatsappMessage::create(['phone' => Phone::normalize(self::PHONE), 'direction' => 'out', 'body' => 'önceki cevap']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->logDir);
        parent::tearDown();
    }

    /** Model cevaplarını sırayla döndür; Twilio gönderimleri başarılı. */
    private function model(array ...$responses): void
    {
        $this->sent = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (Request $request) use (&$responses) {
            if (str_contains($request->url(), 'api.anthropic.com')) {
                $this->sent[] = ['headers' => $request->headers(), 'body' => $request->data()];
                $next = array_shift($responses);

                return $next === null ? Http::response(['error' => 'cevap kalmadı'], 500)
                    : (isset($next['__status']) ? Http::response($next['body'] ?? [], $next['__status']) : Http::response($next, 200));
            }

            return Http::response(['sid' => 'SMx'], 201);
        });
    }

    private function toolUse(array ...$calls): array
    {
        $content = [['type' => 'thinking', 'thinking' => '', 'signature' => 'imza-' . count($this->sent)]];
        foreach ($calls as $i => [$name, $input]) {
            $content[] = ['type' => 'tool_use', 'id' => 'toolu_' . $name . $i, 'name' => $name, 'input' => $input];
        }

        return ['model' => 'claude-fable-5-2', 'stop_reason' => 'tool_use', 'content' => $content,
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 200, 'cache_read_input_tokens' => 20000, 'cache_creation_input_tokens' => 0]];
    }

    private function say(string $text): array
    {
        return ['model' => 'claude-fable-5-2', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]],
            'usage' => ['input_tokens' => 500, 'output_tokens' => 50]];
    }

    private function send(string $body): string
    {
        return $this->post('/whatsapp/webhook', ['From' => self::PHONE, 'Body' => $body, 'NumMedia' => 0, 'MessageSid' => 'SM' . uniqid()])->assertOk()->getContent();
    }

    private function lastOut(): ?string
    {
        return WhatsappMessage::where('phone', Phone::normalize(self::PHONE))->where('direction', 'out')->latest('id')->value('body');
    }

    private function twilioBodies(): array
    {
        return collect(Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.twilio.com')))->map(fn ($pair) => $pair[0]['Body'] ?? null)->filter()->values()->all();
    }

    public function test_full_conversation_kaya_case_card_then_confirmation(): void
    {
        $ops = [
            ['type' => 'record', 'entry' => ['kind' => 'debt_note', 'party_name' => 'Gürbüz Toprak', 'amount' => 742000, 'debt_side' => 'payable', 'description' => 'eski borç']],
            ['type' => 'record', 'entry' => ['kind' => 'payment', 'party_name' => 'Gürbüz Toprak', 'amount' => 120000, 'purpose' => 'debt']],
        ];
        $this->model($this->toolUse(['find_party', ['name' => 'Gürbüz Toprak']]), $this->toolUse(['propose', ['ops' => $ops]]),
            $this->say('Kartı hazırladım, 742.000 borç ve 120.000 ödeme yazacağım.'));

        // 1) Mesaj: Twilio'ya boş cevap; kart arka planda API ile gider.
        $twiml = $this->send("Gürbüz Toprak'a 742 bin borcum vardı 120 bin ödedim 622 kaldı");
        $this->assertStringNotContainsString('<Message>', $twiml);
        $card = $this->lastOut();
        $this->assertStringContainsString('• Eski borç (sen borçlusun) — Gürbüz Toprak (yeni kişi) *742.000,00 ₺*', $card);
        $this->assertStringContainsString('*borcun 622.000,00 ₺*', $card);
        $this->assertStringNotContainsString('Kartı hazırladım', $card, 'ajanın rakamlı cümlesi karta eklenmez');
        $this->assertSame([$card], $this->twilioBodies());
        $this->assertSame(0, PartyLedgerEntry::whereHas('party', fn ($q) => $q->where('name', 'Gürbüz Toprak'))->count(), 'onaysız kayıt yok');
        $proposal = AgentProposal::open(self::PHONE);
        $this->assertTrue($proposal->extracted['card_sent']);
        $this->assertSame('agent', WhatsappMessage::where('phone', Phone::normalize(self::PHONE))->where('direction', 'in')->latest('id')->value('kind'));

        // İstek biçimi (Fable 5.2): düşünme parametresi yok, zorunlu araç yok, effort var, yedek model açık, önbellek kesme noktaları.
        $first = $this->sent[0];
        $this->assertSame('claude-fable-5-2', $first['body']['model']);
        $this->assertArrayNotHasKey('thinking', $first['body']);
        $this->assertArrayNotHasKey('tool_choice', $first['body']);
        $this->assertArrayNotHasKey('temperature', $first['body']);
        $this->assertSame('medium', $first['body']['output_config']['effort'], 'rutin tur');
        $this->assertSame('default', $first['body']['fallbacks']);
        $this->assertSame(['server-side-fallback-2026-07-01'], $first['headers']['anthropic-beta']);
        $this->assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $first['body']['system'][0]['cache_control'], 'ortak önek 1 saat (ısıtılır)');
        $this->assertSame(['type' => 'ephemeral'], $first['body']['system'][1]['cache_control'], 'firma bloğu 5 dk');
        $this->assertSame(AgentContext::core(), $first['body']['system'][0]['text']);
        $this->assertStringContainsString('BU İŞLETME', $first['body']['system'][1]['text']);
        $last = end($first['body']['messages']);
        $this->assertSame('system', $last['role']);
        $this->assertStringContainsString('Açık öneri yok', $last['content']);
        $user = $first['body']['messages'][count($first['body']['messages']) - 2];
        $this->assertSame('user', $user['role']);
        $this->assertStringContainsString('742 bin borcum vardı', $user['content']);
        $this->assertSame(1, substr_count($user['content'], '742 bin borcum vardı'), 'şimdiki mesaj geçmişte ikinci kez yok');
        $this->assertStringContainsString('önceki mesaj', $first['body']['messages'][0]['content']);
        $this->assertContains('propose', array_column($first['body']['tools'], 'name'));

        // Döngü: modelin içeriği (düşünme bloğu dahil) aynen geri verilir; araç sonuçları tek kullanıcı mesajında.
        $second = $this->sent[1]['body']['messages'];
        $assistant = $second[count($second) - 2];
        $this->assertSame('thinking', $assistant['content'][0]['type']);
        $this->assertSame('imza-0', $assistant['content'][0]['signature']);
        $result = end($second);
        $this->assertSame('tool_result', $result['content'][0]['type']);
        $this->assertSame('toolu_find_party0', $result['content'][0]['tool_use_id']);
        $this->assertStringContainsString('Yeni kişi', $result['content'][0]['content']);
        $this->assertSame(array_slice($this->sent[0]['body']['messages'], 0), array_slice($second, 0, count($this->sent[0]['body']['messages'])), 'geçmişe yalnız eklenir');

        // 2) "evet": tutarı müşteri kendi yazdı, onay yeter; "kaydedildi" metnini kod gönderir, tur tek model çağrısıyla biter.
        $this->model($this->toolUse(['confirm', ['proposal_id' => $proposal->id]]));
        $this->send('evet');
        $this->assertSame('low', $this->sent[0]['body']['output_config']['effort'], 'kısa onay turu');
        $this->assertStringContainsString('AÇIK ÖNERİ (id ' . $proposal->id, end($this->sent[0]['body']['messages'])['content']);
        $this->assertCount(1, $this->sent);
        $this->assertSame("✅ Kaydedildi.\n📒 Gürbüz Toprak: borcun 622.000,00 ₺", $this->lastOut());
        $party = Party::where('name', 'Gürbüz Toprak')->sole();
        $this->assertEquals([742000.0, 120000.0], PartyLedgerEntry::where('party_id', $party->id)->orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all());

        // Günlük: her tur bir satır, maliyetle.
        $log = AgentLog::read('2026-11-09');
        $this->assertCount(2, $log);
        $this->assertSame('live', $log[0]['mode']);
        $this->assertSame(['find_party', 'propose'], array_values(array_filter(array_column($log[0]['steps'], 'tool'))));
        $this->assertGreaterThan(0, $log[0]['cost_usd']);
        $this->assertEqualsWithDelta(array_sum(array_column($log, 'cost_usd')), AgentTurn::costToday(), 0.00001);
    }

    public function test_agent_text_goes_out_when_there_is_no_card_and_never_claims_a_save(): void
    {
        // Rakam kilidi (04.12): tutarı bu turda okumuş olmalı — önce kaydı okur, sonra söyler.
        $hasan = Party::create(['name' => 'Hasan Kilit']);
        PartyLedgerEntry::create(['party_id' => $hasan->id, 'type' => 'alis', 'amount' => 45000, 'entry_date' => '2026-12-01', 'description' => 'Malzeme']);
        $this->model($this->toolUse(['party_overview', ['party_id' => $hasan->id]]), $this->say('Hasan\'a borcun 45.000 ₺.'));
        $this->send('Hasana ne kadar borcum var');
        $this->assertSame('Hasan\'a borcun 45.000 ₺.', $this->lastOut());

        $outcome = ['card' => 'KART', 'proposal_id' => 1, 'confirmed' => null, 'question' => null, 'cancelled' => false, 'notes' => []];
        $this->assertSame(['KART'], AgentTurn::replies('Şantiyeyi de yazdım.', $outcome), '"yazdım" yalnız kodun sözü');
        $this->assertSame(['KART'], AgentTurn::replies('Kaydettim, borcun 622.000 kaldı.', $outcome), 'rakamlı / "kaydettim" cümlesi atılır');
        $this->assertSame(["Bir bak istersen.\n\nKART"], AgentTurn::replies('Bir bak istersen.', $outcome));
        $this->assertSame(['KART'], AgentTurn::replies('Saatleri 10:00 yaptım.', $outcome), 'onay beklerken "yaptım" denmez');
        $this->assertSame(["Hazırladım, kontrol et.\n\nKART"], AgentTurn::replies('Hazırladım, kontrol et.', $outcome));
        $this->assertSame(['SORU'], AgentTurn::replies('', ['question' => 'SORU'] + $outcome), 'soru varsa kart gitmez');
        $this->assertSame([AgentTurn::SORRY], AgentTurn::replies('', ['card' => null] + $outcome));
    }

    /** Kart yokken de "kaydettim" denemez; geçmişi anlatmak ve hafıza serbest. */
    /**
     * Rakam kilidi (04.12 Ferhat): panelden düzeltilen Abdullah Uçar bakiyesi yerine konuşmadaki eski 810.866 söylendi. Bu turda
     * okunmamış tutar müşteriye gitmez: ajan bir kez yeniden okumaya gönderilir, güncel rakamla yazar.
     */
    public function test_stale_amount_in_free_text_is_rechecked_before_it_goes_out(): void
    {
        $party = Party::create(['name' => 'Rakam Kilidi Abdullah']);
        PartyLedgerEntry::create(['party_id' => $party->id, 'type' => 'satis', 'amount' => 408866, 'entry_date' => '2026-12-04', 'description' => 'Döküm']);
        $this->model(
            $this->say('Rakam Kilidi Abdullah sana 810.866,00 ₺ borçlu.'),
            $this->toolUse(['party_overview', ['party_id' => $party->id]]),
            $this->say('Rakam Kilidi Abdullah sana 408.866,00 ₺ borçlu.'),
        );

        $this->send('Abdullah ne kadar borçlu');
        $reply = (string) $this->lastOut();

        $this->assertStringContainsString('408.866', $reply);
        $this->assertStringNotContainsString('810.866', $reply);
        $this->assertStringContainsString('SİSTEM DENETİMİ', json_encode($this->sent[1]['body'], JSON_UNESCAPED_UNICODE), 'ajana yeniden okuması söylendi');
    }

    public function test_amount_the_customer_wrote_passes_and_unverifiable_amount_gets_a_note(): void
    {
        $this->model($this->say('Tamam, 25.000 TL\'yi not ettim; ne için olduğunu yazarsan kaydederim.'));
        $this->send('Ali 25.000 TL verdi');
        $this->assertStringContainsString('25.000 TL', (string) $this->lastOut());
        $this->assertCount(1, $this->sent, 'müşterinin yazdığı rakam denetime takılmaz');

        $this->model($this->say('Borcun 777.777,00 ₺.'), $this->say('Borcun 777.777,00 ₺.'));
        $this->send('borcum ne');
        $this->assertStringContainsString('kayıtlarla eşleştiremedim', (string) $this->lastOut(), 'ikinci seferde de okunmadıysa not düşülür');
        $this->assertStringNotContainsString('ekstre', (string) $this->lastOut(), 'gider kaleminde ekstre yok — müşteriyi oraya yollamaz');
    }

    /** 17.12 Oktay: ajanın okuduğu fişleri kendisinin toplaması (3.605,30) ve toplamların toplamı (6.577,90) eski rakam sayılmaz. */
    public function test_agent_own_sum_of_read_amounts_passes_the_amount_lock(): void
    {
        // Her fiş ayrı kişide: araç sonucunda yürüyen bakiye toplamı ele vermesin — toplamı ajan kendisi yapar.
        $calls = [];
        foreach ([171813, 119018, 69699, 107260, 150000, 40000] as $i => $kurus) {
            $p = Party::create(['name' => 'Toplam Market ' . $i]);
            PartyLedgerEntry::create(['party_id' => $p->id, 'type' => 'alis', 'amount' => $kurus / 100, 'entry_date' => '2026-12-01', 'description' => 'Fiş']);
            $calls[] = ['party_overview', ['party_id' => $p->id]];
        }
        $party = $p;
        $text = 'Market *3.605,30 ₺*: 1.718,13 ₺, 1.190,18 ₺, 696,99 ₺. Ekmek 1.072,60 ₺, yakıt 1.500 ₺, kontör 400 ₺. Toplam *6.577,90 ₺*.';
        $this->model($this->toolUse(...$calls), $this->say($text));
        $this->send('çobanlar markete ne harcamış');
        $this->assertSame($text, $this->lastOut());
        $this->assertCount(2, $this->sent, 'yeniden okumaya gönderilmedi');

        $this->model($this->toolUse(['party_overview', ['party_id' => $party->id]]), $this->say('Toplam 9.999,99 ₺; fişler 1.718,13 ₺ ve 1.190,18 ₺.'),
            $this->say('Toplam 9.999,99 ₺; fişler 1.718,13 ₺ ve 1.190,18 ₺.'));
        $this->send('ne kadar');
        $this->assertStringContainsString('eşleştiremedim', (string) $this->lastOut(), 'tutmayan toplam yine işaretlenir');
    }

    /** Ferhat 15.12: iki maaş kaydı onaylandı, bir "Evet" daha → "Bunu henüz kaydetmedim" gitti, tekrar "Evet" yazdı. Az önce kayıt varsa söylenir. */
    public function test_extra_yes_right_after_a_save_says_it_was_saved(): void
    {
        \App\Models\WhatsappPendingExpense::create(['phone' => self::PHONE, 'status' => \App\Models\WhatsappPendingExpense::AGENT_CONFIRMED, 'extracted' => [],
            'summary' => "👷 *FARUK TURAN* — 20.000,00 ₺ ödeme · Aralık maaşı\n📒 FARUK TURAN: borcun 20.000,00 ₺ → *hesap kapalı*\nKaydedeyim mi? *evet* / *iptal*"]);
        $this->model($this->say('✅ Kaydedildi.'));
        $this->send('Evet');
        $out = (string) $this->lastOut();
        $this->assertStringContainsString('Bekleyen kayıt yok; son kaydın kaydedildi', $out);
        $this->assertStringContainsString('FARUK TURAN', $out);
        $this->assertStringNotContainsString('henüz kaydetmedim', $out);

        // 10 dakikadan eski kayıt: kilit eskisi gibi.
        $this->travel(11)->minutes();
        $this->model($this->say('✅ Kaydedildi.'));
        $this->send('Evet');
        $this->assertSame(AgentTurn::NOT_SAVED, $this->lastOut());
    }

    public function test_text_without_a_card_cannot_claim_a_save(): void
    {
        $none = ['card' => null, 'proposal_id' => null, 'confirmed' => null, 'question' => null, 'cancelled' => false, 'notes' => []];
        $this->assertSame([AgentTurn::NOT_SAVED], AgentTurn::replies('Tamam, Ali\'ye ödemeyi kaydettim.', $none));
        $this->assertSame([AgentTurn::NOT_SAVED], AgentTurn::replies('✅ Oldu.', $none));
        $this->assertSame(['Bu ödeme zaten kaydedildi.'], AgentTurn::replies('Bu ödeme zaten kaydedildi.', $none));
        $this->assertSame(['Kaydedeyim mi?'], AgentTurn::replies('Kaydedeyim mi?', $none));
        $this->assertSame(['Tamam, yazmadım.'], AgentTurn::replies('Tamam, yazmadım.', $none));
        $this->assertSame(['Not olarak kaydettim.'], AgentTurn::replies('Not olarak kaydettim.', ['remembered' => true] + $none));
    }

    /** Maaş sorusu açıkken başka iş ajana gider; sorunun rakam cevabı eski yola. Ajanın sorusuna verilen rakam ajana. */
    public function test_open_salary_question_does_not_hold_the_day_on_the_old_path(): void
    {
        WhatsappPendingExpense::create(['phone' => self::PHONE, 'status' => 'awaiting_confirmation', 'summary' => 'Maaş', 'followed_up_at' => now(),
            'extracted' => ['kind' => SalaryFollowUp::KIND, 'items' => []]]);
        $out = WhatsappMessage::create(['phone' => Phone::normalize(self::PHONE), 'direction' => 'out', 'body' => 'Maaş ödendi mi? 1 2 3', 'kind' => SalaryFollowUp::KIND]);

        $this->assertFalse(AgentTurn::legacyDraftOpen(self::PHONE, 'bugün 12 bin nakit'));
        $this->assertTrue(AgentTurn::legacyDraftOpen(self::PHONE, '1'));
        WhatsappMessage::create(['phone' => Phone::normalize(self::PHONE), 'direction' => 'out', 'body' => '❓ Hangisi? *1* A *2* B']);
        $this->assertFalse(AgentTurn::legacyDraftOpen(self::PHONE, '1'), 'son soru ajanındı');

        WhatsappPendingExpense::create(['phone' => self::PHONE, 'status' => 'awaiting_confirmation', 'summary' => 'Gider', 'extracted' => ['kind' => 'expense']]);
        $this->assertTrue(AgentTurn::legacyDraftOpen(self::PHONE, 'selam'), 'başka eski taslak eskisi gibi');
    }

    /** Düzenli gider mesajına "iptal": model çağrılmaz, gider tek adımda geri alınır. Araya başka mesaj girdiyse ajana gider. */
    public function test_iptal_right_after_a_recurring_expense_undoes_it_without_the_model(): void
    {
        $expense = Expense::create(['expense_date' => '2026-11-09', 'amount' => 34.6, 'description' => 'Ekmek']);
        WhatsappPendingExpense::create(['phone' => self::PHONE, 'status' => 'confirmed', 'summary' => '🔁 Ekmek', 'extracted' => ['kind' => RecurringDraft::POSTED,
            'amount' => 34.6, 'reminder_id' => 0, 'created_records' => [['expense', $expense->id]]]]);
        WhatsappMessage::create(['phone' => Phone::normalize(self::PHONE), 'direction' => 'out', 'kind' => 'reminder',
            'body' => '🔁 34,60 ₺ Ekmek gider olarak eklendi. Geri almak için *iptal* yaz.']);

        $this->model();
        $reply = $this->send('iptal');
        $this->assertSame([], $this->sent, 'model çağrılmadı');
        $this->assertStringContainsString('Geri aldım', $reply);
        $this->assertNull(Expense::find($expense->id));
    }

    /** Hatırlatmaya "tamam": görüldü olur, model çağrılmaz. */
    public function test_ok_right_after_a_reminder_marks_it_seen_without_the_model(): void
    {
        $r = Reminder::create(['phone' => Phone::normalize(self::PHONE), 'text' => 'Kira', 'event_date' => '2026-11-09', 'last_sent_at' => now()]);
        WhatsappMessage::create(['phone' => Phone::normalize(self::PHONE), 'direction' => 'out', 'kind' => 'reminder', 'body' => '⏰ Hatırlatma: Kira']);

        $this->model();
        $this->assertStringContainsString('Kira', $this->send('tamam'));
        $this->assertSame([], $this->sent);
        $this->assertNotNull($r->fresh()->acknowledged_at);
    }

    public function test_agent_alerts_the_admin_when_credit_runs_out(): void
    {
        config(['services.whatsapp.admin_phones' => ['whatsapp:+905550000000']]);
        $empty = ['__status' => 400, 'body' => ['type' => 'error', 'error' => ['message' => 'Your credit balance is too low to access the Anthropic API.']]];
        $this->model($empty, $empty);
        $this->send('selam');

        $this->assertTrue(Cache::has('ai-credit-empty'));
        $this->assertSame(AgentTurn::SORRY, $this->lastOut());
    }

    public function test_ask_sends_a_numbered_question_once_and_refuses_to_repeat_it(): void
    {
        $ask = ['question' => 'Malzeme geldi mi?', 'options' => ['Geldi, parasını peşin verdim', 'Henüz gelmedi, önden ödedim']];
        $this->model($this->toolUse(['ask', $ask]));
        $this->send('Demirci Aliden peşin malzeme aldım 25 bin');
        $this->assertSame("❓ Malzeme geldi mi?\n*1* Geldi, parasını peşin verdim\n*2* Henüz gelmedi, önden ödedim", $this->lastOut());
        $this->assertCount(1, $this->sent, 'soru turu bitirir');

        // Aynı soru ikinci kez: araç reddeder, ajan başka bir şey yapmak zorunda.
        $this->model($this->toolUse(['ask', $ask]), $this->say('Yani malzemeyi teslim aldın, öyle mi?'));
        $this->send('Nasıl');
        $this->assertStringContainsString('Bu soruyu az önce sordun', end($this->sent[1]['body']['messages'])['content'][0]['content']);
        $this->assertTrue(end($this->sent[1]['body']['messages'])['content'][0]['is_error']);
        $this->assertSame('Yani malzemeyi teslim aldın, öyle mi?', $this->lastOut());
    }

    public function test_confirm_cannot_approve_a_card_proposed_in_the_same_turn_and_memory_is_written(): void
    {
        $party = Party::create(['name' => 'Yıldız Asansör']);
        PartyLedgerEntry::create(['party_id' => $party->id, 'type' => 'alis', 'amount' => 90000, 'entry_date' => '2026-11-01']);
        $toolbox = new AgentToolbox(self::PHONE, 'evet asansörcüye 10 bin verdim');

        $p = $toolbox->run('propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'payment', 'party_id' => $party->id, 'amount' => 10000]]]]);
        $this->assertTrue($p['kabul']);
        $c = $toolbox->run('confirm', ['proposal_id' => $p['proposal_id']]);
        $this->assertStringContainsString('henüz müşteriye gösterilmedi', $c['hata']);
        $this->assertSame(1, PartyLedgerEntry::where('party_id', $party->id)->count());

        $this->assertTrue($toolbox->run('remember', ['kind' => 'alias', 'subject' => 'Asansörcü', 'fact' => 'Asansörcü = Yıldız Asansör', 'party_id' => $party->id])['yazıldı']);
        $this->assertSame('ajan', AssistantMemory::where('fact', 'Asansörcü = Yıldız Asansör')->value('source'));
        $this->assertArrayHasKey('zaten_var', $toolbox->run('remember', ['kind' => 'alias', 'subject' => 'Asansörcü', 'fact' => 'Asansörcü = Yıldız Asansör']));
        $this->assertArrayHasKey('hata', $toolbox->run('olmayan', []));
        $this->assertSame($party->id, $toolbox->run('find_party', ['name' => 'asansörcü'])['adaylar'][0]['id'], 'hafıza hemen kullanılır');
    }

    public function test_model_failure_falls_back_to_backup_model_then_apologises_and_trips_the_breaker(): void
    {
        // Ana model 500 → yedek model cevap verir.
        $this->model(['__status' => 500], $this->say('Merhaba, nasıl yardımcı olayım?'));
        $this->send('selam');
        $this->assertSame(['claude-fable-5-2', 'claude-opus-5-5'], array_map(fn ($s) => $s['body']['model'], $this->sent));
        $this->assertSame('Merhaba, nasıl yardımcı olayım?', $this->lastOut());

        // İkisi de cevap vermezse: özür + hata sayacı; 3 hatadan sonra o numara eski yola döner.
        for ($i = 1; $i <= 3; $i++) {
            $this->model(['__status' => 500], ['__status' => 500]);
            $this->send('selam ' . $i);
            $this->assertSame(AgentTurn::SORRY, $this->lastOut());
        }
        $this->assertTrue(AgentTurn::breakerOpen(self::PHONE));
        $this->model();
        $twiml = $this->send('cariler');
        $this->assertStringContainsString('<Message>', $twiml, 'eski yol cevapladı');
        $this->assertSame([], $this->sent, 'modele gidilmedi');
    }

    public function test_daily_cost_limit_and_missing_key_hand_the_turn_to_the_old_path(): void
    {
        AgentTurn::addCost(15.0);
        $this->model();
        $this->assertStringContainsString('<Message>', $this->send('cariler'));
        $this->assertSame([], $this->sent);

        Cache::flush();
        config(['services.anthropic.api_key' => null]);
        $this->assertStringContainsString('<Message>', $this->send('cariler'));

        config(['services.anthropic.api_key' => 'agent-test-key', 'services.whatsapp.agent' => 'off']);
        $this->assertStringContainsString('<Message>', $this->send('cariler'));
        $this->assertSame([], $this->sent);
    }

    public function test_refusal_and_step_limit_end_with_an_apology_not_silence(): void
    {
        $this->model(['model' => 'claude-fable-5-2', 'stop_reason' => 'refusal', 'stop_details' => ['type' => 'refusal', 'category' => null], 'content' => [], 'usage' => []]);
        $this->send('bir şey');
        $this->assertSame(AgentTurn::SORRY, $this->lastOut());

        config(['agent.max_steps' => 2]);
        $this->model($this->toolUse(['find_party', ['name' => 'a b']]), $this->toolUse(['find_party', ['name' => 'c d']]), $this->say('buraya gelinmez'));
        $this->send('başka');
        $this->assertCount(2, $this->sent);
        $this->assertSame(AgentTurn::SORRY, $this->lastOut());
    }

    public function test_shadow_runs_after_the_old_reply_stores_nothing_and_sends_nothing(): void
    {
        config(['modules.agent_live' => false, 'modules.agent_shadow' => true]);
        $party = Party::create(['name' => 'Gölge Testi Usta']);
        $this->model(
            $this->toolUse(['propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'payment', 'party_id' => $party->id, 'amount' => 5000, 'purpose' => 'advance']]]]],
                ['confirm', ['proposal_id' => 1]], ['remember', ['kind' => 'note', 'subject' => 'x', 'fact' => 'gölge notu']]),
            $this->say('Kart hazır.'));

        $twiml = $this->send('cariler');
        $this->assertStringContainsString('<Message>', $twiml, 'müşteriye eski yol cevap verdi');
        $this->assertSame([], $this->twilioBodies(), 'gölge hiçbir şey göndermez');
        $this->assertSame(0, WhatsappPendingExpense::whereIn('status', WhatsappPendingExpense::AGENT_STATUSES)->where('phone', self::PHONE)->count(), 'öneri saklanmaz');
        $this->assertSame(0, PartyLedgerEntry::where('party_id', $party->id)->count());
        $this->assertNull(AssistantMemory::where('fact', 'gölge notu')->first());

        $log = AgentLog::read('2026-11-09');
        $this->assertCount(1, $log);
        $this->assertSame('shadow', $log[0]['mode']);
        $this->assertNotEmpty($log[0]['legacy_replies']);
        $this->assertStringContainsString('Ödeme (avans) — Gölge Testi Usta *5.000,00 ₺*', $log[0]['outcome']['card']);
        $this->assertStringContainsString('Ödeme (avans)', $log[0]['replies'][0]);
    }

    /** Ajanın yazamadığı iş (maaş, hatırlatma, stok, anlaşma, çek…) eski asistana devredilir: aynı mesaj eski yolda işlenir, cevap müşteriye gider. */
    public function test_hand_over_runs_the_same_message_through_the_old_assistant(): void
    {
        $party = Party::create(['name' => 'Devir Testi Cari']);
        // Eski (akıllı) asistanın modeli mock: aynı mesajdan tahsilat kaydı çıkarır.
        $chat = \Mockery::mock(\App\Services\Whatsapp\ChatAssistant::class);
        $chat->shouldReceive('respond')->once()->andReturn(['type' => 'entry', 'text' => '', 'data' => ['kind' => 'collection', 'items' => [], 'amount' => 4100,
            'date' => now()->format('Y-m-d'), 'description' => 'Tahsilat', 'party_id' => $party->id, 'party_name' => null, 'project_id' => null,
            'project_name' => null, 'confidence' => 'high', 'question' => null, 'is_new_entry' => true]]);
        $this->app->instance(\App\Services\Whatsapp\ChatAssistant::class, $chat);
        config(['services.anthropic.chat_assistant' => true]);
        $in = WhatsappMessage::where('phone', Phone::normalize(self::PHONE))->where('direction', 'in')->count();

        $this->model($this->toolUse(['hand_over', ['reason' => 'test: eski asistanın işi']]));
        $twiml = $this->send('Devir testi cariden 4100 aldım');

        $this->assertStringNotContainsString('<Message>', $twiml);
        // (Eski yolun kendi model çağrıları da olabilir — ajanınkiler araç listesinden tanınır.)
        $agentCalls = fn () => array_values(array_filter($this->sent, fn ($s) => in_array('propose', array_column($s['body']['tools'] ?? [], 'name'), true)));
        $this->assertCount(1, $agentCalls(), 'ajan tek çağrıda devretti');
        // Eski yol aynı mesajdan kendi taslağını açtı ve kartını gönderdi.
        $draft = WhatsappPendingExpense::legacyOpen(self::PHONE)->latest('id')->first();
        $this->assertNotNull($draft);
        $this->assertEquals(4100, $draft->extracted['amount']);
        $this->assertStringContainsString('4.100,00', (string) $this->lastOut());
        $this->assertCount(1, $this->twilioBodies());
        $this->assertSame($in + 1, WhatsappMessage::where('phone', Phone::normalize(self::PHONE))->where('direction', 'in')->count(), 'gelen mesaj bir kez kayıtlı');
        $this->assertSame('agent_handover', WhatsappMessage::where('phone', Phone::normalize(self::PHONE))->where('direction', 'in')->latest('id')->value('kind'));
        $this->assertNull(AgentProposal::open(self::PHONE));

        // Eski asistanın kartı açıkken cevap ona gider: ajan çağrılmaz, "evet" eski yolda kaydeder.
        $this->model();
        $twiml = $this->send('evet');
        $this->assertSame([], $agentCalls(), 'ajan araya girmedi');
        $this->assertStringContainsString('Kaydedildi', html_entity_decode($twiml));
        $this->assertEquals([4100.0], PartyLedgerEntry::where('party_id', $party->id)->pluck('amount')->map(fn ($a) => (float) $a)->all());

        // Kart kapandı: sıradaki mesaj yine ajana gelir.
        $this->model($this->say('Buyur.'));
        $this->send('selam');
        $this->assertCount(1, $agentCalls());
        $this->assertSame('Buyur.', $this->lastOut());
    }

    /** Birlikte gönderilen sayfalar tek turda ajana gider; sırada kalmaz, eski yoldan işlenmez, konuşma kaydına yazılır. */
    public function test_pages_sent_together_reach_the_agent_in_one_turn(): void
    {
        \App\Http\Controllers\WhatsappWebhookController::$agentPageWait = 0;
        $key = 'wa-photo-queue:' . Phone::normalize(self::PHONE);
        Cache::put($key, [['_queued_at' => microtime(true), 'From' => self::PHONE, 'Body' => 'ikinci sayfa', 'NumMedia' => 1, 'MessageSid' => 'SMp2',
            'MediaUrl0' => 'https://media.test/2', 'MediaContentType0' => 'image/jpeg']], now()->addHour());
        $this->model($this->say('İki sayfayı da gördüm.'));
        Http::swap(new \Illuminate\Http\Client\Factory);
        $sent = &$this->sent;
        Http::fake(function (Request $r) use (&$sent) {
            if (str_contains($r->url(), 'api.anthropic.com')) {
                $sent[] = ['headers' => $r->headers(), 'body' => $r->data()];

                return Http::response($this->say('İki sayfayı da gördüm.'), 200);
            }

            return str_contains($r->url(), 'media.test') ? Http::response('jpeg', 200, ['Content-Type' => 'image/jpeg']) : Http::response(['sid' => 'SMx'], 201);
        });
        $in = WhatsappMessage::where('phone', Phone::normalize(self::PHONE))->where('direction', 'in')->count();

        $this->post('/whatsapp/webhook', ['From' => self::PHONE, 'Body' => 'birinci sayfa', 'NumMedia' => 1, 'MessageSid' => 'SMp1',
            'MediaUrl0' => 'https://media.test/1', 'MediaContentType0' => 'image/jpeg'])->assertOk();

        $this->assertCount(1, $this->sent, 'tek tur');
        $user = $this->sent[0]['body']['messages'][count($this->sent[0]['body']['messages']) - 2];
        $this->assertSame(['image', 'image', 'text'], array_column($user['content'], 'type'));
        $this->assertStringContainsString('2 sayfa birlikte', $user['content'][2]['text']);
        $this->assertStringContainsString('ikinci sayfa', $user['content'][2]['text']);
        $this->assertSame([], (array) Cache::get($key, []), 'sırada kalmadı');
        $this->assertSame($in + 2, WhatsappMessage::where('phone', Phone::normalize(self::PHONE))->where('direction', 'in')->count());
        $this->assertFalse(Cache::has('wa-photo-busy:' . Phone::normalize(self::PHONE)), 'okunuyor işareti kalktı');
    }

    /**
     * 21.12 Yıldız "fiş okumada gecikme": fotoğraf gelince hemen "Aldım, bakıyorum…" gider (kart okuma bitince ayrı mesaj); fotoğrafta
     * düşünme medium; kart kabul edilince ajanın giriş cümlesi için ikinci tur beklenmez (propose'la aynı cevaptaki not kartla gider).
     */
    public function test_photo_gets_instant_ack_and_card_without_extra_round(): void
    {
        \App\Http\Controllers\WhatsappWebhookController::$agentPageWait = 0;
        $party = Party::create(['name' => 'Hız Testi Petrol']);
        $propose = $this->toolUse(['propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'purchase', 'party_id' => $party->id,
            'amount' => 3948.30, 'paid' => false, 'description' => 'Kurşunsuz 95', 'no_project' => true]]]]]);
        array_splice($propose['content'], 1, 0, [['type' => 'text', 'text' => 'Fişte cari hesaba yazılmış.']]);
        $responses = [$propose, $this->say('Kartı hazırladım.')];
        Http::swap(new \Illuminate\Http\Client\Factory);
        $sent = &$this->sent;
        $sent = [];
        Http::fake(function (Request $r) use (&$sent, &$responses) {
            if (str_contains($r->url(), 'api.anthropic.com')) {
                $sent[] = ['headers' => $r->headers(), 'body' => $r->data()];

                return Http::response(array_shift($responses) ?? $this->say('?'), 200);
            }

            return str_contains($r->url(), 'media.test') ? Http::response('jpeg', 200, ['Content-Type' => 'image/jpeg']) : Http::response(['sid' => 'SMx'], 201);
        });

        $twiml = $this->post('/whatsapp/webhook', ['From' => self::PHONE, 'Body' => '', 'NumMedia' => 1, 'MessageSid' => 'SMack1',
            'MediaUrl0' => 'https://media.test/1', 'MediaContentType0' => 'image/jpeg'])->assertOk()->getContent();

        $this->assertStringContainsString('Aldım, bakıyorum', html_entity_decode($twiml), 'hemen giden ilk cevap');
        $this->assertCount(1, $this->sent, 'kart hazır olunca ikinci tur yok');
        $this->assertSame('medium', $this->sent[0]['body']['output_config']['effort']);
        $out = (string) $this->lastOut();
        $this->assertStringContainsString('Fişte cari hesaba yazılmış.', $out, 'propose ile aynı cevaptaki not kartla gider');
        $this->assertStringContainsString('3.948,30', $out);
        $this->assertStringNotContainsString('Kartı hazırladım', $out);
        $this->assertFalse(Cache::has('wa-photo-ack:' . Phone::normalize(self::PHONE)), 'okuma bitince işaret kalktı');
    }

    /** 21.12 Muhasebe: 2 PDF birlikte → tek "Aldım, bakıyorum…"; eski "sırada X fotoğraf var" satırı eklenmez; kayıtta bir kez. */
    public function test_photo_ack_is_single_without_queue_line(): void
    {
        \App\Http\Controllers\WhatsappWebhookController::$agentPageWait = 0;
        $old = \App\Models\WhatsappPendingExpense::create(['phone' => self::PHONE, 'status' => 'awaiting_confirmation', 'summary' => 'eski taslak', 'extracted' => ['kind' => 'expense']]);
        \App\Models\WhatsappPendingExpense::whereKey($old->id)->update(['updated_at' => now()->subHours(3)]);
        Cache::put('wa-photo-queue:' . Phone::normalize(self::PHONE), [['_queued_at' => microtime(true), '_separate' => 1, 'From' => self::PHONE,
            'Body' => '', 'NumMedia' => 1, 'MessageSid' => 'SMq9', 'MediaUrl0' => 'https://media.test/9', 'MediaContentType0' => 'image/jpeg']], now()->addHour());
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn (Request $r) => str_contains($r->url(), 'api.anthropic.com') ? Http::response($this->say('Gördüm.'), 200)
            : (str_contains($r->url(), 'media.test') ? Http::response('jpeg', 200, ['Content-Type' => 'image/jpeg']) : Http::response(['sid' => 'SMx'], 201)));

        $twiml = html_entity_decode($this->post('/whatsapp/webhook', ['From' => self::PHONE, 'Body' => '', 'NumMedia' => 1, 'MessageSid' => 'SMack2',
            'MediaUrl0' => 'https://media.test/1', 'MediaContentType0' => 'image/jpeg'])->assertOk()->getContent());

        $this->assertStringContainsString('Aldım, bakıyorum', $twiml);
        $this->assertStringNotContainsString('Sırada', $twiml);
        $this->assertSame(1, WhatsappMessage::where('phone', Phone::normalize(self::PHONE))->where('direction', 'out')
            ->where('body', \App\Http\Controllers\WhatsappWebhookController::PHOTO_ACK)->count());
    }

    /** Maaş kartında (👷) ajan kartı görüp düzeltebilsin diye tur erken bitmez (335 kartın 9'unda yeniden önerdi, çoğu maaş). */
    public function test_salary_card_still_gets_the_agents_review_round(): void
    {
        $box = new \App\Services\Agent\AgentToolbox(self::PHONE, 'x');
        $box->outcome['card'] = "👷 *MURAT* — 25.000,00 ₺ ödeme";
        $box->outcome['proposal_id'] = 1;
        $this->assertFalse($box->cardReady());
        $box->outcome['card'] = '📝 Alış (veresiye) — X *100,00 ₺*';
        $this->assertTrue($box->cardReady());
        $box->outcome['silent'] = true;
        $this->assertFalse($box->cardReady(), 'sıraya alınan kart: kodun metni zaten gidiyor');
        $this->assertSame('high', AgentTurn::effort(self::PHONE, str_repeat('uzun ', 40), true), 'uzun açıklamalı belge yine high');
    }

    /** 21.12 Emre: kart yokken "Tamam" → kısa doğal cevap, bilgi sorusu kapanır (ertesi kaydın altında yeniden sorulmaz). */
    public function test_ok_without_card_closes_topic_with_short_reply(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::add(self::PHONE, "Onur Sünnetçi'nin sana borcu 181.046,00 ₺. Ne kadar tahsil ettin?", 'Onur sünnetçi tahsilat');
        $id = \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE)[0]['id'];
        $this->model($this->toolUse(['close_topic', ['reply' => 'Tamamdır 👍', 'question_ids' => [$id]]]), $this->say('Yeni kayıt yapmadım.'));

        $this->send('Tamam');

        $this->assertCount(1, $this->sent, 'tek tur');
        $this->assertSame('Tamamdır 👍', $this->lastOut());
        $this->assertSame([], \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE), 'soru kapandı');
    }

    /** "Tamam" yarım kaydın sorusunu (seçenekli / müşteri tutar verdi) kapatmaz; açık kart varken close_topic onay yerine geçmez. */
    public function test_ok_does_not_close_half_record_question_or_open_card(): void
    {
        $box = new \App\Services\Agent\AgentToolbox(self::PHONE, 'tamam');
        \App\Services\Agent\Ops\PendingQuestions::add(self::PHONE, "SGK 84.013,09 ₺ hangi projeye?\n*1* Cumhuriyet\n*2* Genel", '');
        \App\Services\Agent\Ops\PendingQuestions::add(self::PHONE, 'Kime sattın?', '90 bine sattım');
        $ids = array_column(\App\Services\Agent\Ops\PendingQuestions::open(self::PHONE), 'id');
        $this->assertCount(2, $ids);
        foreach ($ids as $id) {
            $out = $box->run('close_topic', ['reply' => '👍', 'question_ids' => [$id]]);
            $this->assertArrayHasKey('hata', $out);
        }
        $this->assertNull($box->outcome['closed']);
        $this->assertCount(2, \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE), 'yarım kayıt soruları açık');

        $party = Party::create(['name' => 'Tamam Testi']);
        \App\Services\Agent\Ops\AgentProposal::propose(self::PHONE, [['type' => 'record', 'entry' => ['kind' => 'purchase', 'party_id' => $party->id,
            'amount' => 500, 'paid' => false, 'description' => 'x', 'no_project' => true]]], 'x');
        $this->assertNotNull(\App\Services\Agent\Ops\AgentProposal::open(self::PHONE));
        $this->assertArrayHasKey('hata', $box->run('close_topic', ['reply' => '👍']));
        $this->assertNull($box->outcome['closed']);
    }

    public function test_morning_dump_lists_agent_turns_and_costs(): void
    {
        $this->assertSame([], AgentLog::dumpLines(now()->subDay()));
        $this->model($this->say('Buyur.'));
        $this->send('selam');
        $this->model(['__status' => 500], ['__status' => 500]);
        $this->send('ikinci');

        $text = implode("\n", AgentLog::dumpLines(now()->subDay()));
        $this->assertStringContainsString('AJAN: 2 tur · hata 1', $text);
        $this->assertStringContainsString('selam', $text);
        $this->assertStringContainsString('→ Buyur.', $text);
        $this->assertStringContainsString('❗ HATA', $text);

        $summary = \App\Models\UsageLog::monthSummary(now()->format('Y-m'));
        $this->assertGreaterThan(0, $summary['agent_cost_usd']);
        $this->assertLessThanOrEqual($summary['ai_cost_usd'], $summary['agent_cost_usd']);
    }

    public function test_photo_is_passed_to_the_model_as_an_image_block(): void
    {
        $messages = AgentContext::messages(self::PHONE, 'bunu yaz', ['media_type' => 'image/jpeg', 'data' => 'QUJD']);
        $last = end($messages);
        $this->assertSame('user', $last['role']);
        $this->assertSame(['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'QUJD'], $last['content'][0]['source']);
        $this->assertStringContainsString('bunu yaz', $last['content'][1]['text']);
        $pdf = AgentContext::messages(self::PHONE, '', ['media_type' => 'application/pdf', 'data' => 'QUJD']);
        $this->assertSame('document', end($pdf)['content'][0]['type']);
        $this->assertSame('user', $messages[0]['role']);
    }

    public function test_tool_definitions_are_stable_and_valid(): void
    {
        $tools = AgentToolbox::definitions();
        $this->assertSame(['find_party', 'party_overview', 'records', 'report', 'search_conversations', 'sql_select', 'propose', 'confirm', 'cancel', 'ask', 'close_topic', 'send_statement', 'hand_over', 'remember', 'reminder_done'],
            array_column($tools, 'name'));
        $this->assertSame(json_encode($tools), json_encode(AgentToolbox::definitions()), 'önbellek için bayt bayt aynı');
        foreach ($tools as $tool) {
            $this->assertSame('object', $tool['input_schema']['type']);
            $this->assertNotFalse(json_encode($tool, JSON_THROW_ON_ERROR));
        }
        $this->assertGreaterThan(3000, mb_strlen(AgentContext::core()));
        $this->assertStringNotContainsString(date('Y'), AgentContext::core(), 'çekirdek talimatta tarih yok (önbellek)');
    }
}
