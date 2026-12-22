<?php

namespace Tests\Feature\Agent;

use App\Models\Project;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\Ops\AgentProposal;
use App\Support\ModuleProfiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Boş yer açma (22.12 Oktay: ÇKS belgesindeki parseller için "bunları tarlalarıma ekle" → "yer ilk kayıtla açılır" deniyordu).
 * Yer kartla onaylanır, para kaydı gerekmez; kayıtlı ad atlanır; onay metni "… açtım" der ve "geri al" sözü vermez.
 */
class PlaceAddTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880055';

    protected function setUp(): void
    {
        parent::setUp();
        config(['modules' => ModuleProfiles::resolve('trade', ['smart_assistant' => true, 'projects' => true]), 'app.profile' => 'trade',
            'app.project_label' => 'Yer']);
        WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);
    }

    private function propose(array $places): array
    {
        return AgentProposal::propose(self::PHONE, [['type' => 'place_add', 'places' => $places]], 'test');
    }

    public function test_places_are_opened_only_after_confirmation_with_notes(): void
    {
        $p = $this->propose([['name' => 'Tarla 174/2 · 2026', 'note' => 'Yonca, 11,952 da, kendi malı'], ['name' => 'Tarla 123/54 · 2026', 'note' => null]]);

        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('📍 *Yeni yer (2)*', $p['card']);
        $this->assertStringContainsString('• Tarla 174/2 · 2026 — Yonca, 11,952 da, kendi malı', $p['card']);
        $this->assertFalse(Project::where('name', 'Tarla 174/2 · 2026')->exists(), 'kart gösterilirken yer açılmaz (deneme kaydı)');

        AgentProposal::markSent($p['proposal_id']);
        $r = AgentProposal::confirm(self::PHONE, $p['proposal_id'], 'ok');

        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame('✅ 2 yer açtım: Tarla 174/2 · 2026, Tarla 123/54 · 2026.', $r['text']);
        $this->assertStringNotContainsString('geri al', $r['text']);
        $this->assertSame('Yonca, 11,952 da, kendi malı', Project::where('name', 'Tarla 174/2 · 2026')->value('notes'));
        $this->assertSame('active', Project::where('name', 'Tarla 123/54 · 2026')->value('status'));
    }

    public function test_existing_place_is_skipped_and_all_existing_is_reported(): void
    {
        Project::create(['name' => 'Tarla 123/50 · 2026', 'status' => 'active']);

        $p = $this->propose([['name' => 'tarla 123/50 · 2026'], ['name' => 'Tarla 124/5 · 2026']]);
        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('• Tarla 124/5 · 2026', $p['card']);
        $this->assertStringNotContainsString('123/50', $p['card']);

        $only = $this->propose([['name' => 'TARLA 123/50 · 2026']]);
        $this->assertFalse($only['ok']);
        $this->assertStringContainsString('zaten kayıtlı: Tarla 123/50 · 2026', $only['issues'][0]);
    }

    public function test_places_cannot_be_opened_when_the_feature_is_off(): void
    {
        config(['modules' => ModuleProfiles::resolve('trade', ['smart_assistant' => true, 'projects' => false])]);

        $p = $this->propose([['name' => 'Yeni şube']]);
        $this->assertFalse($p['ok']);
        $this->assertStringContainsString('yer açılamaz', $p['issues'][0]);
        $this->assertFalse(Project::where('name', 'Yeni şube')->exists());
    }
}
