{{--
    Anlaşma sayfasının gövdesi (04.12 — eskiden yandan açılan pencereydi; 26.10 özet, 27.10 proje / 30.10 malzeme seçimi aynen):
    üstte rakamlar ve düğmeler, sonra kalemler (Miktarı / Fiyatı düzelt, Sil), gelen mallar ve ödemeler — her satırda Düzelt / Sil.
    Bkz. AgreementSummary, AgreementPage (eylemler cari sayfasıyla aynı).
--}}
@php
    $fmt = fn ($v) => \App\Support\AgreementBalances::money((float) $v) . ' ₺';
@endphp

@if ($agreement)
    @php
        $isSale = ! $agreement->isPurchase();
        $isOpen = $agreement->isOpen();
        $isClosed = $agreement->status === \App\Models\Agreement::STATUS_CLOSED;
        $id = $agreement->id;
        $stats = array_values(array_filter([
            $agreed > 0 ? ['Anlaşılan', $fmt($agreed)] : null,
            [$isSale ? 'Teslim edilen' : 'Gelen', $fmt($delivered) . ' (' . $deliveries->count() . ' teslimat)'],
            [$isSale ? 'Tahsil edilen' : 'Ödenen', $fmt($paid) . ' (' . $payments->count() . ' ' . ($isSale ? 'tahsilat' : 'ödeme') . ')'],
            $pendingCount > 0 ? ['Bekleyen çek', $fmt($pendingTotal) . ' (' . $pendingCount . ' çek' . ($pendingNext ? ', ilk vade ' . $pendingNext->format('d.m.Y') : '') . ')'] : null,
        ]));
        $payAction = $isSale
            ? "mountAction('newCollection', { agreement: {$id} })"
            : "mountAction('newLedgerEntry', { type: '" . \App\Models\PartyLedgerEntry::TYPE_PAYMENT . "', agreement: {$id} })";
    @endphp

    <div class="space-y-6 text-sm">
        <div class="space-y-3">
            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ $isSale ? 'Satış' : 'Alış' }}{{ $agreement->project ? ' · ' . $agreement->project->name : '' }} · {{ $agreement->agreement_date?->format('d.m.Y') }}
                · {{ \App\Models\Agreement::STATUSES[$agreement->status] ?? $agreement->status }}
                @if ($agreement->notes) <span class="block pt-1">{{ $agreement->notes }}</span> @endif
            </p>
            <div class="flex flex-wrap gap-2">
                @if ($isOpen)
                    <x-filament::button size="sm" wire:click="mountAction('newLedgerEntry', { type: '{{ $isSale ? \App\Models\PartyLedgerEntry::TYPE_SALE : \App\Models\PartyLedgerEntry::TYPE_PURCHASE }}', agreement: {{ $id }} })">{{ $isSale ? '+ Teslim ettim' : '+ Teslim aldım' }}</x-filament::button>
                @endif
                <x-filament::button size="sm" wire:click="{{ $payAction }}">{{ $isSale ? '+ Ödeme aldım' : '+ Ödeme yaptım' }}</x-filament::button>
                @if ($isOpen)
                    <x-filament::button size="sm" color="gray" wire:click="mountAction('addAgreementItems', { agreement: {{ $id }} })">+ Kalem ekle</x-filament::button>
                @endif
                <x-filament::button size="sm" color="gray" wire:click="mountAction('editAgreement', { agreement: {{ $id }} })">Düzenle</x-filament::button>
                <x-filament::button size="sm" color="gray" wire:click="mountAction('toggleAgreement', { agreement: {{ $id }} })">
                    {{ $isClosed ? 'Yeniden aç' : 'Anlaşmayı kapat' }}
                </x-filament::button>
                @if ($deliveries->isEmpty())
                    <x-filament::button size="sm" color="danger" outlined wire:click="mountAction('deleteAgreement', { agreement: {{ $id }} })">Sil</x-filament::button>
                @endif
            </div>
        </div>

        <dl class="divide-y divide-gray-100 dark:divide-white/5">
            @foreach ($stats as [$label, $value])
                <div class="flex justify-between gap-4 py-2">
                    <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd class="tabular-nums text-gray-950 dark:text-white">{{ $value }}</dd>
                </div>
            @endforeach
            <div class="flex justify-between gap-4 py-2 font-semibold">
                <dt class="text-gray-950 dark:text-white">{{ $isSale ? 'Alacak' : 'Borç' }} ({{ $isSale ? 'teslim edilen' : 'gelen' }} − {{ $isSale ? 'tahsil edilen' : 'ödenen' }})</dt>
                <dd class="tabular-nums {{ $balance < -0.009 ? 'text-warning-600 dark:text-warning-400' : 'text-gray-950 dark:text-white' }}">
                    {{ \App\Support\AgreementSummary::balanceText($balance, $isSale, lira: true) }}
                </dd>
            </div>
            @if ($agreed > 0)
                <div class="flex justify-between gap-4 py-2">
                    <dt class="text-gray-500 dark:text-gray-400">{{ $isSale ? 'Teslim edilecek' : 'Gelecek mal' }}</dt>
                    <dd class="tabular-nums text-gray-950 dark:text-white">{{ $remaining > 0 ? $fmt($remaining) : '—' }}</dd>
                </div>
            @endif
        </dl>

        {{-- Proje seçimi: yalnız kalemler ve gelen mallar süzülür; rakamlar ve ödemeler anlaşmanın tamamı (ödeme projeye bağlı değil). --}}
        {{-- Malzeme seçimi (30.10) proje seçimiyle birlikte çalışır: "Cumhuriyet'e gelen fayans". --}}
        <div x-data="{ p: '', k: '' }" class="space-y-6">
        @if ($projects !== [] || $items !== [])
            <div class="space-y-2">
                @foreach (array_filter(['p' => $projects !== [] ? [\App\Support\Labels::project(), $projects] : null, 'k' => $items !== [] ? ['Malzeme', $items] : null]) as $var => [$label, $options])
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}:</span>
                        @foreach (['' => 'Hepsi'] + $options as $key => $name)
                            <button type="button" x-on:click="{{ $var }} = @js($key)"
                                class="rounded-full px-3 py-1 text-xs font-medium ring-1 ring-gray-200 dark:ring-white/10"
                                x-bind:class="{{ $var }} === @js($key) ? 'bg-primary-600 text-white ring-primary-600' : 'text-gray-700 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5'">{{ $name }}</button>
                        @endforeach
                    </div>
                @endforeach
            </div>
        @endif

        <section>
            <h3 class="text-sm font-medium text-gray-950 dark:text-white">{{ $isSale ? 'Teslimatlar' : 'Gelen mallar' }} ({{ $deliveries->count() }})</h3>
            <table class="mt-2 w-full text-xs">
                @if ($deliveries->isNotEmpty())
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-gray-500 dark:border-white/10 dark:text-gray-400">
                            <th class="py-1.5 pr-3 font-medium">Tarih</th>
                            <th class="py-1.5 pr-3 font-medium">Kalem</th>
                            <th class="py-1.5 pr-3 text-right font-medium">Miktar</th>
                            <th class="py-1.5 pr-3 text-right font-medium">Tutar</th>
                            <th></th>
                        </tr>
                    </thead>
                @endif
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @forelse ($deliveries as $d)
                        <tr x-show="(p === '' || p === @js($d['project'])) && (k === '' || k === @js($d['item']))"
                            class="{{ $d['return'] ? 'text-danger-600 dark:text-danger-400' : 'text-gray-700 dark:text-gray-300' }}">
                            <td class="py-1.5 pr-3 whitespace-nowrap text-gray-500 dark:text-gray-400">{{ $d['date']?->format('d.m.Y') }}</td>
                            <td class="py-1.5 pr-3">
                                {{ $d['name'] }}{{ $d['return'] ? ' (iade)' : '' }}
                                @if ($projects !== []) <span class="text-gray-500 dark:text-gray-400">· {{ $projects[$d['project']] ?? '' }}</span> @endif
                            </td>
                            <td class="py-1.5 pr-3 text-right tabular-nums">{{ $d['qty'] }}</td>
                            <td class="py-1.5 pr-3 text-right tabular-nums">{{ $d['amount'] < 0 ? '−' : '' }}{{ $fmt($d['amount']) }}</td>
                            <td class="py-1.5 text-right whitespace-nowrap">
                                @if ($d['doc'] ?? null)
                                    {{-- Bir belgede birden çok kalem olabilir: Düzelt belgenin tamamını açar. --}}
                                    <button type="button" class="mr-2 text-primary-600 hover:underline dark:text-primary-400"
                                        wire:click="mountAction('{{ $d['doc'][0] === 'purchase' ? 'editPurchase' : 'editSale' }}', { {{ $d['doc'][0] }}: {{ $d['doc'][1] }} })">Düzelt</button>
                                    <button type="button" class="text-danger-600 hover:underline dark:text-danger-400"
                                        wire:click="mountAction('deleteDocument', { {{ $d['doc'][0] }}: {{ $d['doc'][1] }} })">Sil</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td class="py-2 text-gray-500 dark:text-gray-400" colspan="5">Henüz teslimat yok.</td></tr>
                    @endforelse
                </tbody>
                @if ($deliveries->isNotEmpty())
                    <tfoot>
                        @foreach ($deliveryTotals as $key => $total)
                            <tr x-show="p + '|' + k === @js($key)" @if ($key !== '|') x-cloak @endif
                                class="border-t border-gray-200 font-semibold text-gray-950 dark:border-white/10 dark:text-white">
                                <td class="py-2 pr-3" colspan="2">Toplam <span class="font-normal text-gray-500 dark:text-gray-400">({{ \App\Support\AgreementSummary::words($total['amount']) }})</span>
                                    @if ($total['agreed']) <div class="font-normal text-gray-500 dark:text-gray-400">{{ $total['agreed'] }}</div> @endif
                                </td>
                                <td class="py-2 pr-3 text-right tabular-nums">{{ $total['qty'] }}</td>
                                <td class="py-2 pr-3 text-right tabular-nums">{{ $total['amount'] < 0 ? '−' : '' }}{{ $fmt($total['amount']) }}</td>
                                <td></td>
                            </tr>
                        @endforeach
                        <tr x-show="! @js(array_keys($deliveryTotals)).includes(p + '|' + k)" x-cloak>
                            <td class="py-2 text-gray-500 dark:text-gray-400" colspan="5">Bu seçimde gelen mal yok.</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </section>

        <section x-data="{ open: true }">
            <button type="button" class="text-sm font-medium text-gray-950 dark:text-white" x-on:click="open = ! open">
                <span x-text="open ? '▾' : '▸'">▾</span> Kalemler ({{ $agreement->items->count() }})
            </button>
            <div x-show="open" x-cloak class="mt-2 overflow-x-auto">
                <table class="w-full text-xs">
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($agreement->items as $item)
                            @php
                                $rest = $item->remainingQuantity();
                                $closed = $item->isClosed();
                            @endphp
                            @foreach ($projects as $key => $name)
                                @php
                                    $cell = $byProject[$item->id][$key] ?? null;
                                @endphp
                                <tr x-show="p === @js($key) && (k === '' || k === 'i{{ $item->id }}')" x-cloak class="text-gray-700 dark:text-gray-300">
                                    <td class="py-1.5 pr-3">{{ $item->name() }}</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums" colspan="4">
                                        @if ($cell === null) <span class="text-gray-400 dark:text-gray-500">gelmedi</span>
                                        @else gelen {{ $item->is_lump ? '' : $item->quantityLabel($cell['qty']) . ' · ' }}{{ $fmt($cell['amount']) }}
                                        @endif
                                    </td>
                                    <td></td>
                                </tr>
                            @endforeach
                            <tr x-show="p === '' && (k === '' || k === 'i{{ $item->id }}')" class="{{ $closed ? 'text-gray-400 dark:text-gray-500' : 'text-gray-700 dark:text-gray-300' }}">
                                <td class="py-1.5 pr-3">{{ $item->name() }} @if ($closed) <span>✓ eski fiyat</span> @endif</td>
                                @if ($item->is_lump)
                                    <td class="py-1.5 pr-3 text-right">götürü</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums">%{{ (int) round($item->deliveredQuantity() * 100) }} · {{ $fmt($item->deliveredAmount()) }}</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums {{ $rest < 0 ? 'text-danger-600 dark:text-danger-400' : '' }}">kalan {{ $fmt($item->remainingAmount()) }}</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ $fmt($item->unit_price) }}</td>
                                @elseif ($item->isList())
                                    <td class="py-1.5 pr-3 text-right">liste</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums">gelen {{ $item->quantityLabel($item->deliveredQuantity()) }}</td>
                                    <td class="py-1.5 pr-3 text-right">—</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ $fmt($item->unit_price) }}{{ $item->unitName() ? '/' . $item->unitName() : '' }}</td>
                                @else
                                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ $item->quantityLabel((float) $item->quantity) }}</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums">gelen {{ $item->quantityLabel($item->deliveredQuantity()) }}</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums {{ $rest < 0 ? 'text-danger-600 dark:text-danger-400' : '' }}">
                                        {{ $closed ? '—' : ($rest < 0 ? '⚠ ' . $item->quantityLabel(abs($rest)) . ' fazla' : 'kalan ' . $item->quantityLabel($rest)) }}
                                    </td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ $fmt($item->unit_price) }}</td>
                                @endif
                                <td class="py-1.5 text-right whitespace-nowrap">
                                    @if ($isOpen && ! $closed && ! $item->is_lump && ! $item->isList())
                                        <button type="button" class="mr-2 text-primary-600 hover:underline dark:text-primary-400"
                                            wire:click="mountAction('changeAgreementQuantity', { item: {{ $item->id }} })">Miktarı düzelt</button>
                                    @endif
                                    {{-- Fiyatı düzelt (04.12): eski fiyatla kapanmış kalemde de — yanlış yazılmışsa gelenler yeniden hesaplanır. --}}
                                    @if (! $item->is_lump && ($isOpen || $item->movements->isNotEmpty()))
                                        <button type="button" class="text-primary-600 hover:underline dark:text-primary-400"
                                            wire:click="mountAction('fixAgreementPrice', { item: {{ $item->id }} })">Fiyatı düzelt</button>
                                    @endif
                                    @if ($isOpen && ! $closed && $item->movements->isEmpty())
                                        <button type="button" class="ml-2 text-danger-600 hover:underline dark:text-danger-400"
                                            wire:click="mountAction('deleteAgreementItem', { item: {{ $item->id }} })">Sil</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
        </div>

        <section x-data="{ open: true }">
            <button type="button" class="text-sm font-medium text-gray-950 dark:text-white" x-on:click="open = ! open">
                <span x-text="open ? '▾' : '▸'">▾</span> {{ $isSale ? 'Tahsilatlar' : 'Ödemeler' }} ({{ $payments->count() }})
            </button>
            <table x-show="open" class="mt-2 w-full text-xs">
                @if ($payments->isNotEmpty())
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-gray-500 dark:border-white/10 dark:text-gray-400">
                            <th class="py-1.5 pr-3 font-medium">Tarih</th>
                            <th class="py-1.5 pr-3 font-medium">Açıklama</th>
                            <th class="py-1.5 pr-3 text-right font-medium">Tutar</th>
                            <th></th>
                        </tr>
                    </thead>
                @endif
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @forelse ($payments as $p)
                        <tr class="text-gray-700 dark:text-gray-300">
                            <td class="py-1.5 pr-3 whitespace-nowrap align-top text-gray-500 dark:text-gray-400">{{ $p['date']?->format('d.m.Y') }}</td>
                            <td class="py-1.5 pr-3">
                                {{ $p['label'] }}{{ $p['method'] ? ' · ' . $p['method'] : '' }}
                                @if ($p['desc']) <span class="text-gray-500 dark:text-gray-400">— {{ $p['desc'] }}</span> @endif
                                @foreach ($p['checks'] as $c)
                                    <div class="text-gray-500 dark:text-gray-400">çek {{ $c }}</div>
                                @endforeach
                            </td>
                            <td class="py-1.5 pr-3 text-right align-top tabular-nums">{{ $p['amount'] < 0 ? '−' : '' }}{{ $fmt($p['amount']) }}</td>
                            <td class="py-1.5 text-right align-top whitespace-nowrap">
                                @if ($p['id'] ?? null)
                                    <button type="button" class="text-primary-600 hover:underline dark:text-primary-400"
                                        wire:click="mountAction('editLedgerEntry', { entry: {{ $p['id'] }} })">Düzelt / Sil</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td class="py-2 text-gray-500 dark:text-gray-400">Bu anlaşmaya bağlı {{ $isSale ? 'tahsilat' : 'ödeme' }} yok. Eski ödemeleri ekstrede "Bağla" ile bağlayabilirsin.</td></tr>
                    @endforelse
                </tbody>
                @if ($payments->isNotEmpty())
                    <tfoot>
                        <tr class="border-t border-gray-200 font-semibold text-gray-950 dark:border-white/10 dark:text-white">
                            <td class="py-2 pr-3" colspan="2">Toplam <span class="font-normal text-gray-500 dark:text-gray-400">({{ \App\Support\AgreementSummary::words($paid) }})</span></td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ $paid < 0 ? '−' : '' }}{{ $fmt($paid) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </section>
    </div>
@endif
