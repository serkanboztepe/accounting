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
use Filament\Forms\Components\Select;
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

                        // Dar hücrede '+' düğmesi sıkıştırıyordu, yazı kutusunda seçip silmek zordu (31.12): seçim kutusu (× ile
                        // temizlenir), listede olmayan ad yazılınca en altta "… (yeni)" çıkar; kayıtta birim eklenir.
                        self::unitPick('unit_name', 'Torba')
                            ->required(fn (Get $get) => filled($get('package_unit_name'))),

                        self::unitPick('package_unit_name', 'Palet')
                            ->requiredWith('package_quantity')
                            ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                if (filled($value) && self::unitName($value) === self::unitName($get('unit_name'))) {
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
                        $unitId = self::resolveUnit($r['unit_name'] ?? null);
                        $package = filled($r['package_unit_name'] ?? null) && (float) ($r['package_quantity'] ?? 0) > 1;
                        $product = Product::create([
                            'name'             => $name,
                            'type'             => $stock() ? Product::TYPE_PRODUCT : Product::TYPE_SERVICE,
                            'unit_id'          => $unitId,
                            'package_unit_id'  => $package ? self::resolveUnit($r['package_unit_name']) : null,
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

    private const NEW = 'new:';

    /** Seçim kutusu: değer birim id'si ya da listede olmayan ad için "new:Teneke". */
    private static function unitPick(string $name, string $placeholder): Select
    {
        return Select::make($name)
            ->hiddenLabel()
            ->placeholder($placeholder)
            ->searchable()
            ->options(fn () => Unit::orderBy('name')->pluck('name', 'id')->all())
            ->getSearchResultsUsing(function (?string $search) {
                $search = trim((string) $search);
                $found = Unit::when($search !== '', fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower($search) . '%']))
                    ->orderBy('name')->limit(50)->pluck('name', 'id')->all();
                $exact = collect($found)->contains(fn ($n) => mb_strtolower($n) === mb_strtolower($search));
                if ($search !== '' && ! $exact) {
                    $found[self::NEW . $search] = $search . ' (yeni)';
                }

                return $found;
            })
            ->getOptionLabelUsing(fn ($value) => str_starts_with((string) $value, self::NEW)
                ? substr((string) $value, strlen(self::NEW)) . ' (yeni)'
                : Unit::find($value)?->name);
    }

    /** Karşılaştırma için birimin adı (küçük harf). */
    private static function unitName(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }
        $name = str_starts_with((string) $value, self::NEW) ? substr((string) $value, strlen(self::NEW)) : Unit::find($value)?->name;

        return $name === null ? null : mb_strtolower(trim($name));
    }

    /** Kayıtta: id ise o, "new:Ad" ise adıyla bulunur ya da eklenir. */
    private static function resolveUnit(mixed $value): ?int
    {
        if (blank($value)) {
            return null;
        }
        if (str_starts_with((string) $value, self::NEW)) {
            $name = trim(substr((string) $value, strlen(self::NEW)));

            return $name === '' ? null : Unit::findOrCreateByName($name)->getKey();
        }

        return Unit::whereKey($value)->value('id');
    }
}
