<?php

namespace App\Support\Forms;

use App\Models\Product;
use App\Models\Unit;
use App\Support\Money;
use App\Support\StockUsage;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Satışlar / Alışlar tezgahındaki kalem satırları (ürün · miktar · birim fiyat · tutar). Ürün de hizmet de
 * seçilebilir (lastikçi: lastik + montaj tek satışta); stoklu üründe "stokta 5 → 2" ipucu görünür.
 * Kalem zorunlu değil — ürünsüz tutar (toplu ciro) ayrı alandan girilir.
 */
class TradeLines
{
    /** @param  string  $direction  'out' satış (stok düşer) · 'in' alış (stok artar) */
    public static function repeater(string $direction = 'out'): Repeater
    {
        return Repeater::make('lines')
            ->label('Ürünler')
            ->addActionLabel('Ürün ekle')
            ->defaultItems(0)
            ->columnSpanFull()
            // Tablo görünümü: başlık bir kez, her ürün tek ince satır; sıralama yok (23.12: pencerede çok boşluk/kaydırma).
            ->table([
                \Filament\Forms\Components\Repeater\TableColumn::make('Ürün')->width('40%'),
                \Filament\Forms\Components\Repeater\TableColumn::make('Miktar')->width('18%'),
                \Filament\Forms\Components\Repeater\TableColumn::make('Birim fiyat')->width('20%'),
                \Filament\Forms\Components\Repeater\TableColumn::make('Tutar')->width('22%'),
            ])
            ->reorderable(false)
            ->extraAttributes(self::keyboardNav())
            ->live()
            ->schema([
                Select::make('product_id')
                    // Seçim temizleme (×) düğmesi yok: Tab ürün → miktar tek basışta (23.12; × araya giriyordu).
                    ->selectablePlaceholder(false)
                    ->label('Ürün / hizmet')
                    ->options(fn () => Product::active()->orderBy('name')->pluck('name', 'id'))
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set, $state) use ($direction) {
                        $product = $state ? Product::find($state) : null;
                        // Alışta satış fiyatı DEĞİL alış fiyatı (son alış / karttaki alış fiyatı).
                        $price = $product ? ($direction === 'in' ? $product->buyPrice()
                            // Satışta o kişiye söz verilen fiyat (özel fiyat) önce (23.12).
                            : (\App\Support\SpecialPrices::price($get('../../party_id'), $product->id) ?? $product->default_price)) : null;
                        if ($price !== null) {
                            $set('unit_price', Money::format((float) $price));
                            self::recalc($get, $set);
                        }
                    })
                    ->helperText(fn (Get $get) => self::stockHint($get('product_id'), (float) $get('quantity'), $direction))
                    // Listede yoksa pencereden çıkmadan kart aç (kullanıcı 21.10: Akkuş'ta un kartı yoktu, alım stoğa giremiyordu).
                    ->createOptionForm([
                        TextInput::make('name')->label('Ürün adı')->required()->maxLength(255),
                        Radio::make('type')->label('Tür')->options(Product::TYPE_LABELS)->default(Product::TYPE_PRODUCT)->inline()->required(),
                        Select::make('unit_id')->label('Birim')
                            ->options(fn () => Unit::orderBy('name')->pluck('name', 'id'))
                            ->searchable(),
                        MoneyInput::make('price', $direction === 'in' ? 'Alış fiyatı' : 'Satış fiyatı')->required(false),
                    ])
                    ->createOptionModalHeading('Yeni ürün kartı')
                    ->createOptionUsing(fn (array $data): int => self::createProduct($data, $direction))
                    ->columnSpan(2),

                self::quantityRules(TextInput::make('quantity'))
                    ->label('Miktar')
                    ->numeric()
                    ->suffix(fn (Get $get) => self::unitName($get('product_id')))
                    ->minValue(0.01)
                    ->default(1)
                    ->required()
                    ->live(debounce: 400)
                    ->afterStateUpdated(fn (Get $get, Set $set) => self::recalc($get, $set)),

                $direction === 'out'
                    ? self::specialPriceMark(self::unitPriceInput(), fn (Get $get) => $get('../../party_id'))
                    : self::unitPriceInput(),

                MoneyInput::make('amount', 'Tutar')
                    ->required(false)
                    ->live(debounce: 400)
                    ->afterStateUpdated(fn (Get $get, Set $set) => self::priceFromAmount($get, $set)),
            ]);
    }

    /**
     * "+ Yeni ürün": aynı adlı kart varsa (büyük/küçük harf farkı dahil) yenisi açılmaz, o seçilir. Fiyat alışta alış fiyatına,
     * satışta satış fiyatına yazılır — seçilince satıra gelir.
     */
    public static function createProduct(array $data, string $direction): int
    {
        $name = trim((string) $data['name']);
        $existing = Product::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($existing) {
            return $existing->getKey();
        }
        $price = Money::parse($data['price'] ?? null);

        return Product::create([
            'name'           => $name,
            'type'           => $data['type'] ?? Product::TYPE_PRODUCT,
            'unit_id'        => $data['unit_id'] ?? null,
            'is_active'      => true,
            'purchase_price' => $direction === 'in' && $price > 0 ? $price : null,
            'default_price'  => $direction === 'out' && $price > 0 ? $price : null,
        ])->getKey();
    }

    /**
     * Klavyeyle satır gezme (23.12): miktar / fiyat / tutar kutusunda ↓ alttaki satırın aynı kutusuna, son satırda yeni ürün
     * satırı açıp ürün seçimine; ↑ üstteki satıra. Satırdaki sil (çöp) düğmesinde de aynı. ← / → Tab gibi kutudan kutuya
     * (ürün · miktar · birim fiyat · tutar · sil; satır sonunda sonraki satıra) — yazı kutusunda yalnız imleç baştayken ←,
     * sondayken → geçer, yoksa imleç yazı içinde gezer. Ürün kutusu kapalıyken ↑/↓ satır gezer (listeyi açmaz); liste ürün
     * adı yazınca, Boşluk ya da Enter ile açılır — Enter pencereyi kaydetmez (23.12). Ürünü seçilmemiş (boş) satırda ↑ o satırı kaldırıp üste çıkar (yanlışlıkla
     * açılan satır). Ürün listesi açıkken oklar listenin kendisinindir (dokunulmaz). Yakalama aşamasında dinlenir: ürün
     * kutusunun kendi ok davranışından önce.
     */
    public static function keyboardNav(): array
    {
        return ['x-data' => '{}', 'x-on:keydown.capture' => self::NAV_JS];
    }

    private const NAV_JS = <<<'JS'
