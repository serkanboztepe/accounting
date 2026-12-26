<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Party;
use App\Models\Project;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Müşterinin şantiyeleri (25.12, Yen Yapı): satışta seçilen / anında açılan yer, müşteri sayfasındaki "Şantiyeler" penceresi.
 * Yeni tablo yok — projects (name, party_id, status) ve kayıtların project_id'si. "Genel" = project_id NULL.
 *
 * Silme: şantiyeye bağlı kayıt yoksa silinir; varsa kayıtlar Genel'e geçer (her biri İşlem Geçmişi'ne), sonra şantiye silinir.
 * Eski sözleşme / sözleşme teslimatı / hisse çalışması varsa silinmez (veritabanı onları şantiyeyle birlikte silerdi).
 */
final class SiteProjects
{
    /** Şantiye silinince Genel'e geçen kayıtlar (veritabanında project_id SET NULL olanlar). */
    private const MOVABLE = [
        'Satış'            => \App\Models\Sale::class,
        'Satış iadesi'     => \App\Models\SaleReturn::class,
        'Hesap hareketi'   => \App\Models\PartyLedgerEntry::class,
        'Alış'             => \App\Models\Purchase::class,
        'Alış iadesi'      => \App\Models\PurchaseReturn::class,
        'Gider'            => \App\Models\Expense::class,
        'Stok hareketi'    => \App\Models\StockMovement::class,
        'Anlaşma'          => \App\Models\Agreement::class,
        'Çek'              => \App\Models\Check::class,
        'Teklif'           => \App\Models\Quote::class,
        'Hatırlatma'       => \App\Models\Reminder::class,
        'Emlak beyanı'     => \App\Models\PropertyTaxProject::class,
    ];

    /** Şantiyeyle birlikte veritabanında silinen eski kayıtlar — varsa şantiye silinmez. */
    private const BLOCKING = [
        'Sözleşme'            => \App\Models\Contract::class,
        'Sözleşme teslimatı'  => \App\Models\ContractDelivery::class,
        'Hisse çalışması'     => \App\Models\LandShareStudy::class,
    ];

    public const OPEN = ['draft', 'active'];

    public const STATUS_LABELS = ['active' => 'Aktif', 'completed' => 'Tamamlandı', 'draft' => 'Taslak', 'cancelled' => 'İptal'];

    /**
     * Satış ekranındaki seçenekler. Yalnız satışta: o müşterinin açık şantiyeleri (müşteri yoksa hiç). Her işte: bugünkü gibi —
     * müşterinin projeleri varsa onlar, yoksa hepsi. Seçili olan (kapanmış olsa da) listede kalır.
     *
     * @return array<int, string>
     */
    public static function saleOptions(?int $partyId, mixed $selected = null): array
    {
        if (Features::placeSaleCustomer()) {
            $query = Project::query()->where('party_id', $partyId ?: 0)->whereIn('status', self::OPEN);
        } else {
            // Tamamlanan / iptal yer yeni satışta listelenmez (26.12, "Tamamlandı dedim hâlâ çıkıyor"); eski kayıttaki seçili kalır.
            $query = Project::query()->whereIn('status', self::OPEN);
            if ($partyId && Project::where('party_id', $partyId)->exists()) {
                $query->where('party_id', $partyId);
            }
        }
        $options = $query->orderBy('name')->pluck('name', 'id')->all();
        if ($selected && ! isset($options[(int) $selected]) && ($p = Project::find((int) $selected))) {
            $options[$p->id] = $p->name;
        }

        return $options;
    }

