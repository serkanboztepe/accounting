<?php

namespace App\Filament\Resources\Products\Actions;

use App\Models\Product;
use App\Support\Features;
use App\Support\Money;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * Ürünler listesinde seçili kartlara toplu satış fiyatı (31.12): % artır / % azalt / TL ekle / TL düşür / hepsine aynı fiyat.
 * Yuvarlama yok (kullanıcı kararı). Alış fiyatı burada yok — alış kaydından kendiliğinden gelir (Purchase).
 * Fiyatı boş kart atlanır (hepsine aynı fiyat hariç); sıfır ya da altına düşecek kart atlanır. Önce önizleme, sonra uygula.
 */
class UpdateSalePriceBulkAction
{
    public const METHODS = [
        'percent_up'   => '% artır',
        'percent_down' => '% azalt',
        'add'          => 'TL ekle',
        'subtract'     => 'TL düşür',
        'set'          => 'Hepsine aynı fiyat',
    ];

    public static function make(): BulkAction
    {
        return BulkAction::make('updateSalePrice')
            ->label(fn () => Features::stockPurchases() ? 'Satış fiyatını güncelle' : 'Fiyatı güncelle')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('gray')
            ->modalHeading(fn () => Features::stockPurchases() ? 'Satış fiyatını güncelle' : 'Fiyatı güncelle')
            ->modalSubmitActionLabel('Uygula')
            ->deselectRecordsAfterCompletion()
            ->schema(fn (Collection $records) => [
                Radio::make('method')
                    ->label('Nasıl?')
                    ->options(self::METHODS)
                    ->default('percent_up')
                    ->inline()
                    ->required()
                    ->live(),

                TextInput::make('value')
                    ->label(fn (Get $get) => in_array($get('method'), ['percent_up', 'percent_down'], true) ? 'Yüzde' : 'Tutar')
                    ->prefix(fn (Get $get) => in_array($get('method'), ['percent_up', 'percent_down'], true) ? '%' : '₺')
                    ->required()
                    ->live(onBlur: true)
                    ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                        $v = Money::parse($value);
                        if ($v <= 0) {
                            $fail('Sıfırdan büyük bir değer yaz.');
                        } elseif ($get('method') === 'percent_down' && $v >= 100) {
                            $fail('%100 ve üstü indirim fiyatı sıfırlar.');
                        }
                    }]),

                Placeholder::make('preview')
                    ->label('Önizleme')
                    ->content(fn (Get $get) => self::preview($records, (string) $get('method'), Money::parse($get('value')))),
            ])
            ->action(function (Collection $records, array $data) {
                $method = (string) $data['method'];
                $value = Money::parse($data['value']);
                $changed = 0;
                $skipped = 0;

                DB::transaction(function () use ($records, $method, $value, &$changed, &$skipped) {
                    foreach ($records as $product) {
                        $new = self::newPrice($product->default_price !== null ? (float) $product->default_price : null, $method, $value);
                        if ($new === null) {
                            $skipped++;

                            continue;
                        }
                        if (abs($new - (float) $product->default_price) >= 0.005 || $product->default_price === null) {
                            $product->update(['default_price' => $new]); // İşlem Geçmişi her kart için ayrı satır
                            $changed++;
                        }
                    }
                });

                Notification::make()
                    ->success()
                    ->title($changed . ' ürünün fiyatı güncellendi')
                    ->body($skipped ? $skipped . ' ürün atlandı (fiyatı yok ya da sıfırın altına düşüyordu).' : null)
                    ->send();
            });
    }

    /** Yeni fiyat; uygulanamıyorsa (fiyat yok / sıfır ya da altı) null. Yuvarlama yok, kuruşa yuvarlanır. */
    public static function newPrice(?float $old, string $method, float $value): ?float
    {
        if ($value <= 0) {
            return null;
        }
        if ($method === 'set') {
            return round($value, 2);
        }
        if ($old === null || $old <= 0) {
            return null;
        }
        $new = match ($method) {
            'percent_up'   => $old * (1 + $value / 100),
            'percent_down' => $old * (1 - $value / 100),
            'add'          => $old + $value,
            'subtract'     => $old - $value,
            default        => null,
        };

        return $new !== null && round($new, 2) > 0 ? round($new, 2) : null;
    }

    private static function preview(Collection $records, string $method, float $value): HtmlString|string
    {
        if ($value <= 0 || ! isset(self::METHODS[$method])) {
            return $records->count() . ' ürün seçili. Değeri yazınca değişiklikler burada görünür.';
        }
        $lines = [];
        $skipped = 0;
        foreach ($records as $p) {
            $old = $p->default_price !== null ? (float) $p->default_price : null;
            $new = self::newPrice($old, $method, $value);
            if ($new === null) {
                $skipped++;

                continue;
            }
            $lines[] = e($p->name) . ': ' . ($old !== null ? Money::format($old) : '—') . ' → <b>' . Money::format($new) . '</b>';
        }
        $shown = array_slice($lines, 0, 8);
        $more = count($lines) - count($shown);

        return new HtmlString(implode('<br>', $shown)
            . ($more > 0 ? '<br>… ' . $more . ' ürün daha' : '')
            . ($skipped ? '<br><span style="color:#b45309">⚠ ' . $skipped . ' ürün atlanacak (fiyatı yok ya da sıfırın altına düşüyor)</span>' : '')
            . ($lines === [] ? 'Değişecek ürün yok.' : ''));
    }
}
