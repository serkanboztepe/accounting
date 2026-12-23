<?php

namespace Tests\Feature;

use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\User;
use App\Support\ModuleProfiles;
use App\Support\PartyStatement;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 23.12 Boztepe Ticaret: tahsilat düzenlenirken yöntem görünmüyordu; açıklamasız tahsilat ekstrede "—" yazıyordu.
 */
class LedgerPaymentMethodTest extends TestCase
{
    use DatabaseTransactions;

    public function test_undescribed_collection_shows_its_method_and_method_is_editable(): void
    {
        config(['modules' => ModuleProfiles::resolve('trade')]);
        $this->actingAs(User::factory()->create());
        $party = Party::create(['name' => 'Yöntem Testi Çiftçi']);
        $entry = PartyLedgerEntry::create(['party_id' => $party->id, 'type' => PartyLedgerEntry::TYPE_COLLECTION,
            'entry_date' => now()->toDateString(), 'amount' => 62200, 'payment_type' => 'cash']);

        $row = collect(PartyStatement::build($party)['rows'])->firstWhere('entry_id', $entry->id);
        $this->assertSame('Nakit', $row['desc']);

        \Livewire\Livewire::test(\App\Filament\Resources\Parties\Pages\EditParty::class, ['record' => $party->getRouteKey()])
            ->mountAction('editLedgerEntry', ['entry' => $entry->id])
            ->assertMountedActionModalSee('Yöntem')
            ->set('mountedActions.0.data.payment_type', 'eft')
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('eft', $entry->fresh()->payment_type);
        $this->assertEqualsWithDelta(62200, (float) $entry->fresh()->amount, 0.01, 'tutar değişmez');
    }
}
