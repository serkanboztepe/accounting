<?php

namespace App\Filament\Resources\Products\Actions;

use App\Models\Product;
use App\Support\Features;
use App\Support\Forms\MoneyInput;
use App\Support\Forms\TradeLines;
use App\Support\Money;
use App\Support\StockUsage;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Toplu düzenle" (31.12): liste başındaki düğme listede görünen tüm ürünleri (arama/filtreye uyar), seçerek kullanım
 * seçilenleri aynı tabloda açar — Ad · Birim · Ambalaj · İçinde · Satış fiyatı · Stok (yalnız gösterilir).
 * Stok hareketi olan üründe birim kilitli (688 torba → 688 palet olmasın; sunucuda da uygulanır). Stok burada
 * değişmez (Sayım düğmesi). Yalnız değişen satırlar kaydedilir (İşlem Geçmişi). Bir seferde en çok 200 ürün.
 */
class BulkEditProductsAction
{
    public const LIMIT = 200;

    /** Liste başı: o an listede görünen (arama / filtre uygulanmış) tüm ürünler. */
    public static function make(): Action
    {
        return self::configure(Action::make('bulkEditProducts'))
            ->fillForm(function (Action $action, $livewire) {
                $records = $livewire->getFilteredSortedTableQuery()->limit(self::LIMIT + 1)->get();

                return self::fill($records, $action);
            })
            ->action(fn (array $data) => self::save($data));
    }

    /** Seçerek: işaretlenen ürünler. */
    public static function makeBulk(): BulkAction
    {
        return self::configure(BulkAction::make('bulkEditSelected'))
            ->fillForm(fn (Collection $records, BulkAction $action) => self::fill($records, $action))
            ->deselectRecordsAfterCompletion()
            ->action(fn (array $data) => self::save($data));
    }

    private static function configure(Action $action): Action
    {
        return $action
            ->label('Toplu düzenle')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->slideOver()
            ->modalWidth('7xl')
            ->modalHeading('Toplu düzenle')
            ->modalDescription('Değiştirdiğin satırlar kaydedilir. Stoğu olan üründe birim kilitli; stok Sayım düğmesinden değişir.')
            ->modalSubmitActionLabel('Kaydet')
            ->schema([
                Repeater::make('rows')
                    ->hiddenLabel()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->table(array_values(array_filter([
                        TableColumn::make('Ad')->width('34%'),
                        TableColumn::make('Birim')->width('12%'),
                        TableColumn::make('Ambalaj')->width('12%'),
                        TableColumn::make('İçinde')->width('9%'),
                        TableColumn::make(Features::stockPurchases() ? 'Satış fiyatı' : 'Fiyat')->width('17%'),
                        Features::stock() ? TableColumn::make('Stok')->width('10%') : null,
                    ])))
                    ->extraAttributes(TradeLines::keyboardNav())
                    ->schema(array_values(array_filter([
                        Hidden::make('id'),
                        Hidden::make('locked'),

                        TextInput::make('name')
                            ->hiddenLabel()
                            ->required()
                            ->maxLength(255)
                            ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                $name = mb_strtolower(trim((string) $value));
                                if (Product::whereRaw('LOWER(name) = ?', [$name])->whereKeyNot($get('id'))->exists()) {
                                    $fail('Bu adla başka kart var.');

                                    return;
                                }
                                if (collect($get('../../rows'))->filter(fn ($r) => mb_strtolower(trim((string) ($r['name'] ?? ''))) === $name)->count() > 1) {
                                    $fail('Tabloda iki kez yazılmış.');
                                }
                            }]),

                        BulkCreateProductsAction::unitPick('unit_id', 'Birim')
                            ->disabled(fn (Get $get) => (bool) $get('locked'))
                            ->required(fn (Get $get) => filled($get('package_unit_id'))),

                        BulkCreateProductsAction::unitPick('package_unit_id', 'Palet')
                            ->requiredWith('package_quantity')
                            ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                if (filled($value) && BulkCreateProductsAction::unitName($value) === BulkCreateProductsAction::unitName($get('unit_id'))) {
                                    $fail('Birimden farklı olmalı.');
                                }
                            }]),

                        TextInput::make('package_quantity')
                            ->hiddenLabel()
                            ->numeric()
                            ->step('any')
                            ->minValue(1.01)
                            ->requiredWith('package_unit_id'),

                        MoneyInput::make('default_price', 'Satış fiyatı')
                            ->hiddenLabel()
                            ->required(false),

                        Features::stock()
                            ? TextInput::make('stock')->hiddenLabel()->disabled()->dehydrated(false)
                            : null,
                    ]))),
            ]);
    }

    private static function fill(Collection $records, Action $action): array
    {
        if ($records->count() > self::LIMIT) {
            Notification::make()->warning()
                ->title('Bir seferde en çok ' . self::LIMIT . ' ürün düzenlenir')
                ->body('Arama ya da filtreyle listeyi daralt, sonra tekrar dene.')
                ->send();
            $action->cancel();
        }
        $records = $records->loadMissing(['unit', 'packageUnit']);
        $moved = \App\Models\StockMovement::whereIn('product_id', $records->modelKeys())->distinct()->pluck('product_id')->flip();

        return ['rows' => $records->map(fn (Product $p) => [
            'id'               => $p->id,
            'locked'           => $moved->has($p->id) && $p->unit_id !== null,
            'name'             => $p->name,
            'unit_id'          => $p->unit_id,
            'package_unit_id'  => $p->package_unit_id,
            'package_quantity' => $p->package_quantity !== null ? StockUsage::quantity((float) $p->package_quantity) : null,
            'default_price'    => $p->default_price !== null ? Money::format((float) $p->default_price) : null,
            'stock'            => $p->isProduct() ? StockUsage::quantity($p->currentStock()) . ' ' . ($p->unit?->name ?? '') : '—',
        ])->values()->all()];
    }

    private static function save(array $data): void
    {
        $changed = 0;
        DB::transaction(function () use ($data, &$changed) {
            foreach ($data['rows'] ?? [] as $r) {
                $product = Product::find($r['id'] ?? null);
                if (! $product) {
                    continue;
                }
                $package = filled($r['package_unit_id'] ?? null) && (float) ($r['package_quantity'] ?? 0) > 1;
                $product->fill([
                    'name'             => trim((string) $r['name']),
                    'package_unit_id'  => $package ? BulkCreateProductsAction::resolveUnit($r['package_unit_id']) : null,
                    'package_quantity' => $package ? (float) $r['package_quantity'] : null,
                    'default_price'    => ($p = Money::parse($r['default_price'] ?? null)) > 0 ? $p : null,
                ]);
                // Birim: stok hareketi olan üründe değişmez (kilit sunucuda da; disabled alan zaten gelmez).
                if (array_key_exists('unit_id', $r) && ! ($product->unit_id !== null && $product->stockMovements()->exists())) {
                    $product->unit_id = BulkCreateProductsAction::resolveUnit($r['unit_id']);
                }
                // decimal cast: 65 ↔ "65.00" değişiklik sayılmasın.
                foreach (['default_price', 'package_quantity'] as $money) {
                    if ($product->isDirty($money) && (float) $product->getOriginal($money) === (float) $product->{$money}
                        && ($product->getOriginal($money) === null) === ($product->{$money} === null)) {
                        $product->{$money} = $product->getOriginal($money);
                    }
                }
                if ($product->isDirty()) {
                    $product->save();
                    $changed++;
                }
            }
        });

        Notification::make()->success()
            ->title($changed ? $changed . ' ürün güncellendi' : 'Değişiklik yok')
            ->send();
    }
}
