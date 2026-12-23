<?php

namespace App\Filament\Resources\Sales\Schemas;

use App\Support\Labels;
use App\Models\Party;
use App\Models\Product;
use App\Models\Project;
use App\Models\Sale;
use App\Support\Forms\MoneyInput;
use App\Support\Money;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use App\Support\Forms\AgreementForm;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use App\Support\Forms\TradeLines;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;

class SaleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components(self::components())->columns(3);
    }

    /**
     * Form bileşenleri — hem Direkt Satış resource'unda hem Cari Ekstresi'ndeki
     * "Satış" modalında kullanılır.
     *
     * @param  bool  $withParty       Müşteri seçimi göster (cari içinden çağrılınca gizli — party bağlamdan gelir).
     * @param  bool  $dehydrateLines  Kalemler $data'ya girsin mi (Action closure'ı için true; CreateRecord için false).
     * @return array<int, \Filament\Schemas\Components\Component>
     */
    public static function components(bool $withParty = true, bool $dehydrateLines = false, bool $manualAmount = true, ?int $partyId = null): array
    {
        return array_values(array_filter([
            $withParty ? Select::make('party_id')
                ->label('Müşteri')
                ->options(fn () => Party::orderBy('name')->pluck('name', 'id'))
                ->searchable()
                ->preload()
                ->required()
                // Peşin (carisiz) satış — Satışlar tezgahından; düzenlemede cari sorulmaz.
                ->visible(fn (?Sale $record) => ! $record?->isCash())
                ->live() : null,

            Select::make('project_id')
                ->label(Labels::project() === 'Proje' ? 'Şantiye / Proje' : Labels::project())
                // Müşteri seçiliyse ve onun projeleri varsa, listeyi onlarla sınırla.
                ->options(function (Get $get) {
                    $partyId = $get('party_id');
                    $query = Project::query()->orderBy('name');
                    if ($partyId && Project::where('party_id', $partyId)->exists()) {
                        $query->where('party_id', $partyId);
                    }

                    return $query->pluck('name', 'id');
                })
                ->searchable()
                ->preload()
                ->helperText('Opsiyonel — hangi şantiyeye gitti (müşterinin projeleri öne gelir).')
                // Yerler kutusu kapalı firmada sorulmaz (23.12 Boztepe Ticaret: satış ekranında 'Şube' çıkıyordu).
                ->visible(fn () => (bool) \App\Support\Features::places()),

            // Tarih + indirim yan yana (23.12: pencere aşağı sarkmasın).
            Grid::make(['default' => 1, 'md' => 2])
                ->schema([
                    DatePicker::make('sale_date')
                        ->label('Satış Tarihi')
                        ->default(now())
                        ->required(),
                    TradeLines::discountField()->helperText(null),
                ])
                ->columnSpanFull(),

            Repeater::make('lines')
                ->label('Satış Kalemleri')
                ->dehydrated($dehydrateLines) // CreateRecord: false (afterCreate $this->data'dan okur) · Action: true ($data'ya girsin)
                ->addActionLabel('Ürün Ekle')
                ->columnSpanFull()
                ->live()
                // Tablo görünümü: başlık bir kez, her ürün tek ince satır; sıralama yok (23.12: pencerede çok boşluk/kaydırma).
                ->table([
                    \Filament\Forms\Components\Repeater\TableColumn::make('Ürün')->width('40%'),
                    \Filament\Forms\Components\Repeater\TableColumn::make('Miktar')->width('18%'),
                    \Filament\Forms\Components\Repeater\TableColumn::make('Birim fiyat')->width('20%'),
                    \Filament\Forms\Components\Repeater\TableColumn::make('Tutar')->width('22%'),
                ])
                ->reorderable(false)
                ->extraAttributes(TradeLines::keyboardNav())
                // Satışlar tezgahı açıkken ürünsüz satış olabilir (toplu ciro).
                // "Anlaşmadan" sekmesinde kalem işaretliyse (cari Satış Yaptım) kalemsiz de kaydedilir.
                // Ürünsüz tutar alanı yoksa (kişi sayfası Satış Yaptım) en az bir kalem gerekir.
                ->minItems(fn (Get $get) => ($manualAmount && \App\Support\Features::salesDesk()) || AgreementForm::anyTaken($get) ? 0 : 1)
                ->schema([
                    Select::make('product_id')
                        // Seçim temizleme (×) düğmesi yok: Tab ürün → miktar tek basışta (23.12; × araya giriyordu).
                        ->selectablePlaceholder(false)
                        ->label('Ürün')
                        ->options(fn () => Product::active()
                            ->when(! \App\Support\Features::salesDesk(), fn ($q) => $q->where('type', Product::TYPE_PRODUCT))
                            ->orderBy('name')
                            ->pluck('name', 'id'))
                        ->searchable()
                        ->preload()
                        ->required(fn (Get $get) => ! AgreementForm::anyTaken($get, '../../agreement_lines'))
                        ->live()
                        ->afterStateUpdated(function (Get $get, Set $set, $state) use ($partyId) {
                            $product = $state ? Product::find($state) : null;
                            // O kişiye söz verilen fiyat (özel fiyat) varsa o, yoksa karttaki fiyat (23.12).
                            $price = $product ? (\App\Support\SpecialPrices::price($partyId ?? $get('../../party_id'), $product->id)
                                ?? ($product->default_price !== null ? (float) $product->default_price : null)) : null;
                            if ($price !== null) {
                                $set('unit_price', Money::format($price));
                                $qty = (float) $get('quantity');
                                if ($qty) {
                                    $set('amount', Money::format($qty * $price));
                                }
                            }
                        })
                        ->columnSpan(2),

                    TradeLines::quantityRules(TextInput::make('quantity'))
                        ->label('Miktar')
                        ->numeric()
                        ->suffix(fn (Get $get) => TradeLines::unitName($get('product_id')))
                        ->minValue(0.01)
                        ->required(fn (Get $get) => ! AgreementForm::anyTaken($get, '../../agreement_lines'))
                        ->live(debounce: 400)
                        ->afterStateUpdated(function (Get $get, Set $set, $state) {
                            $price = Money::parse($get('unit_price'));
                            $qty = (float) $state;
                            if ($qty && $price) {
                                $set('amount', Money::format($qty * $price));
                            }
                        }),

                    TradeLines::specialPriceMark(MoneyInput::make('unit_price', 'Birim Fiyat')
                        ->required(false)
                        ->live(debounce: 400)
                        ->afterStateUpdated(function (Get $get, Set $set, $state) {
                            $price = Money::parse($state);
                            $qty = (float) $get('quantity');
                            if ($price && $qty) {
                                $set('amount', Money::format($qty * $price));
                            }
                        }), fn (Get $get) => $partyId ?? $get('../../party_id')),

                    MoneyInput::make('amount', 'Tutar')
                        ->required(false)
                        ->live(debounce: 400)
                        ->afterStateUpdated(fn (Get $get, Set $set) => TradeLines::priceFromAmount($get, $set)),
                ]),

            // Kişi sayfasındaki yeni satışta yok (23.12 kullanıcı: gereksiz; panelden kullanan yoktu, Akkuş kasası WhatsApp'tan).
            // Düzenleme penceresinde durur: eski ürünsüz satış açılabilsin.
            $manualAmount && \App\Support\Features::salesDesk() ? MoneyInput::make('manual_amount', 'Ürünsüz tutar')
                ->required(false)
                ->live(debounce: 400)
                ->helperText('Ürün seçmeden satış / toplu ciro.') : null,

            // Ürünlerin altında canlı toplam (kalemler + ürünsüz tutar − indirim).
            Text::make(fn (Get $get) => TradeLines::totalLine($get))
                ->weight('bold')
                ->size('lg')
                ->columnSpanFull(),

            Textarea::make('notes')
                ->label('Not')
                ->rows(1)
                ->autosize()
                ->columnSpanFull(),
        ]));
    }
}
