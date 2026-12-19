<?php

namespace Tests\Feature;

use App\Filament\Resources\Checks\Pages\ListChecks;
use App\Models\Check;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\User;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\Ops\AgentProposal;
use App\Services\Agent\Tools\Report;
use App\Support\CheckEndorsement;
use App\Support\CheckReminders;
use App\Support\CheckRemoval;
use App\Support\ModuleProfiles;
use App\Support\PartyStatement;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Çek ciro (kullanıcı 19.12, Yıldız): Ferhat 14.11'de Özkan Varlı'dan aldığı iki çeki Teknolift'e verdi; ödeme yazıldı ama çekler
 * listede "elinde" kaldı, Ferhat nota "TEKNOLİFTE VERİLDİ" yazdı. Ciro: alan kişiye ödeme + çek "ciro edildi" (elden ve hatırlatmadan düşer),
 * vade değişmez, çeki verenin hesabına dokunulmaz. Panel ve WhatsApp aynı yol (CheckEndorsement).
 */
class CheckEndorsementTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880219';

    private Party $ozkan;

    private Party $teknolift;

    /** @var list<Check> */
    private array $checks = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('mimar', ['checks' => true, 'smart_assistant' => true]), 'app.cari_lock' => false]);
        $this->travelTo(now('Europe/Istanbul')->setDate(2026, 11, 14)->setTime(12, 30)->setTimezone(config('app.timezone')));
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);

        $this->ozkan = Party::create(['name' => 'Ciro Testi Özkan']);
        $this->teknolift = Party::create(['name' => 'Ciro Testi Teknolift']);
        PartyLedgerEntry::create(['party_id' => $this->ozkan->id, 'type' => 'satis', 'amount' => 1200000, 'entry_date' => '2026-11-01', 'description' => 'Proje']);
        $in = PartyLedgerEntry::create(['party_id' => $this->ozkan->id, 'type' => 'tahsilat', 'payment_type' => 'check', 'amount' => 1000000,
            'entry_date' => '2026-11-09', 'description' => '4 çek']);
        PartyLedgerEntry::create(['party_id' => $this->teknolift->id, 'type' => 'alis', 'amount' => 850000, 'entry_date' => '2026-10-31', 'description' => 'Asansör']);
        foreach (['0018406' => '2027-03-30', '0018407' => '2027-04-30', '0018408' => '2027-05-30', '0018409' => '2027-06-30'] as $no => $due) {
            $this->checks[] = Check::create(['party_id' => $this->ozkan->id, 'party_ledger_entry_id' => $in->id, 'check_number' => $no,
                'due_date' => $due, 'amount' => 250000, 'status' => 'portfolio']);
        }
    }

    private function balance(Party $p): float
    {
        return round((float) PartyStatement::build($p)['balance'], 2);
    }

    public function test_endorse_pays_the_receiver_and_takes_the_check_out_of_hand(): void
    {
        $ozkanBefore = $this->balance($this->ozkan);
        $this->assertEqualsWithDelta(-850000, $this->balance($this->teknolift), 0.01);

        $entries = CheckEndorsement::endorse([$this->checks[1], $this->checks[2]], $this->teknolift, '2026-11-14');

        $this->assertCount(2, $entries, 'her çek için ayrı ödeme satırı');
        $this->assertEqualsWithDelta(-350000, $this->balance($this->teknolift), 0.01, 'Teknolift borcu 500.000 düştü');
        $this->assertEqualsWithDelta($ozkanBefore, $this->balance($this->ozkan), 0.01, 'çeki verenin hesabı değişmez');
        $c = $this->checks[1]->fresh();
        $this->assertSame('endorsed', $c->status);
        $this->assertSame('2027-04-30', $c->due_date->toDateString(), 'vade değişmez');
        $this->assertSame($entries[0]->id, $c->endorsed_entry_id);
        $this->assertSame('odeme', $entries[0]->type);
        $this->assertSame('2026-11-14', $entries[0]->entry_date->toDateString());
        $this->assertStringContainsString('Çek ciro — Ciro Testi Özkan çeki no 0018407 · vade 30.04.2027', $entries[0]->description);
        $this->assertStringContainsString('→ Ciro Testi Teknolift (14.11.2026)', CheckEndorsement::target($c));

        // Elde değil: vade hatırlatması ve bekleyen çek listesi görmez; tekrar ciro edilemez.
        $this->assertNotContains($c->id, CheckReminders::dueOn(\Illuminate\Support\Carbon::parse("2027-04-30"))->pluck('id')->all());
        $this->assertContains($this->checks[0]->id, CheckReminders::dueOn(\Illuminate\Support\Carbon::parse("2027-03-30"))->pluck("id")->all(), "elde olan hatırlatılır");
        $open = Report::run(['kind' => 'open_checks']);
        $this->assertNotContains($c->id, array_column($open['liste'], 'id'));
        $this->assertEqualsWithDelta(500000, $open['elimdeki_toplam'], 0.01, 'elimdeki = 2 çek');
        $this->expectException(\InvalidArgumentException::class);
        CheckEndorsement::endorse([$c], $this->teknolift);
    }

    public function test_undo_and_deleting_the_payment_put_the_check_back(): void
    {
        [$e1, $e2] = CheckEndorsement::endorse([$this->checks[1], $this->checks[2]], $this->teknolift);

        CheckEndorsement::undo($this->checks[1]->fresh());
        $this->assertSame('portfolio', $this->checks[1]->fresh()->status);
        $this->assertNull($this->checks[1]->fresh()->endorsed_entry_id);
        $this->assertNull(PartyLedgerEntry::find($e1->id), 'ödeme silindi');

        $e2->delete(); // WhatsApp "geri al" / panelden silme
        $this->assertSame('portfolio', $this->checks[2]->fresh()->status, 'ödeme silinince çek ele döner');
        $this->assertEqualsWithDelta(-850000, $this->balance($this->teknolift), 0.01);
    }

    /** Ferhat'ın eski kaydı: iki çek tek ödeme satırında (500.000). Birinin cirosu geri alınırsa satırdan yalnız onun payı düşer. */
    public function test_undo_on_a_shared_payment_reduces_it(): void
    {
        $shared = PartyLedgerEntry::create(['party_id' => $this->teknolift->id, 'type' => 'odeme', 'payment_type' => 'check', 'amount' => 500000,
            'entry_date' => '2026-11-14', 'description' => 'Özkan çekleri ciro edildi']);
        foreach ([1, 2] as $i) {
            $this->checks[$i]->update(['status' => 'endorsed', 'endorsed_entry_id' => $shared->id]);
        }
        CheckEndorsement::undo($this->checks[1]->fresh());
        $this->assertEqualsWithDelta(250000, (float) $shared->fresh()->amount, 0.01);
        $this->assertSame('endorsed', $this->checks[2]->fresh()->status);
    }

    public function test_removing_an_endorsed_check_takes_back_both_payments(): void
    {
        CheckEndorsement::endorse([$this->checks[3]], $this->teknolift);
        $check = $this->checks[3]->fresh();
        $this->assertStringContainsString('Ciro ödemesi de (Ciro Testi Teknolift', CheckRemoval::describe($check));
        CheckRemoval::remove($check);
        $this->assertEqualsWithDelta(-850000, $this->balance($this->teknolift), 0.01, 'Teknolift ödemesi geri alındı');
        $this->assertNull(Check::find($check->id));
    }

    public function test_panel_endorse_single_and_bulk_and_tabs(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(ListChecks::class)
            ->callTableAction('endorse', $this->checks[0], ['party_id' => $this->teknolift->id, 'date' => '2026-11-14', 'note' => 'asansör hesabına'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('endorsed', $this->checks[0]->fresh()->status);
        $this->assertStringEndsWith('· asansör hesabına', $this->checks[0]->fresh()->endorsedEntry->description);

        Livewire::test(ListChecks::class)
            ->callTableBulkAction('endorseSelected', [$this->checks[1], $this->checks[2], $this->checks[0]], ['party_id' => $this->teknolift->id, 'date' => '2026-11-15'])
            ->assertHasNoTableBulkActionErrors();
        $this->assertSame('endorsed', $this->checks[2]->fresh()->status);
        $this->assertEqualsWithDelta(850000 - 750000, -$this->balance($this->teknolift), 0.01, '3 çek ciro, zaten ciro edilen atlandı');

        Livewire::test(ListChecks::class)->searchTable('Ciro Testi')
            ->set('activeTab', 'in_hand')->assertCanSeeTableRecords([$this->checks[3]])->assertCanNotSeeTableRecords([$this->checks[0], $this->checks[1]])
            ->set('activeTab', 'endorsed')->assertCanSeeTableRecords([$this->checks[0], $this->checks[1], $this->checks[2]])
            ->callTableAction('undoEndorse', $this->checks[2]);
        $this->assertSame('portfolio', $this->checks[2]->fresh()->status);

        $html = (string) \App\Filament\Resources\Checks\EndorseActions::preview([$this->checks[3]->id], $this->ozkan->id);
        $this->assertStringContainsString('zaten Ciro Testi Özkan', $html, 'çeki verene geri veriliyorsa uyarı');
    }

    /** Muhasebe (19.12): yalnız kendi verdiği çekler var → "Elimdeki", "Ciro ettiklerim" sekmeleri ve "Seçilenleri ciro et" görünmez. */
    public function test_firm_without_received_checks_sees_no_endorse_controls(): void
    {
        $this->actingAs(User::factory()->create());
        Check::whereIn('status', ['portfolio', 'endorsed'])->delete();
        $given = Check::create(['party_id' => $this->teknolift->id, 'amount' => 1000, 'due_date' => '2027-01-15', 'status' => 'issued']);

        $page = Livewire::test(ListChecks::class);
        $this->assertSame(['open', 'given', 'closed', 'all'], array_keys($page->instance()->getTabs()));
        $page->assertTableBulkActionHidden('endorseSelected')->assertTableActionHidden('endorse', $given);

        // İlk alınan çek: iki sekme birlikte gelir; ciro aynı sayfada yapılınca liste ve sekmeler yenilemeden doğru (kullanıcı 19.12:
        // "ciro et dedim hemen yansımadı, sayfayı yenileyince oldu" — sekmeler istek başında önbelleğe alınıyordu).
        $c = Check::create(['party_id' => $this->ozkan->id, 'amount' => 5000, 'due_date' => '2026-12-20', 'status' => 'portfolio']);
        $page = Livewire::test(ListChecks::class);
        $this->assertSame(['open', 'in_hand', 'given', 'endorsed', 'closed', 'all'], array_keys($page->instance()->getTabs()));
        $page->assertTableBulkActionVisible('endorseSelected')
            ->callTableAction('endorse', $c, ['party_id' => $this->teknolift->id, 'date' => '2026-12-19'])
            ->assertCanNotSeeTableRecords([$c])
            ->assertSee('Ciro ettiklerim')
            ->set('activeTab', 'endorsed')->assertCanSeeTableRecords([$c]);
    }

    /** WhatsApp: "Özkan'ın çeklerini Teknolift'e verdim" → ciro kartı, onayla yazılır; "geri al" (silme) çeki ele döndürür. */
    public function test_agent_check_endorse_card_and_commit(): void
    {
        $p = AgentProposal::propose(self::PHONE, [['type' => 'check_endorse', 'check_ids' => [$this->checks[1]->id, $this->checks[2]->id],
            'party_id' => $this->teknolift->id]], 'bu çekleri Teknolift\'e verdim');
        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('🔁 Çek ciro — Ciro Testi Teknolift *500.000,00 ₺* (2 çek)', $p['card']);
        $this->assertStringContainsString('Ciro Testi Özkan çeki 0018407', $p['card']);
        $this->assertStringContainsString('850.000,00', $p['card']);
        $this->assertStringContainsString('350.000,00', $p['card']);
        $this->assertSame('portfolio', $this->checks[1]->fresh()->status, 'deneme kaydı geri alındı');

        AgentProposal::markSent($p['proposal_id']);
        $r = AgentProposal::confirm(self::PHONE, $p['proposal_id'], 'evet');
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('endorsed', $this->checks[1]->fresh()->status);
        $this->assertEqualsWithDelta(-350000, $this->balance($this->teknolift), 0.01);

        // Elde olmayan çek ciro edilemez; kişi şart.
        $again = AgentProposal::propose(self::PHONE, [['type' => 'check_endorse', 'check_ids' => [$this->checks[1]->id], 'party_id' => $this->teknolift->id]], 'x');
        $this->assertStringContainsString('elde değil', $again['issues'][0]);
        $noParty = AgentProposal::propose(self::PHONE, [['type' => 'check_endorse', 'check_ids' => [$this->checks[3]->id]]], 'x');
        $this->assertStringContainsString('party_id', $noParty['issues'][0]);

        // Geri al = ödeme satırını sil → çek ele döner.
        $ref = 'ledger:' . $this->checks[1]->fresh()->endorsed_entry_id;
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);
        $d = AgentProposal::propose(self::PHONE, [['type' => 'delete', 'refs' => [$ref]]], 'geri al');
        $this->assertTrue($d['ok'], json_encode($d, JSON_UNESCAPED_UNICODE));
        AgentProposal::markSent($d['proposal_id']);
        $this->assertTrue(AgentProposal::confirm(self::PHONE, $d['proposal_id'], 'evet')['ok']);
        $this->assertSame('portfolio', $this->checks[1]->fresh()->status);
    }
}
