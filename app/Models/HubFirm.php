<?php

namespace App\Models;

use App\Support\FeatureSettings;
use App\Support\HubSignature;
use App\Support\ModuleProfiles;
use App\Tenancy\Tenancy;
use App\Tenancy\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Hub firması. İki tür:
 *  - Tek paneldeki firma (database dolu): veritabanı bu uygulamada, ayarları burada (settings).
 *  - Ayrı kurulumlu firma (url dolu): mesajlar HTTP ile o kuruluma iletilir (eski düzen / müşteri sunucusu).
 */
class HubFirm extends Model
{
    use UsesCentralConnection;

    protected $fillable = ['name', 'database', 'db_username', 'db_password', 'db_ro_username', 'db_ro_password', 'settings', 'url', 'secret', 'is_active',
        'plan', 'plan_amount', 'plan_started_on', 'plan_day', 'trial_ends_on', 'suspended_at'];

    protected $hidden = ['secret', 'db_password', 'db_ro_password'];

    protected $casts = [
        'is_active'   => 'boolean',
        'settings'    => 'array',
        'db_password' => 'encrypted',
        'db_ro_password' => 'encrypted', // ajan asistanın salt-okur kullanıcısı (ReadOnlyDb)
        'plan_amount' => 'float',
        'plan_started_on' => 'date',
        'trial_ends_on' => 'date',
        'suspended_at' => 'datetime',
    ];

    /** Firma ayarları varsayılanları (hub ekranında boş bırakılanlar). */

    public const DEFAULT_SETTINGS = [
        'profile'             => null,  // mimar | muteahhit | trade | alacak_verecek — yeni düzende kutulardan türetilir (FeatureSettings::deriveProfile)
        'modules'             => [],    // ESKİ düzen: anahtar => bool; olmayan = profile bırak (çevrilmemiş firma)
        'features'            => null,  // YENİ düzen (26.10): saklı kutular — doluysa modüller buradan (FeatureSettings)
        'assistant'           => null,
        'legacy'              => null,
        'cari_lock'           => false,
        'cari_lock_minutes'   => 5,
        'check_reminder_days' => [1, 0], // kullanıcı 19.12: herkese bir gün önce + vade günü
        'project_label'       => null,  // "Proje" / "Şube" / serbest; boş = sektöre göre (Labels::project)
        'agreement_direction' => null,  // anlaşma yönü: purchase | sale | both; boş = both (FeatureSettings::AGREEMENT_*)
        'party_groups'        => null,  // kişi grupları: trade | personal; boş = trade (FeatureSettings::PARTY_GROUPS_*)
        'place_scope'         => null,  // ESKİ (25.12): all | sales — yalnız place_ask boşken eski davranışı türetmek için okunur
        'place_ask'           => null,  // 26.12: WhatsApp'ta yer sorulan kayıtlar {sale, purchase, expense}; boş = eski davranıştan
        'place_sale_mode'     => null,  // ESKİ (26.12 sabah): own | customer — yalnız place_sale boşken okunur
        'place_sale'          => null,  // 26.12: satışta none | cash | every | customer (FeatureSettings::PLACE_SALE_*); boş = eskiden türetilir
        'sector'              => null,  // işletme türü (config/sectors.php) — asistan karşısındakinin işini bilsin; paketten ayrı
        'business_note'       => null,  // tek satır işletme notu ("çoğunlukla vadeli çekle öder")
        'personal_budget'     => false, // 01.01.2027: kişisel hesap — "Aylık Durum" (gelir − gider) ekranı + WhatsApp dönem cevabı (PersonalBudget)
    ];