(e => {
    const k = e.key;
    if (! ['ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight', 'Enter'].includes(k)) return;
    const t = e.target;
    const tr = t.closest && t.closest('tr');
    const rows = () => [...$el.querySelectorAll(':scope > table > tbody > tr')];
    const all = rows(), i = all.indexOf(tr);
    if (i < 0) return;
    const pick = tr.querySelector('.fi-select-input-btn');
    if ((pick && pick.getAttribute('aria-expanded') === 'true') || t.closest('[role=listbox]')) return;
    const td = t.closest('td'), col = Math.max(0, [...tr.children].indexOf(td));
    const sel = 'input:not([type=hidden]), button, [tabindex]:not([tabindex=\'-1\'])';
    const has = (row, c) => !! (row && row.children[c] && row.children[c].querySelector(sel));
    const focusIn = (row, c) => { const el = row && row.children[c] && row.children[c].querySelector(sel); if (el) { el.focus(); el.select && el.select(); } };
    const after = (cond, then) => { const w = setInterval(() => { if (cond()) { clearInterval(w); setTimeout(then, 50); } }, 50); setTimeout(() => clearInterval(w), 4000); };
    const isInput = t instanceof HTMLInputElement, isButton = t instanceof HTMLButtonElement;
    if (! isInput && ! isButton) return;
    const isPick = isButton && t.classList.contains('fi-select-input-btn');
    if (k === 'Enter') {
        if (! isPick) return;
        e.preventDefault(); e.stopPropagation();
        t.click();
        return;
    }
    if (k === 'ArrowLeft' || k === 'ArrowRight') {
        if (isInput) {
            let a = null, b = null;
            try { a = t.selectionStart; b = t.selectionEnd; } catch (_) {}
            if (a !== null && k === 'ArrowLeft' && a > 0) return;
            if (b !== null && k === 'ArrowRight' && b < t.value.length) return;
        }
        e.preventDefault(); e.stopPropagation();
        const step = k === 'ArrowLeft' ? -1 : 1, n = tr.children.length;
        for (let c = col + step; c >= 0 && c < n; c += step) { if (has(tr, c)) { focusIn(tr, c); return; } }
        const other = all[i + step];
        if (! other) return;
        for (let c = step > 0 ? 0 : n - 1; c >= 0 && c < n; c += step) { if (has(other, c)) { focusIn(other, c); return; } }
        return;
    }
    if (k === 'ArrowUp' && i > 0 && tr.querySelector('.fi-select-input-placeholder')) {
        e.preventDefault(); e.stopPropagation();
        const del = tr.querySelector('td:last-child button');
        if (! del) return;
        const n = all.length;
        del.click();
        after(() => rows().length < n, () => focusIn(rows()[i - 1], col));
        return;
    }
    if (isInput && t.type !== 'number' && t.inputMode !== 'decimal') return;
    e.preventDefault(); e.stopPropagation();
    if (k === 'ArrowUp') { focusIn(all[i - 1], col); return; }
    if (i < all.length - 1) { focusIn(all[i + 1], col); return; }
    if (tr.querySelector('.fi-select-input-placeholder')) return; // boş satırın altına yeni boş satır açılmaz
    const add = $el.querySelector(':scope > .fi-fo-table-repeater-add button');
    if (! add) return;
    const n = all.length;
    add.click();
    after(() => rows().length > n, () => { const r = rows(); focusIn(r[r.length - 1], 0); });
})($event)
JS;

    /** Forma geri doldurulan miktar: tam sayıysa virgülsüz ("20"), değilse "2.5" (23.12: adetli üründe "20.00" görünüyordu). */
    public static function inputQuantity(mixed $quantity): string
    {
        return (string) (0 + round((float) $quantity, 2));
    }

    /** Adetle satılan ürün (birim adet/tane/ad): miktar tam sayı olmalı. */
    public static function isCountUnit(mixed $productId): bool
    {
        $unit = mb_strtolower(trim((string) self::unitName($productId)));

        return in_array($unit, ['adet', 'tane', 'ad', 'ad.'], true);
    }

    /** Miktar kutusu ortak kuralları: adetli üründe adım 1 ve tam sayı. */
    public static function quantityRules(TextInput $input): TextInput
    {
        return $input
            ->step(fn (Get $get) => self::isCountUnit($get('product_id')) ? 1 : 0.01)
            ->rule(fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                if (self::isCountUnit($get('product_id')) && is_numeric($value) && fmod((float) $value, 1.0) !== 0.0) {
                    $fail('Adetle satılan üründe miktar tam sayı olmalı.');
                }
            });
    }

    /** Satışta toplama indirim (23.12): tutar olarak; ara toplamdan büyük olamaz. Satır fiyatları değişmez. */
    public static function discountField(): TextInput
    {
        return MoneyInput::make('discount_amount', 'İndirim')
            ->required(false)
            ->live(debounce: 400)
            ->helperText('Toplamdan düşülür (ör. 500 ₺ indirim yaptım).')
            ->rule(fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                $discount = Money::parse($value);
                $subtotal = self::total($get('lines'), $get('manual_amount'));
                if ($discount > 0 && $discount - $subtotal >= 0.005) {
                    $fail('İndirim toplamdan (' . Money::format($subtotal) . ' ₺) büyük olamaz.');
                }
            });
    }

    /** Ürünlerin altındaki canlı toplam: indirim varsa "Ara toplam · İndirim · Toplam". */
    public static function totalLine(Get $get): string
    {
        $subtotal = self::total($get('lines'), $get('manual_amount'));
        $discount = min(max(0.0, (float) Money::parse($get('discount_amount'))), $subtotal);
        if ($discount <= 0) {
            return 'Toplam: ' . Money::format($subtotal) . ' ₺';
        }

        return 'Ara toplam: ' . Money::format($subtotal) . ' ₺ · İndirim: −' . Money::format($discount) . ' ₺ · Toplam: '
            . Money::format(round($subtotal - $discount, 2)) . ' ₺';
    }

    /** Kalemler + ürünsüz tutar = toplam (formdaki canlı toplam için; indirimden önce). */
    public static function total(?array $lines, mixed $manual): float
    {
        $sum = 0.0;
        foreach ($lines ?? [] as $line) {
            $amount = Money::parse($line['amount'] ?? null);
            if (! $amount && ($price = Money::parse($line['unit_price'] ?? null))) {
                $amount = $price * (float) ($line['quantity'] ?? 0);
            }
            $sum += (float) $amount;
        }

        return round($sum + (float) Money::parse($manual), 2);
    }

    /** Geçerli (ürünü ve miktarı olan) kalem var mı? */
    public static function hasLines(?array $lines): bool
    {
        foreach ($lines ?? [] as $line) {
            if (! empty($line['product_id']) && (float) ($line['quantity'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    private static function unitPriceInput(): TextInput
    {
        return MoneyInput::make('unit_price', 'Birim fiyat')
            ->required(false)
            ->live(debounce: 400)
            ->afterStateUpdated(fn (Get $get, Set $set) => self::recalc($get, $set));
    }

    /**
     * Özel fiyat işareti birim fiyat kutusunun İÇİNDE (23.12: altta yazı satırı uzatıp tabloyu kaydırıyordu): ₺ yerine 🏷️ —
     * fiyat özel fiyatsa yeşil, elle değiştirildiyse gri; üzerine gelince "Özel fiyat · karttaki 17,00 ₺".
     * $partyId: (Get) => kişi id'si.
     */
    public static function specialPriceMark(TextInput $input, \Closure $partyId): TextInput
    {
        $state = function (Get $get) use ($partyId): ?array {
            $special = \App\Support\SpecialPrices::price($partyId($get), $get('product_id'));

            return $special === null ? null : [$special, abs(Money::parse($get('unit_price')) - $special) < 0.005];
        };

        return $input
            ->prefix(fn (Get $get) => $state($get) ? null : '₺')
            ->prefixIcon(fn (Get $get) => $state($get) ? 'heroicon-m-tag' : null)
            ->prefixIconColor(fn (Get $get) => ($state($get)[1] ?? false) ? 'success' : 'gray')
            ->extraFieldWrapperAttributes(function (Get $get) use ($state): array {
                $mark = $state($get);
                if ($mark === null) {
                    return [];
                }
                [$special, $same] = $mark;
                $card = Product::find($get('product_id'))?->default_price;
                $cardText = $card !== null ? ' · karttaki ' . Money::format((float) $card) . ' ₺' : '';

                return ['title' => ($same ? 'Özel fiyat' : 'Özel fiyatı ' . Money::format($special) . ' ₺') . $cardText];
            });
    }

    /** Ürün kartındaki birim — satırda yalnız bilgi (değiştirilmez; 23.12 kullanıcı). */
    public static function unitName(mixed $productId): ?string
    {
        return $productId ? (Product::with('unit')->find($productId)?->unit?->name ?: null) : null;
    }

    /** Tutar elle değişince birim fiyat = tutar ÷ miktar (23.12 kullanıcı). Tutar olduğu gibi kalır. */
    public static function priceFromAmount(Get $get, Set $set): void
    {
        $amount = Money::parse($get('amount'));
        $qty = (float) $get('quantity');
        if ($amount && $qty > 0) {
            $set('unit_price', Money::format(round($amount / $qty, 2)));
        }
    }

    private static function recalc(Get $get, Set $set): void
    {
        $price = Money::parse($get('unit_price'));
        $qty = (float) $get('quantity');
        if ($price && $qty) {
            $set('amount', Money::format($qty * $price));
        }
    }

    private static function stockHint(mixed $productId, float $qty, string $direction): ?string
    {
        $product = $productId ? Product::with('unit')->find($productId) : null;
        if (! $product || ! $product->isProduct() || ! \App\Support\Features::stock()) {
            return null;
        }

        $now = $product->currentStock();
        $after = $direction === 'in' ? $now + $qty : $now - $qty;
        $unit = $product->unit?->name ? ' ' . $product->unit->name : '';

        return 'Stokta ' . StockUsage::quantity($now) . $unit . ' → ' . StockUsage::quantity($after) . $unit
            . ($direction === 'out' && $after < 0 ? ' ⚠ stok yetmiyor' : '');
    }
}
