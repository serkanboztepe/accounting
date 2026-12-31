<?php

namespace App\Filament\Resources\Products\Actions;

use App\Models\Product;
use App\Models\Unit;
use App\Support\Features;
use App\Support\Forms\MoneyInput;
use App\Support\Forms\TradeLines;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * Ürünler listesinde "Toplu ürün gir" (31.12 Yen Yapı: 3 depo sayım kâğıdı, ~56 ürün): satır satır
 * Ad · Birim · Ambalaj (1 [birim] = [miktar]) · Sayılan stok · Alış · Satış. Stoklu firmada sayılan stok,
 * sayım tarihinde "Açılış sayımı" düzeltme hareketi olarak yazılır (Sayım düğmesiyle aynı yol: Product::countTo).
 * Boş ad satırı atlanır; aynı adlı kart varsa (ya da tabloda iki kez yazılmışsa) kaydetmez, satırda uyarır.
 */
class BulkCreateProductsAction
{
    public static function make(): Action
    {
        $stock = fn () => (bool) Features::stock();
        $purchases = fn () => (bool) Features::stockPurchases();

        return Action::make('bulkCreateProducts')
            ->label('Toplu ürün gir')
            ->icon(Heroicon::OutlinedTableCells)
            ->color('gray')
            ->slideOver()
            ->modalWidth('7xl')
            ->modalHeading('Toplu ürün gir')
            ->modalDescription(fn () => $stock()
                ? 'Her satır bir ürün kartı olur. Birim, satılan en küçük birim olsun (ör. Torba); palet bilgisi Ambalaj\'a yazılır. Sayılan stok, sayım tarihiyle girilir.'
                : 'Her satır bir kart olur. Adı boş satırlar atlanır.')
            ->modalSubmitActionLabel('Kaydet')
            ->schema([
                DatePicker::make('count_date')
                    ->label('Sayım tarihi')
                    ->default(now())
                    ->required()
                    ->maxDate(now())
                    ->visible($stock),

                Repeater::make('rows')
                    ->hiddenLabel()
                    ->addActionLabel('Satır ekle')
                    ->defaultItems(5)
                    ->reorderable(false)
                    ->table(array_values(array_filter([
                        TableColumn::make('Ad')->width('30%'),
                        TableColumn::make('Birim')->width('11%'),
                        TableColumn::make('Ambalaj')->width('11%'),
                        TableColumn::make('İçinde')->width('8%'),
                        $stock() ? TableColumn::make('Sayılan stok')->width('11%') : null,
                        $purchases() ? TableColumn::make('Alış fiyatı')->width('14%') : null,
                        TableColumn::make($purchases() ? 'Satış fiyatı' : 'Fiyat')->width('14%'),
                    ])))
                    ->extraAttributes(TradeLines::keyboardNav())
                    ->schema([
                        TextInput::make('name')
                            ->hiddenLabel()
                            ->maxLength(255)
                            ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                $name = mb_strtolower(trim((string) $value));
                                if ($name === '') {
                                    return;
                                }
                                if (Product::whereRaw('LOWER(name) = ?', [$name])->exists()) {
                                    $fail('Bu adla kart zaten var.');

                                    return;
                                }
                                $same = collect($get('../../rows'))->filter(fn ($r) => mb_strtolower(trim((string) ($r['name'] ?? ''))) === $name)->count();
                                if ($same > 1) {
                                    $fail('Tabloda iki kez yazılmış.');
                                }
                            }]),

                        // Dar hücrede açılır liste + '+' sıkışıyordu (31.12): yazı kutusu + öneri listesi; kayıtta
                        // birim adıyla bulunur ya da eklenir (Unit::findOrCreateByName).
                        TextInput::make('unit_name')
                            ->hiddenLabel()
                            ->placeholder('Torba')
                            ->datalist(fn () => Unit::orderBy('name')->pluck('name')->all())
                            ->maxLength(50)
                            ->required(fn (Get $get) => filled($get('package_unit_name'))),

                        TextInput::make('package_unit_name')
                            ->hiddenLabel()
                            ->placeholder('Palet')
                            ->datalist(fn () => Unit::orderBy('name')->pluck('name')->all())
                            ->maxLength(50)
                            ->requiredWith('package_quantity')
                            ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                if (filled($value) && mb_strtolower(trim((string) $value)) === mb_strtolower(trim((string) $get('unit_name')))) {
                                    $fail('Birimden farklı olmalı.');
                                }
                            }]),

                        TextInput::make('package_quantity')
                            ->hiddenLabel()
                            ->numeric()
                            ->step('any')
                            ->minValue(1.01)
                            ->requiredWith('package_unit_id'),

                        TextInput::make('counted')
                            ->hiddenLabel()
                            ->numeric()
                            ->step('any')
                            ->minValue(0)
                            ->visible($stock),

                        MoneyInput::make('purchase_price', 'Alış fiyatı')
                            ->hiddenLabel()
                            ->required(false)
                            ->visible($purchases),

                        MoneyInput::make('default_price', 'Satış fiyatı')
                            ->hiddenLabel()
                            ->required(false),
                    ]),
            ])
            ->action(function (array $data, Action $action) use ($stock) {
                $rows = collect($data['rows'] ?? [])->filter(fn ($r) => filled(trim((string) ($r['name'] ?? ''))))->values();
                if ($rows->isEmpty()) {
                    Notification::make()->warning()->title('Adı yazılı satır yok, bir şey kaydedilmedi')->send();
                    $action->halt();
                }

                $created = 0;
                $counted = 0;
                $skipped = [];
                DB::transaction(function () use ($rows, $data, $stock, &$created, &$counted, &$skipped) {
                    foreach ($rows as $r) {
                        $name = trim((string) $r['name']);
                        // İki kez basılırsa / arada başkası eklediyse: aynı adlı kart tekrar açılmaz.
                        if (Product::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->lockForUpdate()->exists()) {
                            $skipped[] = $name;

                            continue;
                        }
                        $unitId = filled($u = trim((string) ($r['unit_name'] ?? ''))) ? Unit::findOrCreateByName($u)->getKey() : null;
                        $package = filled($pu = trim((string) ($r['package_unit_name'] ?? ''))) && (float) ($r['package_quantity'] ?? 0) > 1;
                        $product = Product::create([
                            'name'             => $name,
                            'type'             => $stock() ? Product::TYPE_PRODUCT : Product::TYPE_SERVICE,
                            'unit_id'          => $unitId,
                            'package_unit_id'  => $package ? Unit::findOrCreateByName($pu)->getKey() : null,
                            'package_quantity' => $package ? (float) $r['package_quantity'] : null,
                            'purchase_price'   => ($p = Money::parse($r['purchase_price'] ?? null)) > 0 ? $p : null,
                            'default_price'    => ($p = Money::parse($r['default_price'] ?? null)) > 0 ? $p : null,
                            'is_active'        => true,
                        ]);
                        $created++;

                        if ($stock() && (float) ($r['counted'] ?? 0) > 0
                            && $product->countTo((float) $r['counted'], $data['count_date'] ?? null, 'Açılış sayımı')) {
                            $counted++;
                        }
                    }
                });

                Notification::make()
                    ->success()
                    ->title($created . ' ürün kartı açıldı' . ($counted ? ', ' . $counted . ' ürüne stok girildi' : ''))
                    ->body($skipped ? 'Zaten vardı, atlandı: ' . implode(', ', $skipped) : null)
                    ->send();
            });
    }
}
