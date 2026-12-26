<?php

namespace App\Support\Forms;

use App\Support\Features;
use App\Support\Labels;
use App\Support\SiteProjects;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;

/**
 * Satış / tahsilat ekranındaki yer (şantiye) seçimi (25.12): boş = Genel; "+ Yeni" ile yalnız adı yazılıp açılır ve o
 * kayıttaki müşteriye bağlanır. Yalnız satışta modunda liste o müşterinin açık şantiyeleri.
 */
final class SiteSelect
{
    /** @param  Closure(Get): ?int  $partyId */
    public static function make(string $name, Closure $partyId, ?string $helper = null): Select
    {
        $label = Labels::project();

        return Select::make($name)
            ->label($label === 'Proje' ? 'Şantiye / Proje' : $label)
            ->options(fn (Get $get, $state) => SiteProjects::saleOptions(self::party($partyId, $get), $state))
            ->searchable()
            ->placeholder('Genel (' . mb_strtolower($label) . 'siz)')
            ->helperText($helper ?? (Features::placeSaleCustomer()
                ? 'Boş = Genel. Yalnız bu müşterinin ' . mb_strtolower(Labels::projects()) . 'i listelenir; yoksa "+" ile aç.'
                : 'İsteğe bağlı — boş = Genel.'))
            ->createOptionForm([
                TextInput::make('name')->label('Yeni ' . mb_strtolower($label) . ' adı')->required()->maxLength(255),
            ])
            ->createOptionModalHeading('Yeni ' . mb_strtolower($label))
            // Müşterinin şantiyesi modunda yeni şantiye o müşteriye bağlanır; kendi yerlerimde (şube / proje) kimseye bağlanmaz.
            ->createOptionUsing(fn (array $data, Get $get): int => SiteProjects::open((string) $data['name'],
                Features::placeSaleCustomer() ? self::party($partyId, $get) : null)->id)
            ->visible(fn () => Features::places());
    }

    /** Alış / gider / ödeme yer kutusuna "+ Yeni" (26.12): yeni yer kimseye bağlanmaz. */
    public static function creatable(Select $select): Select
    {
        $label = Labels::project();

        return $select
            ->createOptionForm([
                TextInput::make('name')->label('Yeni ' . mb_strtolower($label) . ' adı')->required()->maxLength(255),
            ])
            ->createOptionModalHeading('Yeni ' . mb_strtolower($label))
            ->createOptionUsing(fn (array $data): int => SiteProjects::open((string) $data['name'], null)->id);
    }

    private static function party(Closure $partyId, Get $get): ?int
    {
        $id = $partyId($get);

        return $id ? (int) $id : null;
    }
}