    protected static function booted(): void
    {
        // Pasif firma deploy'da güncellenmez (tenants:migrate yalnız aktifler) — yeniden aktif edilince veritabanı eksik kolonla
        // kalıyordu. Aktif edildiği an migration + kullanıcı eşitlemesi; başarısızsa kaydedilir, hub'ı durdurmaz.
        static::updated(function (HubFirm $firm) {
            if ($firm->wasChanged('is_active') && $firm->is_active && $firm->isLocal()) {
                try {
                    \App\Tenancy\FirmProvisioner::migrate($firm);
                    \App\Tenancy\FirmProvisioner::syncUsers($firm);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });

        // Ayarlar'dan "Aktif" açılırsa ödeme durdurması da kalkar (durdurulmuş ama aktif firma olmasın).
        static::saving(function (HubFirm $firm) {
            if ($firm->isDirty('is_active') && $firm->is_active) {
                $firm->suspended_at = null;
            }
        });

        // Abonelik / durdurma değişince kapanmış ayların raporu yeniden hesaplansın.
        static::saved(function (HubFirm $firm) {
            if ($firm->wasChanged(['plan', 'plan_amount', 'plan_started_on', 'plan_day', 'is_active', 'suspended_at'])) {
                HubLedgerEntry::bumpReport();
            }
        });

        static::creating(function (HubFirm $firm) {
            if ($firm->url) {
                $firm->secret = $firm->secret ?: Str::random(48);
                $firm->url = rtrim($firm->url, '/');
            }
        });
    }

    public function phones(): HasMany
    {
        return $this->hasMany(HubPhone::class);
    }

    public function messageLogs(): HasMany
    {
        return $this->hasMany(HubMessageLog::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(HubLedgerEntry::class, 'hub_firm_id')->where('kind', HubLedgerEntry::PAYMENT);
    }

    public function users(): HasMany
    {
        return $this->hasMany(FirmUser::class);
    }

    /** Veritabanı bu uygulamada mı (tek panel), yoksa ayrı kurulumda mı? */
    public function isLocal(): bool
    {
        return filled($this->database);
    }

    /** @return array{profile: ?string, modules: array<string,bool>, cari_lock: bool, cari_lock_minutes: int, check_reminder_days: list<int>} */
    public function settingsWithDefaults(): array
    {
        $s = array_merge(self::DEFAULT_SETTINGS, array_filter((array) $this->settings, fn ($v) => $v !== null));

        return [
            'profile'             => $s['profile'] ?: null,
            'modules'             => array_map('boolval', array_filter((array) $s['modules'], fn ($v) => $v !== null)),
            'cari_lock'           => (bool) $s['cari_lock'],
            'cari_lock_minutes'   => max(1, (int) $s['cari_lock_minutes']),
            'check_reminder_days' => array_values(array_map('intval', (array) $s['check_reminder_days'])),
            'project_label'       => is_string($s['project_label'] ?? null) && trim($s['project_label']) !== '' ? trim($s['project_label']) : null,
            'agreement_direction' => in_array($s['agreement_direction'] ?? null, FeatureSettings::AGREEMENT_DIRECTIONS, true)
                ? $s['agreement_direction'] : FeatureSettings::AGREEMENT_BOTH,
            'party_groups'        => in_array($s['party_groups'] ?? null, FeatureSettings::PARTY_GROUPS, true)
                ? $s['party_groups'] : FeatureSettings::PARTY_GROUPS_TRADE,
            'place_scope'         => in_array($s['place_scope'] ?? null, FeatureSettings::PLACE_SCOPES, true)
                ? $s['place_scope'] : FeatureSettings::PLACE_SCOPE_ALL,
            'place_ask'           => is_array($s['place_ask'] ?? null)
                ? collect(FeatureSettings::PLACE_ASK_GROUPS)->mapWithKeys(fn ($l, $k) => [$k => (bool) ($s['place_ask'][$k] ?? false)])->all() : null,
            'place_sale_mode'     => in_array($s['place_sale_mode'] ?? null, [FeatureSettings::PLACE_SALE_OWN, FeatureSettings::PLACE_SALE_CUSTOMER], true) ? $s['place_sale_mode'] : null,
            'place_sale'          => in_array($s['place_sale'] ?? null, FeatureSettings::PLACE_SALE_MODES, true) ? $s['place_sale'] : null,
            'sector'              => array_key_exists((string) ($s['sector'] ?? ''), (array) config('sectors')) ? $s['sector'] : null,
            'business_note'       => is_string($s['business_note'] ?? null) && trim($s['business_note']) !== '' ? mb_substr(trim($s['business_note']), 0, 300) : null,
            'personal_budget'     => (bool) ($s['personal_budget'] ?? false),
            'features'            => is_array($s['features'] ?? null) ? FeatureSettings::normalizeFeatures($s['features']) : null,
            'assistant'           => is_array($s['assistant'] ?? null) ? array_map('boolval', $s['assistant']) : null,
            'legacy'              => is_array($s['legacy'] ?? null) ? array_map('boolval', $s['legacy']) : null,
        ];
    }

    /** Firmanın bugün açık modülleri (config('modules')): yeni düzende saklı kutulardan, değilse paket + ezmeler. */
    public function resolvedModules(): array
    {
        $s = $this->settingsWithDefaults();

        return FeatureSettings::converted($s)
            ? FeatureSettings::toModules($s)
            : ModuleProfiles::resolve($s['profile'], $s['modules']);
    }

    /**
     * Hub "Özellikler" penceresi → saklı liste. Alanlar: feat_<kutu>, asst_<ayar>, legacy_<eski> (bool), project_label.
     * Paket adı kutulardan türetilir; eski "modules" ezmeleri silinir (artık kullanılmaz).
     */
    public function saveFeaturesForm(array $data): void
    {
        $this->update(['settings' => self::settingsFromFeaturesForm($data, (array) $this->settings)]);
    }

    /** Pencere verisi → settings (firma oluşturma da bunu kullanır). $base: korunacak diğer ayarlar. */
    public static function settingsFromFeaturesForm(array $data, array $base = []): array
    {
        $features = FeatureSettings::normalizeFeatures(collect(FeatureSettings::FEATURES)
            ->mapWithKeys(fn (string $k) => [$k => (bool) ($data["feat_{$k}"] ?? false)])->all());
        // 26.12: WhatsApp'ta yer sorulan kayıtlar + satışta hangi yerler. "Alışı yere yaz" (place_cost) artık ayrı anahtar değil:
        // stoklu firmada alışta yer soruluyorsa ürünlü alış da yere yazılır (çiftlik), sorulmuyorsa stok ortak (fırın).
        $sale = in_array($data['place_sale'] ?? null, FeatureSettings::PLACE_SALE_MODES, true) ? $data['place_sale'] : FeatureSettings::PLACE_SALE_EVERY;
        $ask = ['sale' => $sale !== FeatureSettings::PLACE_SALE_NONE, 'purchase' => (bool) ($data['place_ask_purchase'] ?? false),
            'expense' => (bool) ($data['place_ask_expense'] ?? false)];
        $features['place_cost'] = $features['places'] && $features['stock'] && $ask['purchase'];
        $label = in_array($data['project_label'] ?? null, FeatureSettings::PLACE_LABELS, true) ? $data['project_label'] : null;
        $days = array_filter(array_map('trim', explode(',', (string) ($data['check_reminder_days'] ?? ''))), 'strlen');

        return array_merge(self::DEFAULT_SETTINGS, $base, [
            'features'            => $features,
            'assistant'           => collect(FeatureSettings::ASSISTANT)->mapWithKeys(fn (string $k) => [$k => (bool) ($data["asst_{$k}"] ?? false)])->all(),
            'legacy'              => collect(FeatureSettings::LEGACY)->mapWithKeys(fn (string $k) => [$k => (bool) ($data["legacy_{$k}"] ?? false)])->all(),
            'modules'             => [],
            'project_label'       => $label,
            'agreement_direction' => in_array($data['agreement_direction'] ?? null, FeatureSettings::AGREEMENT_DIRECTIONS, true)
                ? $data['agreement_direction'] : FeatureSettings::AGREEMENT_BOTH,
            'party_groups'        => ! empty($data['personal_parties']) ? FeatureSettings::PARTY_GROUPS_PERSONAL : FeatureSettings::PARTY_GROUPS_TRADE,
            'place_scope'         => null,
            'place_ask'           => $ask,
            'place_sale_mode'     => null,
            'place_sale'          => $sale,
            'profile'             => FeatureSettings::deriveProfile($features, $label ?? 'Proje'),
            'cari_lock'           => (bool) ($data['cari_lock'] ?? false),
            'cari_lock_minutes'   => (int) (($data['cari_lock_minutes'] ?? null) ?: 5),
            'check_reminder_days' => array_values(array_unique(array_map('intval', $days))),
            'sector'              => array_key_exists((string) ($data['sector'] ?? ''), (array) config('sectors')) ? $data['sector'] : null,
            'business_note'       => mb_substr(trim((string) ($data['business_note'] ?? '')), 0, 300) ?: null,
            'personal_budget'     => (bool) ($data['personal_budget'] ?? false),
        ]);
    }

    /** Hub penceresinin başlangıç değerleri: çevrilmiş firmada saklı liste, değilse bugünkü durumdan çevrilmiş hali. */
    public function featuresFormData(): array
    {
        $s = $this->settingsWithDefaults();
        $saved = FeatureSettings::converted($s)
            ? ['features' => $s['features'], 'assistant' => (array) $s['assistant'], 'legacy' => (array) $s['legacy']]
            : FeatureSettings::fromModules(ModuleProfiles::resolve($s['profile'], $s['modules']));

        $data = [
            'project_label'       => $s['project_label'] ?? FeatureSettings::legacyPlaceLabel($s['profile']),
            'agreement_direction' => $s['agreement_direction'],
            'personal_parties'    => $s['party_groups'] === FeatureSettings::PARTY_GROUPS_PERSONAL,
            'sector'              => $s['sector'],
            'business_note'       => $s['business_note'],
            'personal_budget'     => $s['personal_budget'],
            'cari_lock'           => $s['cari_lock'],
            'cari_lock_minutes'   => $s['cari_lock_minutes'],
            'check_reminder_days' => implode(',', $s['check_reminder_days']),
        ];
        foreach ($saved['features'] as $k => $v) {
            $data["feat_{$k}"] = $v;
        }
        $stock = (bool) ($saved['features']['stock'] ?? false);
        $placeCost = (bool) ($saved['features']['place_cost'] ?? false);
        $ask = $s['place_ask'] ?? \App\Support\Features::legacyPlaceAsk($s['profile'], $s['place_scope'], $stock, $placeCost);
        $data['place_ask_purchase'] = $ask['purchase'];
        $data['place_ask_expense'] = $ask['expense'];
        $data['place_sale'] = $s['place_sale'] ?? \App\Support\Features::legacyPlaceSale($s['profile'], $s['place_scope'], $stock, $placeCost,
            $s['place_ask'], $s['place_sale_mode']);
        foreach (FeatureSettings::ASSISTANT as $k) {
            $data["asst_{$k}"] = (bool) ($saved['assistant'][$k] ?? false);
        }
        foreach (FeatureSettings::LEGACY as $k) {
            $data["legacy_{$k}"] = (bool) ($saved['legacy'][$k] ?? false);
        }

        return $data;
    }

    /**
     * Hub "Modüller" penceresinden gelen form → settings. Modül alanları mod_<anahtar>:
     * '' = sektöre göre (kaydedilmez), '1' açık, '0' kapalı.
     */
    public function saveSettingsForm(array $data): void
    {
        $modules = [];
        foreach (ModuleProfiles::KEYS as $key) {
            $v = (string) ($data["mod_{$key}"] ?? '');
            if ($v !== '') {
                $modules[$key] = $v === '1';
            }
        }

        $days = array_filter(array_map('trim', explode(',', (string) ($data['check_reminder_days'] ?? ''))), 'strlen');

        $this->update(['settings' => [
            'profile'             => ($data['profile'] ?? null) ?: null,
            'modules'             => $modules,
            'cari_lock'           => (bool) ($data['cari_lock'] ?? false),
            'cari_lock_minutes'   => (int) (($data['cari_lock_minutes'] ?? null) ?: 5),
            'check_reminder_days' => array_values(array_unique(array_map('intval', $days))),
            'project_label'       => trim((string) ($data['project_label'] ?? '')) ?: null,
            'sector'              => array_key_exists((string) ($data['sector'] ?? ''), (array) config('sectors')) ? $data['sector'] : null,
            'business_note'       => mb_substr(trim((string) ($data['business_note'] ?? '')), 0, 300) ?: null,
        ]]);
    }

    /** Çek hatırlatması alacak numaralar (hub'da "Hatırlatma" işaretli). */
    public function reminderPhones(): array
    {
        return $this->phones()
            ->where('is_active', true)
            ->where('receives_reminders', true)
            ->pluck('phone')
            ->all();
    }

    /** Bir andan bu yana AI maliyeti (bakiye takibi). Tek panelde doğrudan; ulaşılamazsa null. */
    public function aiCostSince(\Illuminate\Support\Carbon $since): ?float
    {
        if (! $this->isLocal()) {
            return null;
        }
        try {
            return Tenancy::run($this, fn () => (float) UsageLog::where('type', UsageLog::TYPE_AI)
                ->where('created_at', '>=', $since)->sum('cost_usd'));
        } catch (Throwable) {
            return null;
        }
    }

    /** Ay özeti (AI + şablon maliyeti). Tek panelde doğrudan; ayrı kurulumda imzalı istek. Ulaşılamazsa null. */
    public function fetchUsage(string $month): ?array
    {
        if ($this->isLocal()) {
            try {
                return Tenancy::run($this, fn () => UsageLog::monthSummary($month));
            } catch (Throwable) {
                return null;
            }
        }

        $params = ['month' => $month];

        try {
            $response = Http::timeout(8)
                ->withHeaders(HubSignature::headers($params, (string) $this->secret))
                ->get(rtrim((string) $this->url, '/') . '/hub/usage', $params);

            return $response->successful() ? $response->json() : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function webhookUrl(): string
    {
        return rtrim((string) $this->url, '/') . '/whatsapp/webhook';
    }
}
