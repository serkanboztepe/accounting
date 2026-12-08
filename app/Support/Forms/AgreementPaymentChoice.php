<?php

namespace App\Support\Forms;

use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Support\AgreementBalances;
use App\Support\Money;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * "Hangisi için?" — ödeme / tahsilat penceresinde açık liste (kullanıcı 26.10: hep sorsun, açılır kutu değil). Carinin
 * arşivlenmemiş anlaşması yoksa alan görünmez. Her seçeneğin yanında tutara göre sonuç cümlesi (AgreementBalances::sentence);
 * tutar alanı onBlur canlı olmalı ki cümleler güncellensin. Değer: anlaşma id'si ya da OTHER (anlaşma dışı).
 */
final class AgreementPaymentChoice
{
    public const OTHER = 'other';

    /** "Hepsi — en eski borçtan" (toplu ödeme, kullanıcı 08.12): tek satır, anlaşmalara gösterimde dağılır (AgreementBalances::spread). */
    public const ALL = 'all';

    /** Kullanıcı seçimi elle değiştirdiyse tutar değişince otomatik seçim yapılmaz. */
    public const MANUAL = 'agreement_choice_manual';

    /**
     * @param  Closure(Get): ?Party  $party
     * @param  Closure(Get): ?string|string  $ledgerType  ödeme / tahsilat tipi
     * @param  Closure(mixed $record): ?PartyLedgerEntry|null  $editing  kayıtlı ödemeyi bağlarken / düzenlerken o satır
     *         ($record = formun kaydı: cari sayfasında cari, Çekler ekranında çek)
     */
    public static function field(Closure $party, Closure|string $ledgerType, string $amountField = 'amount', ?Closure $editing = null, bool $withSpread = false): Radio
    {
        $choices = function (Get $get, mixed $record) use ($party, $ledgerType, $editing): array {
            $p = $party($get);
            $type = is_string($ledgerType) ? $ledgerType : $ledgerType($get);

            return $p && $type ? AgreementBalances::choices($p, $type, null, $editing ? $editing($record) : null) : [];
        };

        return Radio::make('agreement_choice')
            ->label('Hangisi için?')
            ->options(function (Get $get, mixed $record = null) use ($choices, $ledgerType, $amountField, $withSpread, $party, $editing): array {
                $type = is_string($ledgerType) ? $ledgerType : $ledgerType($get);
                $direction = $type ? AgreementBalances::directionFor($type) : null;
                $amount = Money::parse($get($amountField));
                $options = [];
                if ($withSpread && ($all = self::spreadOption($party($get), (string) $type, $amount, $editing ? $editing($record) : null)) !== null) {
                    $options[self::ALL] = $all;
                }
                foreach ($choices($get, $record) as $c) {
                    $options[$c['id'] ?? self::OTHER] = $c['label'] . ': ' . AgreementBalances::sentence($c['balance'], $amount, $direction);
                }

                return $options;
            })
            ->afterStateUpdated(fn (Set $set) => $set(self::MANUAL, true))
            ->visible(fn (Get $get, mixed $record = null): bool => $choices($get, $record) !== [])
            ->required(fn (Get $get, mixed $record = null): bool => $choices($get, $record) !== [])
            ->validationMessages(['required' => 'Hangi anlaşma için olduğunu seç.'])
            ->columnSpanFull();
    }

    /**
     * Ödeme Yaptım / Aldım / düzenle / Bağla: "Hepsi" seçeneği + elle seçim işareti. Tutar alanına afterStateUpdated ile
     * self::autoSelect bağlanmalı (pencere açılışı: self::initialChoice).
     */
    public static function fieldWithSpread(Closure $party, Closure|string $ledgerType, string $amountField = 'amount', ?Closure $editing = null): Group
    {
        return Group::make([
            Hidden::make(self::MANUAL)->default(false)->dehydrated(false),
            self::field($party, $ledgerType, $amountField, $editing, withSpread: true),
        ])->columnSpanFull();
    }

    /** "Hepsi — en eski borçtan başla: …" etiketi; seçenek yoksa null. */
    public static function spreadOption(?Party $party, string $ledgerType, float $amount, ?PartyLedgerEntry $editing = null): ?string
    {
        if (! $party || AgreementBalances::directionFor($ledgerType) === null) {
            return null;
        }
        $all = AgreementBalances::spreadChoice($party, $ledgerType, $editing);
        // Toplu kaydedilmiş satır düzenlenirken seçenek hep kalır (borçlu anlaşma 2'nin altına inmiş olsa da).
        if ($all === null && ! $editing?->spread) {
            return null;
        }
        $sale = AgreementBalances::directionFor($ledgerType) === \App\Models\Agreement::DIRECTION_SALE;
        $detail = match (true) {
            $amount > 0.009 => AgreementBalances::spreadPreview($party, $ledgerType, $amount, $editing),
            $all !== null => $all['count'] . ' kalemde toplam ' . AgreementBalances::money($all['balance']) . ($sale ? ' alacağın var' : ' borcun var'),
            default => '',
        };

        return 'Hepsi — en eski borçtan başla' . ($detail !== '' ? ': ' . $detail : '');
    }

    /**
     * Tutar yazılınca hazır seçim (kullanıcı 08.12): tutar tek bir anlaşmanın kalanına tam eşitse o anlaşma, değilse "Hepsi".
     * Kullanıcı seçimi elle değiştirdiyse ya da "Hepsi" seçeneği yoksa dokunmaz.
     */
    public static function autoSelect(Get $get, Set $set, ?Party $party, string $ledgerType, string $amountField = 'amount'): void
    {
        if ($get(self::MANUAL) || ! $party || AgreementBalances::spreadChoice($party, $ledgerType) === null) {
            return;
        }
        $amount = Money::parse($get($amountField));
        // Anlaşmalar önce, sonra "Diğer" (choices sırası); tam eşleşen kalem seçilir.
        $exact = collect(AgreementBalances::choices($party, $ledgerType))
            ->first(fn (array $c) => $amount > 0.009 && abs($c['balance'] - $amount) < 0.01);
        $set('agreement_choice', $exact ? (string) ($exact['id'] ?? self::OTHER) : self::ALL);
    }

    /** Pencere açılırken: "Hepsi" seçeneği varsa o seçili gelir (yoksa boş — bugünkü gibi seçilmesi istenir). */
    public static function initialChoice(?Party $party, string $ledgerType): ?string
    {
        return $party && AgreementBalances::spreadChoice($party, $ledgerType) !== null ? self::ALL : null;
    }

    public static function spreads(mixed $choice): bool
    {
        return $choice === self::ALL;
    }

    /** Formdaki seçim → agreement_id (diğer / hepsi / alan yok → null). Yalnız bu carinin anlaşması kabul edilir. */
    public static function agreementId(mixed $choice, ?int $partyId): ?int
    {
        if (blank($choice) || $choice === self::OTHER || $choice === self::ALL || ! $partyId) {
            return null;
        }

        return \App\Models\Agreement::where('party_id', $partyId)->whereKey((int) $choice)->value('id');
    }
}
