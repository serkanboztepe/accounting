<?php

namespace Tests\Feature;

use App\Filament\Resources\Parties\Pages\EditParty;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\ActivityLog;
use App\Models\Contract;
use App\Models\HubFirm;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\Project;
use App\Models\Sale;
use App\Models\User;
use App\Services\Whatsapp\ProjectChoice;
use App\Support\FeatureSettings;
use App\Support\Features;
use App\Support\ModuleProfiles;
use App\Support\SiteProjects;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 25.12 Yen Yapı: yer yalnız satışta — müşterinin şantiyesi. Satışta seçilir / anında açılır, müşteri sayfasında "Şantiyeler";
 * alış / gider yere yazılmaz, WhatsApp sormaz, Projeler menüsü gizli. Varsayılan "her işte" bugünkü davranış.
 */
class SiteProjectsTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'whatsapp:+905558880077';

    private Party $ahmet;

    private Party $mehmet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mode(FeatureSettings::PLACE_SCOPE_SALES);
        $this->actingAs(User::factory()->create());
        $this->ahmet = Party::create(['name' => 'Şantiye Testi Ahmet İnşaat']);
        $this->mehmet = Party::create(['name' => 'Şantiye Testi Mehmet Yapı']);
    }

    private function mode(string $scope): void
    {
        config(['modules' => ModuleProfiles::resolve('trade', ['smart_assistant' => true, 'projects' => true, 'report_project' => true, 'dashboard' => true]),
            'app.profile' => 'trade', 'app.project_label' => 'Şantiye', 'app.place_scope' => $scope]);
    }

    private function site(string $name, ?Party $party, string $status = 'active'): Project
    {
        return Project::create(['name' => $name, 'party_id' => $party?->id, 'status' => $status]);
    }

    public function test_hub_setting_is_saved_and_sales_only_turns_off_place_reports(): void
    {
        $form = ['feat_places' => true, 'feat_stock' => true, 'feat_place_reports' => true, 'feat_place_cost' => true, 'place_scope' => 'sales'];
        $s = HubFirm::settingsFromFeaturesForm($form);
        $this->assertSame('sales', $s['place_scope']);
        $this->assertFalse($s['features']['place_reports']);
        $this->assertFalse($s['features']['place_cost']);

        $this->assertSame('all', HubFirm::settingsFromFeaturesForm(['feat_places' => false, 'place_scope' => 'sales'])['place_scope'], 'Yerler kapalıysa her işte');
        $this->assertSame('all', HubFirm::settingsFromFeaturesForm(['feat_places' => true, 'feat_land_share' => true, 'place_scope' => 'sales'])['place_scope'], 'Hisse yeri inşaat yeri');
        $this->assertSame('all', (new HubFirm(['settings' => []]))->settingsWithDefaults()['place_scope'], 'eski firmalar her işte');

        $firm = new HubFirm(['settings' => $s]);
        $this->assertSame('sales', $firm->featuresFormData()['place_scope']);
    }

    public function test_sales_only_hides_cost_places_reports_and_project_menu_default_keeps_them(): void
    {
        $this->assertTrue(Features::placesSalesOnly());
        $this->assertFalse(Features::placesOnCosts());
        $this->assertFalse(Features::placeReports());
        $this->assertFalse(Features::dashboard());
        $this->assertFalse(ProjectResource::shouldRegisterNavigation());
        $this->assertTrue(ProjectResource::canAccess(), 'eski bağlantılar açılır');

        $this->mode(FeatureSettings::PLACE_SCOPE_ALL);
        $this->assertFalse(Features::placesSalesOnly());
        $this->assertTrue(Features::placesOnCosts());
        $this->assertTrue(Features::placeReports());
        $this->assertTrue(ProjectResource::shouldRegisterNavigation());
    }

    public function test_sale_list_shows_only_this_customers_open_sites_in_sales_only(): void
    {
        $a1 = $this->site('Şantiye Testi Barbaros', $this->ahmet);
        $this->site('Şantiye Testi Bitti', $this->ahmet, 'completed');
        $m1 = $this->site('Şantiye Testi Mehmet Sitesi', $this->mehmet);
        $general = $this->site('Şantiye Testi Ortak', null);

        $this->assertSame([$a1->id => $a1->name], SiteProjects::saleOptions($this->ahmet->id));
        $this->assertSame([], SiteProjects::saleOptions(null), 'müşteri yoksa yalnız Genel');
        $this->assertArrayHasKey($m1->id, SiteProjects::saleOptions($this->ahmet->id, $m1->id), 'seçili olan listede kalır');

        $this->mode(FeatureSettings::PLACE_SCOPE_ALL);
        $this->assertArrayHasKey($a1->id, SiteProjects::saleOptions($this->ahmet->id), 'her işte: bugünkü gibi müşterinin projeleri');
        $this->assertArrayHasKey($general->id, SiteProjects::saleOptions(Party::create(['name' => 'Şantiye Testi Projesiz'])->id), 'projesi yoksa hepsi');
    }

    public function test_new_site_from_sale_binds_to_customer_and_does_not_duplicate(): void
    {
        $p = SiteProjects::open('  Şantiye Testi  Cumhuriyet 50/6 ', $this->ahmet->id);
        $this->assertSame('Şantiye Testi Cumhuriyet 50/6', $p->name);
        $this->assertSame($this->ahmet->id, (int) $p->party_id);
        $this->assertSame('active', $p->status);
        $this->assertSame($p->id, SiteProjects::open('şantiye testi cumhuriyet 50/6', $this->ahmet->id)->id, 'aynı ad iki kez açılmaz');
        $this->assertNotSame($p->id, SiteProjects::open('Şantiye Testi Cumhuriyet 50/6', $this->mehmet->id)->id, 'başka müşteride ayrı');
    }

    public function test_plus_new_site_in_sale_form_opens_it_for_the_chosen_customer(): void
    {
        Livewire::test(\App\Filament\Resources\Sales\Pages\CreateSale::class)
            ->fillForm(['party_id' => $this->ahmet->id])
            ->callAction(\Filament\Actions\Testing\TestAction::make('createOption')->schemaComponent('project_id'), ['name' => 'Şantiye Testi Artı İle'])
            ->assertHasNoActionErrors();

        $p = Project::where('name', 'Şantiye Testi Artı İle')->sole();
        $this->assertSame($this->ahmet->id, (int) $p->party_id);
    }

    public function test_window_creates_renames_completes_and_deletes_unused_site(): void
    {
        $old = $this->site('Şantiye Testi Eski Ad', $this->ahmet);
        $unused = $this->site('Şantiye Testi Yanlış', $this->ahmet);

        Livewire::test(EditParty::class, ['record' => $this->ahmet->getRouteKey()])
            ->assertSee('Şantiyeler (2)')
            ->mountAction('sites')
            ->assertSet('mountedActions.0.data.sites', fn ($rows) => count($rows) === 2)
            ->set('mountedActions.0.data.sites', [
                'a' => ['id' => $old->id, 'name' => 'Şantiye Testi Yeni Ad', 'status' => 'completed'],
                'b' => ['id' => null, 'name' => 'Şantiye Testi Yeşilyurt', 'status' => 'active'],
            ])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame(['Şantiye Testi Yeni Ad', 'completed'], [$old->fresh()->name, $old->fresh()->status]);
        $this->assertNull(Project::find($unused->id), 'kaydı olmayan silinir');
        $this->assertTrue(Project::where('party_id', $this->ahmet->id)->where('name', 'Şantiye Testi Yeşilyurt')->exists());
    }

    public function test_deleting_site_with_records_moves_them_to_general_and_logs_each(): void
    {
        $site = $this->site('Şantiye Testi Silinecek', $this->ahmet);
        $sale = Sale::create(['party_id' => $this->ahmet->id, 'project_id' => $site->id, 'sale_date' => now(), 'manual_amount' => 85000]);
        $sale->rebuildFromLines([]);
        $entry = PartyLedgerEntry::where('sale_id', $sale->id)->first();
        $balance = (float) PartyLedgerEntry::where('party_id', $this->ahmet->id)->sum('amount');
        $this->assertSame(['Satış' => 1, 'Hesap hareketi' => 1], SiteProjects::usage($site->id));

        SiteProjects::sync($this->ahmet, []);

        $this->assertNull(Project::find($site->id));
        $this->assertNull($sale->fresh()->project_id);
        $this->assertNull($entry->fresh()->project_id);
        $this->assertSame($balance, (float) PartyLedgerEntry::where('party_id', $this->ahmet->id)->sum('amount'), 'bakiye değişmez');
        $this->assertGreaterThan(0, $balance);
        $this->assertTrue(ActivityLog::where('subject_type', $sale->activityType())->where('subject_id', $sale->id)->where('event', 'updated')->exists(),
            'Genel\'e geçen kayıt İşlem Geçmişi\'nde');
    }

    public function test_site_with_old_contract_is_not_deleted(): void
    {
        $site = $this->site('Şantiye Testi Sözleşmeli', $this->ahmet);
        Contract::withoutGlobalScopes()->create(['project_id' => $site->id, 'party_id' => $this->ahmet->id, 'title' => 'Şantiye Testi Sözleşme',
            'contract_type' => 'supplier', 'direction' => 'purchase', 'total_amount' => 1000, 'status' => 'active', 'contract_date' => now()]);

        try {
            SiteProjects::sync($this->ahmet, []);
            $this->fail('silinmemeliydi');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('silinemez', collect($e->errors())->flatten()->first());
        }
        $this->assertNotNull(Project::find($site->id));
    }

    public function test_whatsapp_sales_only_asks_only_this_customers_sites_and_never_on_costs(): void
    {
        $a1 = $this->site('Şantiye Testi WA Barbaros', $this->ahmet);
        $a2 = $this->site('Şantiye Testi WA Yeşilyurt', $this->ahmet);
        $m1 = $this->site('Şantiye Testi WA Mehmet', $this->mehmet);

        // Gider / alış: sorulmaz, adı geçse de yere yazılmaz.
        $expense = ProjectChoice::prepare(['kind' => 'expense', 'amount' => 500, 'project_id' => $a1->id], self::PHONE);
        $this->assertNull($expense['project_id']);
        $this->assertArrayNotHasKey('project_needed', $expense);
        $this->assertSame([], ProjectChoice::lines($expense));

        // Şantiyesi olmayan müşteri: soru yok, Genel.
        $none = ProjectChoice::prepare(['kind' => 'sale', 'party_id' => Party::create(['name' => 'Şantiye Testi Şantiyesiz'])->id, 'amount' => 1000], self::PHONE);
        $this->assertEmpty($none['project_id'] ?? null);
        $this->assertArrayNotHasKey('project_needed', $none);

        // İki şantiyeli müşteri: yalnız onunkiler + Genel; başka müşterinin şantiyesi seçilmişse bırakılır.
        $sale = ProjectChoice::prepare(['kind' => 'sale', 'party_id' => $this->ahmet->id, 'amount' => 1000, 'project_id' => $m1->id], self::PHONE);
        $this->assertTrue($sale['project_needed']);
        $menu = implode("\n", ProjectChoice::lines($sale));
        $this->assertStringContainsString('Şantiye Testi WA Barbaros', $menu);
        $this->assertStringContainsString('Şantiye Testi WA Yeşilyurt', $menu);
        $this->assertStringNotContainsString('Şantiye Testi WA Mehmet', $menu);
        $this->assertStringContainsString('Genel', $menu);
        $this->assertSame($a2->id, ProjectChoice::choose($sale, 2)['project_id']);

        // Tek şantiye de kendiliğinden seçilmez.
        $one = ProjectChoice::prepare(['kind' => 'sale', 'party_id' => $this->mehmet->id, 'amount' => 1000], self::PHONE);
        $this->assertTrue($one['project_needed']);
    }

    public function test_default_mode_whatsapp_unchanged(): void
    {
        $this->mode(FeatureSettings::PLACE_SCOPE_ALL);
        $this->site('Şantiye Testi Her İşte', null);
        $expense = ProjectChoice::prepare(['kind' => 'expense', 'amount' => 500], self::PHONE);
        $this->assertTrue($expense['project_needed'], 'her işte: giderde sorulur (22.10)');
    }
}
