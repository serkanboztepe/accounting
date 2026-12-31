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
 * Ürünler listesinde seçili kartlara toplu satış fiyatı (31.12): yüzde / tutar zam-indirim, hepsine aynı fiyat.
 * Yuvarlama: hesaplandığı gibi ya da 5 ₺'ye YUKARI (kullanıcı kararı; tam katı olduğu gibi kalır). Alış fiyatı burada yok — alış kaydından kendiliğinden gelir (Purchase).
 * Fiyatı boş kart atlanır (hepsine aynı fiyat hariç); sıfır ya da altına düşecek kart atlanır. Önce önizleme, sonra uygula.
 */
class UpdateSalePriceBulkAction
{
    public const METHODS = [
        'percent_up'   => 'Yüzde zam yap',
        'percent_down' => 'Yüzde indirim yap',
        'add'          => 'Tutar zam yap',
        'subtract'     => 'Tutar indirim yap',
        'set'          => 'Hepsine aynı fiyatı ver',
    ];

    public static function make(): BulkAction
    {
        return BulkAction::make('updateSalePrice')
            ->label(fn () => Features::stockPurchases() ? 'Satış fiyatını güncelle' : 'Fiyatı güncelle')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('gray')
            ->modalHeading(fn (Collection $records) => (Features::stockPurchases() ? 'Satış fiyatını güncelle' : 'Fiyatı güncelle') . ' (' . $records->count() . ' ürün seçili)')
            ->modalSubmitActionLabel('Fiyatları güncelle')
            ->deselectRecordsAfterCompletion()
            ->schema(fn (Collection $records) => [
                Radio::make('method')
                    ->label('Ne yapmak istiyorsun?')
                    ->options(self::METHODS)
                    ->default('percent_up')
                    ->inline()
                    ->required()
                    ->live(),

                TextInput::make('value')
                    ->label(fn (Get $get) => $get('method') === 'set' ? 'Yeni fiyat' : 'Kaç?')
                    ->prefix(fn (Get $get) => in_array($get('method'), ['percent_up', 'percent_down'], true) ? '%' : '₺')
                    ->required()
                    ->live(debounce: 400) // yazarken önizleme güncellenir (31.12: kutudan çıkınca görünmesi anlaşılmıyordu)
                    ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                        $v = Money::parse($value);
                        if ($v <= 0) {
                            $fail('Sıfırdan büyük bir değer yaz.');
                        } elseif ($get('method') === 'percent_down' && $v >= 100) {
                            $fail('%100 ve üstü indirim fiyatı sıfırlar.');
                        }
                    }]),

                Radio::make('rounding')
                    ->label('Fiyatlar nasıl olsun?')
                    ->options(['none' => 'Hesaplandığı gibi kalsın', 'up5' => '5 ₺\'ye yuvarlansın (yukarı)'])
                    ->default('none')
                    ->required()
                    ->live()
                    ->visible(fn (Get $get) => $get('method') !== 'set'),

                Placeholder::make('preview')
                    ->label('Değişecek fiyatlar')
                    ->content(fn (Get $get) => self::preview($records, (string) $get('method'), Money::parse($get('value')), self::rounding($get('method'), $get('rounding')))),
            ])
            ->action(function (Collection $records, array $data) {
                $method = (string) $data['method'];
                $value = Money::parse($data['value']);
                $rounding = self::rounding($method, $data['rounding'] ?? null);
                $changed = 0;
                $skipped = 0;

                DB::transaction(function () use ($records, $method, $value, $rounding, &$changed, &$skipped) {
                    foreach ($records as $product) {
                        $new = self::newPrice($product->default_price !== null ? (float) $product->default_price : null, $method, $value, $rounding);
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
                    ->body($skipped ? $skipped . ' ürün değişmedi (fiyat yazılı değil ya da sıfırın altına düşüyordu).' : null)
                    ->send();
            });
    }

    /** Hepsine aynı fiyatta yuvarlama yok (fiyatı kullanıcı yazıyor). */
    private static function rounding(mixed $method, mixed $rounding): string
    {
        return $method !== 'set' && $rounding === 'up5' ? 'up5' : 'none';
    }

    /** Yeni fiyat; uygulanamıyorsa (fiyat yok / sıfır ya da altı) null. 'up5': 5 ₺'nin katına yukarı (71,50 → 75; 75 → 75). */
    public static function newPrice(?float $old, string $method, float $value, string $rounding = 'none'): ?float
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

        if ($new === null || round($new, 2) <= 0) {
            return null;
        }
        $new = round($new, 2);

        return $rounding === 'up5' ? (float) (ceil(round($new / 5, 6)) * 5) : $new;
    }

    private static function preview(Collection $records, string $method, float $value, string $rounding): HtmlString|string
    {
        if ($value <= 0 || ! isset(self::METHODS[$method])) {
            return 'Kaç olacağını yazınca değişecek fiyatlar burada görünür.';
        }
        $lines = [];
        $skipped = 0;
        foreach ($records as $p) {
            $old = $p->default_price !== null ? (float) $p->default_price : null;
            $new = self::newPrice($old, $method, $value, $rounding);
            if ($new === null) {
                $skipped++;

                continue;
            }
            $lines[] = e($p->name) . ': ' . ($old !== null ? Money::format($old) . ' ₺' : '—') . ' → <b>' . Money::format($new) . ' ₺</b>';
        }
        $shown = array_slice($lines, 0, 8);
        $more = count($lines) - count($shown);

        return new HtmlString(implode('<br>', $shown)
            . ($more > 0 ? '<br>… ' . $more . ' ürün daha' : '')
            . ($skipped ? '<br><span style="color:#b45309">⚠ ' . $skipped . ' üründe fiyat yazılı değil ya da sıfırın altına düşüyor, bunlar değişmeyecek</span>' : '')
            . ($lines === [] ? 'Değişecek ürün yok.' : ''));
    }
}