    /** Satışta / pencerede açılan şantiye: aynı müşteride aynı adda açık şantiye varsa o (çift açılmaz). */
    public static function open(string $name, ?int $partyId): Project
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => Labels::project() . ' adı boş olamaz.']);
        }
        $same = Project::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($partyId, fn ($q) => $q->where('party_id', $partyId), fn ($q) => $q->whereNull('party_id'))
            ->whereIn('status', self::OPEN)->first();

        return $same ?? Project::create(['name' => $name, 'party_id' => $partyId, 'status' => 'active']);
    }

    /** @return Collection<int, Project> */
    public static function forParty(Party $party): Collection
    {
        return Project::where('party_id', $party->id)->orderByRaw("status in ('completed', 'cancelled')")->orderBy('name')->get();
    }

    /**
     * Şantiyeye bağlı kayıtlar: ['Satış' => 2, …]. $blocking: yalnız silmeyi engelleyenler.
     *
     * @return array<string, int>
     */
    public static function usage(int $projectId, bool $blocking = false): array
    {
        $out = [];
        foreach ($blocking ? self::BLOCKING : self::MOVABLE as $label => $class) {
            $n = $class::withoutGlobalScopes()->where('project_id', $projectId)->count();
            if ($n > 0) {
                $out[$label] = $n;
            }
        }

        return $out;
    }

    /** "2 satış, 1 hesap hareketi" */
    public static function usageText(array $usage): string
    {
        return collect($usage)->map(fn (int $n, string $label) => $n . ' ' . mb_strtolower($label))->implode(', ');
    }

    /** Satışlarının toplamı (uyarıda gösterilir). */
    public static function salesTotal(int $projectId): float
    {
        return (float) \App\Models\Sale::withoutGlobalScopes()->where('project_id', $projectId)->sum('total_amount');
    }

    /**
     * Şantiyeyi sil: bağlı kayıtlar Genel'e geçer (her biri İşlem Geçmişi'ne), bakiye değişmez. Eski sözleşme / hisse kaydı varsa reddedilir.
     */
    public static function delete(Project $project): void
    {
        if ($block = self::usage($project->id, blocking: true)) {
            throw ValidationException::withMessages(['sites' => $project->name . ' silinemez: ' . self::usageText($block)
                . ' var (şantiyeyle birlikte silinirdi). "Tamamlandı" yapabilirsin.']);
        }
        DB::transaction(function () use ($project): void {
            foreach (self::MOVABLE as $class) {
                /** @var class-string<Model> $class */
                $query = $class::withoutGlobalScopes()->where('project_id', $project->id);
                if ((clone $query)->exists()) {
                    ActivityLog::updateQuery($query, ['project_id' => null]);
                }
            }
            $project->delete();
        });
    }

    /**
     * Müşteri sayfası "Şantiyeler" penceresi → kayıt. Satır: id?, name, status. Listeden çıkarılan şantiye silinir (delete kuralı).
     *
     * @param  array<int|string, array{id?: mixed, name?: mixed, status?: mixed}>  $rows
     */
    public static function sync(Party $party, array $rows): void
    {
        $keep = [];
        $names = [];
        foreach ($rows as $row) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) ($row['name'] ?? '')));
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name);
            if (isset($names[$key])) {
                throw ValidationException::withMessages(['sites' => $name . ' iki kez yazılmış.']);
            }
            $names[$key] = true;
            $keep[] = ['id' => ! empty($row['id']) ? (int) $row['id'] : null, 'name' => $name,
                'status' => array_key_exists((string) ($row['status'] ?? ''), self::STATUS_LABELS) ? (string) $row['status'] : 'active'];
        }

        DB::transaction(function () use ($party, $keep): void {
            $existing = Project::where('party_id', $party->id)->get()->keyBy('id');
            $kept = collect($keep)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
            foreach ($existing as $id => $project) {
                if (! in_array((int) $id, $kept, true)) {
                    self::delete($project);
                }
            }
            foreach ($keep as $row) {
                if ($row['id'] && ($project = $existing->get($row['id']))) {
                    $project->fill(['name' => $row['name'], 'status' => $row['status']]);
                    if ($project->isDirty()) {
                        $project->save();
                    }
                } elseif (! $row['id']) {
                    Project::create(['name' => $row['name'], 'party_id' => $party->id, 'status' => $row['status']]);
                }
            }
        });
    }
}
