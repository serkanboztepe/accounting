<?php

namespace App\Filament\Resources\Products\Tables;

use App\Models\Product;
use App\Support\Money;
use App\Support\StockUsage;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Notifications\Notification;
use Filament\Support\RawJs;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['unit', 'packageUnit']))
            ->columns([
                TextColumn::make('name')
                    ->label('Ad')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Product $record) => $record->packageLabel()),

                TextColumn::make('type')
                    ->label('Tür')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => Product::TYPE_LABELS[$state] ?? $state)
                    ->color(fn (?string $state) => $state === Product::TYPE_SERVICE ? 'info' : 'success'),

                TextColumn::make('unit.name')
                    ->label('Birim')
                    ->toggleable(),

                // Satış fiyatı listede yerinde düzeltilir (31.12); kutudan çıkınca / Enter ile kaydedilir, İşlem Geçmişi'ne düşer.
                TextInputColumn::make('default_price')
                    ->label(fn () => \App\Support\Features::stockPurchases() ? 'Satış fiyatı' : 'Varsayılan fiyat')
                    ->state(fn (Product $record) => $record->default_price !== null ? Money::format((float) $record->default_price) : null)
                    ->mask(RawJs::make(<<<'JS'
                        $money($input, ',', '.', 2)
                    JS))
                    ->inputMode('decimal')
                    ->placeholder('—')
                    ->extraInputAttributes(['class' => 'text-end'])
                    ->width('9rem')
                    ->updateStateUsing(function ($state, Product $record) {
                        $price = Money::parse($state);
                        $record->update(['default_price' => $price > 0 ? $price : null]);

                        return $record->default_price !== null ? Money::format((float) $record->default_price) : null;
                    })
                    ->afterStateUpdated(fn () => Notification::make()->success()->title('Fiyat kaydedildi')->duration(1500)->send()),

                // Alış fiyatı elle değil alış kaydından gelir (her alışta son fiyat) — yalnız gösterilir.
                TextColumn::make('purchase_price')
                    ->label('Son alış')
                    ->visible(fn () => (bool) \App\Support\Features::stockPurchases())
                    ->formatStateUsing(fn ($state) => $state !== null ? Money::format((float) $state) : '—')
                    ->placeholder('—')
                    ->alignEnd()
                    ->toggleable(),

                TextColumn::make('current_stock')
                    ->label('Mevcut Stok')
                    ->visible(fn () => (bool) \App\Support\Features::stock())
                    ->state(fn (Product $record) => $record->isProduct()
                        ? number_format($record->currentStock(), 2, ',', '.')
                        : '—')
                    ->alignEnd()
                    ->badge()
                    ->color(fn (Product $record) => match (true) {
                        ! $record->isProduct() => 'gray',
                        $record->currentStock() < 0 => 'danger',
                        $record->isLowStock() => 'warning',
                        default => 'gray',
                    })
                    ->description(fn (Product $record) => ($label = $record->usageLabel()) !== null
                        ? mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1) . ' düşüyor'
                        : null),

                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Tür')
                    ->options(Product::TYPE_LABELS),
            ])
            ->recordActions([
                \App\Filament\Resources\Products\Actions\CountStockAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                \App\Filament\Resources\Products\Actions\BulkEditProductsAction::makeBulk(),
                \App\Filament\Resources\Products\Actions\UpdateSalePriceBulkAction::make(),
            ]);
    }
}
