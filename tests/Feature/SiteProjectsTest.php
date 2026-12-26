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
        $this->kamuran();
        $this->actingAs(User::factory()->create());
        $this->ahmet = Party::create(['name' => 'Şantiye Testi Ahmet İnşaat']);
        $this->mehmet = Party::create(['name' => 'Şantiye Testi Mehmet Yapı']);
    }

    /** Hub'da açıkça kaydedilmiş ayar (26.12). */
    private function mode(string $sale, array $ask, string $profile = 'trade', array $mods = []): void
    {
        config(['modules' => ModuleProfiles::resolve($profile, ['smart_assistant' => true, 'projects' => true, 'report_project' => true, 'dashboard' => true] + $mods),
            'app.profile' => $profile, 'app.project_label' => 'Şantiye', 'app.place_scope' => null,
            'app.place_sale_mode' => null, 'app.place_sale' => $sale, 'app.place_ask' => $ask]);
    }

    /** Yen Yapı: satışta müşterinin şantiyesi, WhatsApp alış / giderde sormaz. */
    private function kamuran(): void
    {
        $this->mode(FeatureSettings::PLACE_SALE_CUSTOMER, ['sale' => true, 'purchase' => false, 'expense' => false]);
    }

    private function own(): void
    {
        $this->mode(FeatureSettings::PLACE_SALE_EVERY, ['sale' => true, 'purchase' => true, 'expense' => true]);
    }

    /** Ayarı hiç kaydedilmemiş (bugünkü) firma: davranış paket + eski anahtarlardan türetilir. */
    private function legacy(string $profile, array $mods = []): void
    {
        config(['modules' => ModuleProfiles::resolve($profile, ['smart_assistant' => true, 'projects' => true, 'expenses' => true] + $mods),
            'app.profile' => $profile, 'app.project_label' => 'Şantiye', 'app.place_scope' => null,
            'app.place_sale_mode' => null, 'app.place_sale' => null, 'app.place_ask' => null]);
    }

    private function site(string $name, ?Party $party, string $status = 'active'): Project
    {
        return Project::create(['name' => $name, 'party_id' => $party?->id, 'status' => $status]);
    }

    public function test_hub_form_saves_whatsapp_questions_and_sale_mode(): void
    {
        $form = ['feat_places' => true, 'feat_stock' => true, 'feat_land_share' => true, 'place_sale' => 'customer',
            'place_ask_purchase' => false, 'place_ask_expense' => false];
        $s = HubFirm::settingsFromFeaturesForm($form);
        $this->assertSame('customer', $s['place_sale'], 'Hisse / Emlak açıkken de seçilir');
        $this->assertSame(['sale' => true, 'purchase' => false, 'expense' => false], $s['place_ask']);
        $this->assertFalse($s['features']['place_cost'], 'alışta sormuyorsa ürünlü alış yere yazılmaz');
        $this->assertTrue(HubFirm::settingsFromFeaturesForm(['feat_places' => true, 'feat_stock' => true, 'place_ask_purchase' => true])['features']['place_cost'],
            'çiftlik: stok + alışta sor = ürünlü alış da yere');
        $this->assertFalse(HubFirm::settingsFromFeaturesForm(['feat_places' => true, 'place_sale' => 'none'])['place_ask']['sale']);

        $data = (new HubFirm(['settings' => $s]))->featuresFormData();
        $this->assertSame(['customer', false, false], [$data['place_sale'], $data['place_ask_purchase'], $data['place_ask_expense']]);
    }

    /** Hub'da gördüğün = davranış: kaydedilmemiş firmalar paketten, 26.12 sabah kaydedilenler o ayardan (Akkuş / Yıldız / müteahhit kararıyla). */
    public function test_existing_firms_are_shown_with_their_current_behaviour(): void
    {
        $form = fn (array $settings) => (new HubFirm(['settings' => $settings]))->featuresFormData();
        $pick = fn (array $d) => [$d['place_sale'], $d['place_ask_purchase'], $d['place_ask_expense']];

        $this->assertSame(['every', true, true], $pick($form(['profile' => 'muteahhit', 'features' => ['places' => true, 'expenses' => true]])), 'Kent / Kaya');
        $this->assertSame(['every', true, true], $pick($form(['profile' => 'muteahhit', 'features' => ['places' => true, 'expenses' => true],
            'place_ask' => ['sale' => true, 'purchase' => true, 'expense' => true], 'place_sale_mode' => 'own'])), 'Muhasebe (sabah kaydetti)');
        $this->assertSame(['every', true, true], $pick($form(['profile' => 'trade', 'features' => ['places' => true, 'stock' => true, 'place_cost' => true]])), 'Çiftlik');
        $this->assertSame(['cash', false, true], $pick($form(['profile' => 'trade', 'features' => ['places' => true, 'stock' => true]])), 'Akkuş');
        $this->assertSame(['none', false, false], $pick($form(['profile' => 'mimar', 'features' => ['places' => true, 'land_share' => true],
            'place_ask' => ['sale' => false, 'purchase' => false, 'expense' => false], 'place_sale_mode' => 'customer'])), 'Yıldız (sabah kaydetti)');
        $this->assertSame(['customer', false, false], $pick($form(['profile' => 'trade', 'features' => ['places' => true, 'stock' => true],
            'place_ask' => ['sale' => true, 'purchase' => false, 'expense' => false], 'place_sale_mode' => 'customer'])), 'Yen Yapı (sabah kaydetti)');
        $this->assertSame('customer', $pick($form(['profile' => 'trade', 'place_scope' => 'sales', 'features' => ['places' => true]]))[0], '25.12 yalnız satışta');
    }

    public function test_panel_always_shows_place_menu_hidden_only_for_customer_site_firm(): void
    {
        $this->assertTrue(Features::places(), 'panelde yer kutusu Yerler açıksa hep');
        $this->assertTrue(Features::placeSaleCustomer());
        $this->assertFalse(ProjectResource::shouldRegisterNavigation(), 'Kamuran: şantiyeler müşteri sayfasında');
        $this->assertTrue(ProjectResource::canAccess(), 'eski bağlantılar açılır');
        $this->assertTrue(Features::placeReports(), 'Raporlar kendi anahtarı');

        $this->mode(FeatureSettings::PLACE_SALE_CUSTOMER, ['sale' => true, 'purchase' => false, 'expense' => false], 'mimar', ['land_share' => true]);
        $this->assertTrue(ProjectResource::shouldRegisterNavigation(), 'Hisse / Emlak için menü kalır');

        $this->own();
        $this->assertFalse(Features::placeSaleCustomer());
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

        $this->own();
        $this->assertArrayHasKey($a1->id, SiteProjects::saleOptions($this->ahmet->id), 'kendi yerlerim: bugünkü gibi müşterinin projeleri');
        $noProject = Party::create(['name' => 'Şantiye Testi Projesiz'])->id;
        $this->assertArrayHasKey($general->id, SiteProjects::saleOptions($noProject), 'projesi yoksa hepsi');
        $done = $this->site('Şantiye Testi Ortak Bitti', null, 'completed');
        $this->assertArrayNotHasKey($done->id, SiteProjects::saleOptions($noProject), 'tamamlanan yeni satışta çıkmaz (26.12)');
        $this->assertArrayHasKey($done->id, SiteProjects::saleOptions($noProject, $done->id), 'eski kayıttaki seçili kalır');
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

    private function proposeSale(Party $party, array $extra = []): array
    {
        \App\Models\WhatsappPendingExpense::where('phone', self::PHONE)->update(['status' => 'superseded']);

        return \App\Services\Agent\Ops\AgentProposal::propose(self::PHONE, [['type' => 'record', 'entry' => ['kind' => 'sale', 'party_id' => $party->id,
            'amount' => 85000, 'paid' => false, 'description' => 'Boya'] + $extra]], 'test');
    }

    /** Asıl yol (ajan): şantiyesi olan müşteride soru engeller — kart sessizce Genel'le çıkmaz; şantiyesizde direkt kart. */
    public function test_agent_path_asks_site_for_customer_with_sites(): void
    {
        $this->site('Şantiye Testi Ajan Barbaros', $this->ahmet);
        $m = $this->site('Şantiye Testi Ajan Mehmet', $this->mehmet);

        $p = $this->proposeSale($this->ahmet);
        $this->assertFalse($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $text = json_encode($p, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Hangi şantiye', $text);
        $this->assertStringContainsString('Şantiye Testi Ajan Barbaros', $text);
        $this->assertStringNotContainsString('Şantiye Testi Ajan Mehmet', $text, 'yalnız bu müşterinin şantiyeleri');

        $this->assertTrue($this->proposeSale($this->ahmet, ['no_project' => true])['ok'], '"genel" dedi → kart');
        $this->assertTrue($this->proposeSale(Party::create(['name' => 'Şantiye Testi Ajan Şantiyesiz']))['ok'], 'şantiyesi yok → direkt Genel');
        $this->assertTrue($this->proposeSale($this->mehmet, ['project_id' => $m->id])['ok'], 'şantiye seçildi → kart');
    }

    public function test_plus_in_own_mode_does_not_bind_place_to_customer(): void
    {
        $this->own();
        Livewire::test(\App\Filament\Resources\Sales\Pages\CreateSale::class)
            ->fillForm(['party_id' => $this->ahmet->id])
            ->callAction(\Filament\Actions\Testing\TestAction::make('createOption')->schemaComponent('project_id'), ['name' => 'Şantiye Testi Yeni Şube'])
            ->assertHasNoActionErrors();
        $this->assertNull(Project::where('name', 'Şantiye Testi Yeni Şube')->sole()->party_id, 'şube müşterinin değil');
    }

    /** Akkuş (eski ayar): alışta şube sorulmaz — ürünlü de ürünsüz de; satış / gider eskisi gibi. */
    public function test_bakery_purchase_not_asked_expense_still_asked(): void
    {
        $this->legacy('trade', ['stock' => true]);
        $branch = $this->site('Şantiye Testi Şube A', null);
        $this->site('Şantiye Testi Şube B', null);

        $plain = ProjectChoice::prepare(['kind' => 'purchase', 'amount' => 500, 'party_id' => $this->mehmet->id, 'project_id' => $branch->id], self::PHONE);
        $this->assertNull($plain['project_id'], 'ürünsüz alış da Genel');
        $this->assertArrayNotHasKey('project_needed', $plain);
        $this->assertTrue(ProjectChoice::prepare(['kind' => 'expense', 'amount' => 500], self::PHONE)['project_needed'], 'giderde sorulur');
        $this->assertFalse(Features::placeCost(), 'ürünlü alış ortak stok');
    }

    /** Yıldız (Sorma): WhatsApp satışta / alışta hiç sormaz, AI yer verse de Genel. */
    public function test_architect_none_never_asks(): void
    {
        $this->mode(FeatureSettings::PLACE_SALE_NONE, ['sale' => false, 'purchase' => false, 'expense' => false], 'mimar', ['land_share' => true]);
        $p = $this->site('Şantiye Testi Erol Projesi', $this->ahmet);
        $sale = ProjectChoice::prepare(['kind' => 'sale', 'party_id' => $this->ahmet->id, 'amount' => 30000, 'project_id' => $p->id], self::PHONE);
        $this->assertNull($sale['project_id']);
        $this->assertArrayNotHasKey('project_needed', $sale);
        $this->assertTrue($this->proposeSale($this->ahmet)['ok']);
    }

    /** Akkuş (Yalnız kasa satışında): veresiyede sorulmaz, kişisiz peşin satışta sorulur. */
    public function test_cash_mode_asks_only_on_till_sale(): void
    {
        $this->mode(FeatureSettings::PLACE_SALE_CASH, ['sale' => true, 'purchase' => false, 'expense' => true], 'trade', ['stock' => true]);
        $this->site('Şantiye Testi Şube K1', null);
        $this->site('Şantiye Testi Şube K2', null);
        $this->assertTrue($this->proposeSale($this->ahmet)['ok'], 'veresiye: soru yok');
        $till = ProjectChoice::prepare(['kind' => 'trade_sale', 'paid' => true, 'amount' => 12000], self::PHONE);
        $this->assertTrue($till['project_needed']);
        $this->assertNotNull(ProjectChoice::blocker($till), 'kasa şubesiz kaydedilmez');
    }

    /** Müteahhit (Her satışta): satışta sorulur; müşterinin son projesi kartta açıkça önerilir; hiç proje yoksa adı istenir. */
    public function test_every_sale_asks_and_shows_suggestion(): void
    {
        $this->mode(FeatureSettings::PLACE_SALE_EVERY, ['sale' => true, 'purchase' => true, 'expense' => true], 'muteahhit');
        \App\Models\Project::query()->update(['status' => 'cancelled']); // yerel denemedeki projeler karışmasın (geri alınır)
        $this->assertStringContainsString('Adını yaz, yeni açılır', json_encode($this->proposeSale($this->ahmet), JSON_UNESCAPED_UNICODE), 'proje yokken adı');

        $a = $this->site('Şantiye Testi Çamlık', null);
        $this->site('Şantiye Testi Fatih', null);
        $p = $this->proposeSale($this->ahmet);
        $this->assertFalse($p['ok']);
        $this->assertStringContainsString('Hangi şantiye', json_encode($p, JSON_UNESCAPED_UNICODE));

        PartyLedgerEntry::create(['party_id' => $this->ahmet->id, 'entry_date' => now()->subDay(), 'type' => 'satis', 'amount' => 1000, 'project_id' => $a->id]);
        $p = $this->proposeSale($this->ahmet);
        $this->assertTrue($p['ok'], json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Şantiye Testi Çamlık', $p['card'], 'öneri kartta görünür (sessiz değil)');
        $this->assertTrue($this->proposeSale($this->mehmet, ['no_project' => true])['ok'], '"genel" → kart');
    }

    /** Müteahhit (eski ayar): bugünkü gibi alış ve giderde her seferinde sorar. */
    public function test_contractor_unchanged(): void
    {
        $this->legacy('muteahhit');
        $this->site('Şantiye Testi Her İşte', null);
        $this->assertTrue(ProjectChoice::prepare(['kind' => 'expense', 'amount' => 500], self::PHONE)['project_needed']);
        $this->assertTrue(ProjectChoice::prepare(['kind' => 'purchase', 'amount' => 500, 'party_id' => $this->mehmet->id], self::PHONE)['project_needed']);
    }
}
