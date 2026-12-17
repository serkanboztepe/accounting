<?php

namespace Tests\Feature\Agent;

use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\Reminder;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\AgentToolbox;
use App\Services\Agent\Ops\AgentProposal;
use App\Support\DailyAgenda;
use App\Support\ModuleProfiles;
use App\Support\PartyStatement;
use App\Support\Phone;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Kart sırası (kullanıcı kararı 03.12, Tok): gösterilmiş kart cevap beklerken gelen ilgisiz yeni kayıt eskisini kapatmaz, sıraya girer;
 * açık kart evet/iptal ile çözülünce sıradaki güncel veriyle gösterilir. Düzeltme eskisinin yerine geçer. Ajan hangisi olduğunu
 * söylemezse karar tahmin edilmez. Unutulan kart her sabah 09:00 listesinde 7 gün sorulur.
 */
class ProposalQueueTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = '905558880088';

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('trade', ['smart_assistant' => true]), 'app.profile' => 'trade']);
        $this->at('2026-11-28 17:30');
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);
        WhatsappPendingExpense::whereIn('status', [WhatsappPendingExpense::AGENT_OPEN, WhatsappPendingExpense::AGENT_QUEUED, 'awaiting_confirmation'])
            ->update(['status' => 'superseded']); // yerel eski kartlar sabah listesine karışmasın (geri alınır)
        Reminder::where('tracked', true)->update(['status' => 'cancelled']);
    }

    private function at(string $istanbul): void
    {
        $this->travelTo(Carbon::parse($istanbul, 'Europe/Istanbul')->setTimezone(config('app.timezone')));
    }

    private function tool(string $raw, string $name, array $input): array
    {
        $tb = new AgentToolbox(self::PHONE, $raw);
        $res = $tb->run($name, $input);

        return [$res, $tb->outcome];
    }

    private function purchase(Party $p, float $amount, string $what): array
    {
        return [['type' => 'record', 'entry' => ['kind' => 'purchase', 'party_id' => $p->id, 'amount' => $amount, 'paid' => false, 'description' => $what]]];
    }

    /** Kart A gösterildi, cevap bekliyor. */
    private function openCard(Party $engin): int
    {
        [$res, $out] = $this->tool('Engin makina 1,5 gün çalıştı', 'propose', ['ops' => $this->purchase($engin, 22500, 'Ekskavatör 1,5 gün')]);
        $this->assertTrue($res['kabul'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        AgentProposal::markSent($out['proposal_id']);

        return (int) $out['proposal_id'];
    }

    private function balance(Party $p): float
    {
        return round((float) PartyStatement::build($p)['balance'], 2);
    }

    public function test_unrelated_new_record_waits_in_line_and_comes_after_yes(): void
    {
        $engin = Party::create(['name' => 'Sıra Testi Engin']);
        $ugur = Party::create(['name' => 'Sıra Testi Uğur']);
        $a = $this->openCard($engin);

        // Ajan "hangisi" demeden önerirse tahmin edilmez.
        [$res] = $this->tool('Uğur 30.000 ödedi', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'collection', 'party_id' => $ugur->id, 'amount' => 30000]]]]);
        $this->assertStringContainsString('open_card', implode(' ', $res['bulgular'] ?? []));

        [$res, $out] = $this->tool('Uğur 30.000 ödedi', 'propose', ['open_card' => 'separate',
            'ops' => [['type' => 'record', 'entry' => ['kind' => 'collection', 'party_id' => $ugur->id, 'amount' => 30000]]]]);
        $this->assertTrue($res['sıraya_alındı'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertStringStartsWith('📥 Bunu da aldım, sırada. Önce bekleyen kaydı bitirelim:', $out['card']);
        $this->assertStringContainsString('22.500', $out['card']);
        $this->assertSame($a, $out['proposal_id'], 'onay bekleyen kart A');
        $this->assertSame(WhatsappPendingExpense::AGENT_OPEN, WhatsappPendingExpense::find($a)->status, 'A kapanmadı');
        AgentProposal::markSent($out['proposal_id']);

        [$res, $out] = $this->tool('Evet', 'confirm', ['proposal_id' => $a]);
        $this->assertTrue($res['kaydedildi'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertSame(-22500.0, $this->balance($engin));
        $this->assertStringContainsString('📋 *Sıradaki kayıt*', $out['confirmed']);
        $this->assertStringContainsString('30.000', $out['confirmed']);
        $this->assertNotEmpty($out['next_proposal_id']);
        AgentProposal::markSent($out['next_proposal_id']);

        $this->tool('Evet', 'confirm', ['proposal_id' => $out['next_proposal_id']]);
        $this->assertSame(-30000.0, $this->balance($ugur));
    }

    public function test_correction_replaces_the_open_card(): void
    {
        $engin = Party::create(['name' => 'Sıra Testi Düzeltme']);
        $a = $this->openCard($engin);

        [$res, $out] = $this->tool('tutar 25 bin olacak', 'propose', ['open_card' => 'replace', 'ops' => $this->purchase($engin, 25000, 'Ekskavatör 1,5 gün')]);
        $this->assertTrue($res['kabul'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertSame(WhatsappPendingExpense::AGENT_SUPERSEDED, WhatsappPendingExpense::find($a)->status);
        $this->assertSame(0, AgentProposal::queued(self::PHONE)->count());
        $this->assertStringContainsString('25.000', $out['card']);
    }

    public function test_cancel_brings_the_next_card_and_stale_next_closes_safely(): void
    {
        $engin = Party::create(['name' => 'Sıra Testi İptal']);
        $ugur = Party::create(['name' => 'Sıra Testi Sonraki']);
        $a = $this->openCard($engin);
        $this->tool('Uğur 5000 malzeme', 'propose', ['open_card' => 'separate', 'ops' => $this->purchase($ugur, 5000, 'Malzeme')]);

        [, $out] = $this->tool('iptal', 'cancel', ['proposal_id' => $a]);
        $this->assertTrue($out['cancelled']);
        $this->assertStringContainsString('Sıradaki kayıt', $out['card']);
        $this->assertStringContainsString('5.000', $out['card']);
        $this->assertSame(0, PartyLedgerEntry::where('party_id', $engin->id)->count(), 'iptal edilen yazılmadı');

        // Sıradaki yeniden denendiğinde artık yazılamıyorsa (kişi silindi) kapanır, müşteriye not gider.
        $b = $this->openCard($engin);
        $gone = Party::create(['name' => 'Sıra Testi Silinecek']);
        $this->tool('x', 'propose', ['open_card' => 'separate', 'ops' => $this->purchase($gone, 7000, 'Malzeme')]);
        $gone->delete();
        [, $out] = $this->tool('Evet', 'confirm', ['proposal_id' => $b]);
        $this->assertStringContainsString('Sırada bekleyen kayıt artık olduğu gibi yazılamıyor', $out['confirmed']);
        $this->assertSame(0, AgentProposal::queued(self::PHONE)->count());
    }

    public function test_new_reminder_does_not_close_the_open_card(): void
    {
        $engin = Party::create(['name' => 'Sıra Testi Hatırlatma']);
        $a = $this->openCard($engin);

        [$res, $out] = $this->tool('yarın Fuat a taslak', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'reminder',
            'description' => 'Fuat taslak', 'event_date' => '2026-11-29']]]]);
        $this->assertTrue($res['kaydedildi'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Kurdum', $out['confirmed']);
        $this->assertSame(WhatsappPendingExpense::AGENT_OPEN, WhatsappPendingExpense::find($a)->status, 'kart açık kaldı');
    }

    public function test_forgotten_card_is_asked_every_morning_for_seven_days(): void
    {
        $engin = Party::create(['name' => 'Sıra Testi Sabah']);
        $ugur = Party::create(['name' => 'Sıra Testi Sabah Sıradaki']);
        $a = $this->openCard($engin);
        $this->tool('Uğur 5000 malzeme', 'propose', ['open_card' => 'separate', 'ops' => $this->purchase($ugur, 5000, 'Malzeme')]);

        $this->at('2026-11-29 09:00');
        $text = DailyAgenda::build(Carbon::parse('2026-11-29', 'Europe/Istanbul'))[self::PHONE] ?? '';
        $this->assertStringStartsWith('⏳ *Onay bekleyen kayıt* (28 Kasım\'den beri)', $text, 'iş listesi yokken yalnız bekleyen kart');
        $this->assertStringContainsString('22.500', $text);
        $this->assertStringContainsString('Kaydetmem için *evet*, gerek yoksa *iptal* yaz.', $text);
        $this->assertStringContainsString('Sırada 1 kayıt daha var.', $text);
        $this->assertStringNotContainsString('Kaydedeyim mi', $text);

        DailyAgenda::consume(Carbon::parse('2026-11-29', 'Europe/Istanbul'));
        $this->at('2026-11-29 09:20');
        [$res] = $this->tool('Evet', 'confirm', ['proposal_id' => $a]); // listeden sonra "evet" ona bağlanır
        $this->assertTrue($res['kaydedildi'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
    }

    public function test_card_drops_after_seven_days_and_next_moves_up(): void
    {
        $engin = Party::create(['name' => 'Sıra Testi Yedi Gün']);
        $ugur = Party::create(['name' => 'Sıra Testi Yedi Gün Sıradaki']);
        $a = $this->openCard($engin);
        $this->tool('Uğur 5000 malzeme', 'propose', ['open_card' => 'separate', 'ops' => $this->purchase($ugur, 5000, 'Malzeme')]);

        $this->assertStringContainsString('Son kez soruyorum', DailyAgenda::build(Carbon::parse('2026-12-05', 'Europe/Istanbul'))[self::PHONE] ?? '');

        $this->at('2026-12-06 09:00');
        DailyAgenda::consume(Carbon::parse('2026-12-06', 'Europe/Istanbul'));
        $this->assertSame(WhatsappPendingExpense::AGENT_SUPERSEDED, WhatsappPendingExpense::find($a)->status, '7 günden sonra düştü');
        $this->assertSame(0, PartyLedgerEntry::where('party_id', $engin->id)->count(), 'yazılmadı');

        $this->at('2026-12-07 09:00');
        $text = DailyAgenda::build(Carbon::parse('2026-12-07', 'Europe/Istanbul'))[self::PHONE] ?? '';
        $this->assertStringContainsString('5.000', $text, 'sıradaki öne geçti');
    }

    /** 03.12 denemesi: "demirin stoğunu tutayım mı?" sorusuna cevap yerine başka kayıt geldi, o bitince demir unutuldu. */
    public function test_unanswered_question_is_asked_again_after_another_record(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $kemal = Party::create(['name' => 'Soru Testi Kemal']);
        $riza = Party::create(['name' => 'Soru Testi Rıza']);
        $this->tool("Kemal'den 10.000 TL demir aldım", 'ask', ['question' => "Kemal'den 10.000 ₺ demir — stoğunu tutayım mı?", 'options' => ['Evet', 'Hayır']]);
        $this->assertStringContainsString('CEVAP BEKLEYEN SORULARIN', \App\Services\Agent\AgentContext::state(self::PHONE));

        [, $out] = $this->tool("Rıza'ya 5 sefer nakliye 5000", 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $riza->id, 'amount' => 5000, 'paid' => false, 'description' => 'Nakliye']]]]);
        AgentProposal::markSent($out['proposal_id']);
        [, $out] = $this->tool('Evet', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertStringContainsString('⏳ Bir de cevap bekleyen sorum var:', $out['confirmed'], 'kod yeniden sordu');
        $this->assertStringContainsString('demir', $out['confirmed']);

        // Cevap: "2" (tutarsız) → aynı işin devamı; 10.000'lik alış onaylanınca soru kapanır.
        [, $out] = $this->tool('2', 'propose', ['ops' => $this->purchase($kemal, 10000, 'Demir')]);
        AgentProposal::markSent($out['proposal_id']);
        [, $out] = $this->tool('Evet', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertStringNotContainsString('cevap bekleyen sorum', $out['confirmed']);
        $this->assertSame([], \App\Services\Agent\Ops\PendingQuestions::all(self::PHONE));
    }

    /** 04.12 Ferhat: PDF'ten doğan soruda tutar yoktu → cevaplanmış soru 3 kez yeniden soruldu. Kişi adıyla kapanır. */
    public function test_question_from_document_closes_when_that_party_is_recorded(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $abdullah = Party::create(['name' => 'Soru Testi Abdullah Uçar']);
        $akin = Party::create(['name' => 'Soru Testi Akın Dil']);
        $this->tool('📎 ABDULLAH UÇAR.pdf', 'ask', ['question' => 'Soru Testi Abdullah Uçar\'ın eski dökümünü nasıl yazayım?', 'options' => ['Tek satır', 'Satır satır']]);

        [, $out] = $this->tool('2', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $abdullah->id, 'amount' => 25000, 'paid' => false, 'description' => 'Tarama']]]]);
        AgentProposal::markSent($out['proposal_id']);
        [, $out] = $this->tool('EVET', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertStringNotContainsString('cevap bekleyen sorum', $out['confirmed'], 'cevaplanan soru yeniden sorulmaz');

        [, $out] = $this->tool('makbuz', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $akin->id, 'amount' => 10000, 'paid' => false, 'description' => 'Kurs']]]]);
        AgentProposal::markSent($out['proposal_id']);
        [, $out] = $this->tool('Evet', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertStringNotContainsString('cevap bekleyen sorum', $out['confirmed'], 'başka kayıttan sonra da sorulmaz');
    }

    /** Kurallar bir şeyi kaçırsa bile aynı soru en fazla bir kez yeniden sorulur. */
    public function test_a_question_is_asked_again_at_most_once(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $riza = Party::create(['name' => 'Soru Testi Tek Tekrar']);
        $this->tool('belge', 'ask', ['question' => 'Bu belgedeki işi kime yazayım?']);
        $confirm = function () use ($riza) {
            [, $out] = $this->tool('x', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $riza->id, 'amount' => 1000 + random_int(1, 999), 'paid' => false, 'description' => 'Nakliye']]]]);
            AgentProposal::markSent($out['proposal_id']);

            return $this->tool('Evet', 'confirm', ['proposal_id' => $out['proposal_id']])[1]['confirmed'];
        };

        $this->assertStringContainsString('cevap bekleyen sorum', $confirm(), 'ilk seferde yeniden sorulur');
        $this->assertStringNotContainsString('cevap bekleyen sorum', $confirm(), 'ikinci kez sorulmaz');
    }

    /** 12.12 Çiftlik: fiş fotoğrafından doğan soruda müşteri mesajında tutar yoktu; tutar sorunun içinden alınır, gider yazılınca kapanır. */
    public function test_question_from_photo_closes_by_amount_in_the_question(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $riza = Party::create(['name' => 'Soru Testi Foto Rıza']);
        $this->tool('📎 ', 'ask', ['question' => 'TK Koop market fişi 1.190,18 ₺ (kredi kartıyla ödenmiş) — hangi yere yazayım?', 'options' => ['Çiftlik', 'Genel']]);

        [, $out] = $this->tool('Cobanlar market', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'expense', 'amount' => 1190.18, 'description' => 'Çobanlar market', 'no_project' => true]]]]);
        AgentProposal::markSent($out['proposal_id']);
        [, $out] = $this->tool('Ok', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertStringNotContainsString('cevap bekleyen sorum', $out['confirmed'], 'gider yazıldı, soru kapandı');

        [, $out] = $this->tool('x', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $riza->id, 'amount' => 570, 'paid' => false, 'description' => 'Süt']]]]);
        AgentProposal::markSent($out['proposal_id']);
        [, $out] = $this->tool('Ok', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertStringNotContainsString('cevap bekleyen sorum', $out['confirmed'], 'sonraki kayıtta da sorulmaz');
    }

    /** 12.12 Ferhat: "hangisi bitti? *1* … *2* …" → "2": kayıt onayı olmasa da soru cevaplandı. */
    public function test_option_number_reply_answers_the_last_question(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $riza = Party::create(['name' => 'Soru Testi Numara Rıza']);
        $this->tool('bitti', 'ask', ['question' => 'Hangisi bitti?', 'options' => ['Taslak bitti', 'Muayene bitti']]);
        new AgentToolbox(self::PHONE, '2');
        $this->assertSame([], \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE), '"2" cevaptır');
        $this->assertStringNotContainsString('CEVAP BEKLEYEN SORULARIN', \App\Services\Agent\AgentContext::state(self::PHONE));

        [, $out] = $this->tool('muayene cumartesiye', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $riza->id, 'amount' => 6000, 'paid' => false, 'description' => 'Harç']]]]);
        AgentProposal::markSent($out['proposal_id']);
        [, $out] = $this->tool('evet', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertStringNotContainsString('cevap bekleyen sorum', $out['confirmed']);
    }

    /** Seçeneklerde olmayan numara ya da numarasız soru: cevap sayılmaz. */
    public function test_number_outside_options_is_not_an_answer(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $this->tool('bitti', 'ask', ['question' => 'Hangisi bitti?', 'options' => ['Taslak', 'Muayene']]);
        new AgentToolbox(self::PHONE, '5');
        $this->assertCount(1, \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE));

        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $this->tool('belge', 'ask', ['question' => 'Bu belgedeki işi kime yazayım?']);
        new AgentToolbox(self::PHONE, '2');
        $this->assertCount(1, \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE));
    }

    /** "2" ile cevaplanan sorunun devam sorusu ("kaç ton?") işin tutarını korur; o tutar yazılınca kapanır. */
    public function test_follow_up_after_number_reply_keeps_amount(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $kemal = Party::create(['name' => 'Soru Testi Devam Kemal']);
        $riza = Party::create(['name' => 'Soru Testi Devam Rıza']);
        $this->tool("10.000 TL demir aldım", 'ask', ['question' => 'Kimden?', 'options' => ['Kemal', 'Ali']]);
        $this->tool('1', 'ask', ['question' => 'Kaç ton?']);
        $open = \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE);
        $this->assertCount(1, $open, 'devam sorusu bekliyor');
        $this->assertSame([10000.0], $open[0]['numbers']);

        [, $out] = $this->tool('x', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $riza->id, 'amount' => 3000, 'paid' => false, 'description' => 'Nakliye']]]]);
        AgentProposal::markSent($out['proposal_id']);
        [, $out] = $this->tool('Evet', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertStringContainsString('Kaç ton?', $out['confirmed'], 'başka kayıttan sonra devam sorusu yeniden sorulur');

        [, $out] = $this->tool('2 ton', 'propose', ['ops' => $this->purchase($kemal, 10000, 'Demir')]);
        AgentProposal::markSent($out['proposal_id']);
        $this->tool('Evet', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertSame([], \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE));
    }

    /** 17.12 Alim: "90 bine sattım…" cevabına gelen "kime sattın?" ilk sorunun yerine geçer; başka kayıttan sonra cevaplanmış ilk soru sorulmaz. */
    public function test_follow_up_after_reply_repeating_the_amounts_replaces_the_question(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $ozkan = Party::create(['name' => 'Soru Testi Özkan']);
        $this->tool("Özkan yıkım bitti 15 ton demir çıktı 225 bin tl 90.000 TL'ye kapı pencere verildi", 'ask',
            ['question' => 'Demir 225.000 ₺ ve kapı pencere 90.000 ₺ nasıl yazılsın?', 'options' => ['Başkasına sattım', 'Özkan\'dan düştüm']]);
        $this->tool('Kapı pencere Yi 90 bine sattım aldım demiri 225 bine sattım aldım toplam 315 bin', 'ask',
            ['question' => 'Kime sattın?', 'options' => ['Özkan', 'Başkasına']]);
        $open = \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE);
        $this->assertCount(1, $open, 'cevaplanan ilk soru açık kalmaz');
        $this->assertStringContainsString('Kime sattın?', $open[0]['question']);

        [, $out] = $this->tool('Barbaros hafriyattan 30 bin daha borçlu', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $ozkan->id, 'amount' => 30000, 'paid' => false, 'description' => 'Hafriyat']]]]);
        AgentProposal::markSent($out['proposal_id']);
        [, $out] = $this->tool('Evet', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertStringNotContainsString('nasıl yazılsın', $out['confirmed'], 'cevaplanmış soru yeniden sorulmaz');

        [, $out] = $this->tool('315.000 kazanç sağladım', 'propose', ['ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $ozkan->id, 'amount' => 315000, 'paid' => true, 'description' => 'Yıkım']]]]);
        AgentProposal::markSent($out['proposal_id']);
        $this->tool('Evet', 'confirm', ['proposal_id' => $out['proposal_id']]);
        $this->assertSame([], \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE), '315.000 yazılınca devam sorusu da kapanır');
    }

    /** Yapısal: ajan "bu mesaj şu sorunun cevabı" der (answered_questions) — propose ve reminder_done ile soru kapanır. */
    public function test_agent_marks_a_question_answered(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $riza = Party::create(['name' => 'Soru Testi İşaret Rıza']);
        $this->tool('belge', 'ask', ['question' => 'Bu belgedeki işi kime yazayım?']);
        $id = \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE)[0]['id'];
        $this->assertStringContainsString('[soru ' . $id . ']', \App\Services\Agent\AgentContext::state(self::PHONE), 'ajan id\'yi görür');

        $this->tool('makbuz', 'propose', ['answered_questions' => [$id], 'ops' => [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $riza->id, 'amount' => 4321, 'paid' => false, 'description' => 'İş']]]]);
        $this->assertSame([], \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE));

        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $reminder = Reminder::create(['phone' => Phone::normalize(self::PHONE), 'text' => 'Soru testi muayene', 'event_date' => '2026-11-30']);
        $this->tool('muayene', 'ask', ['question' => 'Hangisi?']);
        $id = \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE)[0]['id'];
        [$res] = $this->tool('muayene bitti', 'reminder_done', ['reminder_ids' => [$reminder->id], 'action' => 'done', 'answered_questions' => [$id]]);
        $this->assertTrue($res['yapıldı'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], \App\Services\Agent\Ops\PendingQuestions::open(self::PHONE));
    }

    public function test_customer_drops_a_pending_question(): void
    {
        \App\Services\Agent\Ops\PendingQuestions::clear(self::PHONE);
        $this->tool("Kemal'den 10.000 TL demir aldım", 'ask', ['question' => 'Stoğunu tutayım mı?']);
        [$res, $out] = $this->tool('boşver iptal', 'cancel', ['proposal_id' => 0]);
        $this->assertTrue($res['kapatıldı'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], \App\Services\Agent\Ops\PendingQuestions::all(self::PHONE));
    }

    public function test_queued_note_goes_alone_without_agent_sentence(): void
    {
        $this->assertSame(['📥 Bunu da aldım'], \App\Services\Agent\AgentTurn::replies('Rıza\'yı sıraya aldım, önce Kemal kartını cevapla.',
            ['card' => '📥 Bunu da aldım', 'silent' => true, 'confirmed' => null, 'question' => null]));
    }

    public function test_nothing_waiting_sends_nothing(): void
    {
        $this->assertArrayNotHasKey(self::PHONE, DailyAgenda::build(Carbon::parse('2026-11-29', 'Europe/Istanbul')));
    }
}
