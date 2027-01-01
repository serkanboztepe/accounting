<x-filament-panels::page>
    @php
        $months = $this->getMonths();
        $current = $months[$this->selected] ?? $months[0];
        $fmt = fn ($v) => '₺' . \App\Support\Money::format($v);
        $sign = fn ($v) => $v < 0 ? '−' : ($v > 0 ? '+' : '');
    @endphp

    <x-filament::section :heading="$current['label'] . ($this->selected === 0 ? ' (bu ay)' : '')"
        description="Gelir: kişilerden aldığın para (Para aldım). Gider: Giderler. Kişilere yaptığın ödemeler sonuca girmez (borç verme / geri ödeme olabilir).">
        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <div class="text-xs text-gray-500 dark:text-gray-400">Gelir</div>
                <div class="text-xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $fmt($current['income']) }}</div>
            </div>
            <div>
                <div class="text-xs text-gray-500 dark:text-gray-400">Gider</div>
                <div class="text-xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $fmt($current['expenses']) }}</div>
            </div>
            <div>
                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $current['result'] >= 0 ? 'Kalan' : 'Eksi' }}</div>
                <div class="text-xl font-semibold tabular-nums {{ $current['result'] >= 0 ? 'text-success-600' : 'text-danger-600' }}">{{ $sign($current['result']) }}{{ $fmt(abs($current['result'])) }}</div>
            </div>
        </div>

        <div class="mt-6 grid gap-6 sm:grid-cols-2">
            <div>
                <div class="mb-2 text-sm font-medium text-gray-950 dark:text-white">Gider dağılımı</div>
                @forelse ($current['expenses_by_category'] as $row)
                    @php
                        $pct = $current['expenses'] > 0 ? round($row['amount'] / $current['expenses'] * 100) : 0;
                    @endphp
                    <div class="mb-2">
                        <div class="flex justify-between text-sm">
                            <span class="text-gray-700 dark:text-gray-300">{{ $row['name'] }}</span>
                            <span class="tabular-nums text-gray-950 dark:text-white">{{ $fmt($row['amount']) }} <span class="text-xs text-gray-500">%{{ $pct }}</span></span>
                        </div>
                        <div class="mt-1 h-1.5 rounded-full bg-gray-100 dark:bg-white/5">
                            <div class="h-1.5 rounded-full bg-primary-500" style="width: {{ max(2, $pct) }}%"></div>
                        </div>
                    </div>
                @empty
                    <div class="text-sm text-gray-500">Bu ay gider yok.</div>
                @endforelse
            </div>
            <div>
                <div class="mb-2 text-sm font-medium text-gray-950 dark:text-white">Gelir kaynakları</div>
                @forelse ($current['income_by_source'] as $row)
                    <div class="flex justify-between py-1 text-sm">
                        <span class="text-gray-700 dark:text-gray-300">{{ $row['name'] }}</span>
                        <span class="tabular-nums text-gray-950 dark:text-white">{{ $fmt($row['amount']) }}</span>
                    </div>
                @empty
                    <div class="text-sm text-gray-500">Bu ay gelir yok. Gelir yazmak için kişiyi aç (ör. "Maaş", "Kira geliri") → Para aldım.</div>
                @endforelse
                @if ($current['payments'] > 0)
                    <div class="mt-3 border-t border-gray-100 pt-2 text-xs text-gray-500 dark:border-white/5">
                        Bilgi: bu ay kişilere ödenen {{ $fmt($current['payments']) }} (sonuca dahil değil).
                    </div>
                @endif
            </div>
        </div>
    </x-filament::section>

    <x-filament::section heading="Son 12 ay" description="Bir aya tıklayınca dağılımı yukarıda görünür.">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                        <th class="py-2 pr-3 text-left font-medium">Ay</th>
                        <th class="px-3 py-2 text-right font-medium">Gelir</th>
                        <th class="px-3 py-2 text-right font-medium">Gider</th>
                        <th class="py-2 pl-3 text-right font-medium">Kalan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($months as $i => $m)
                        <tr wire:click="select({{ $i }})" wire:key="pb-{{ $i }}"
                            class="cursor-pointer hover:bg-gray-50 dark:hover:bg-white/5 {{ $i === $this->selected ? 'bg-primary-50 dark:bg-primary-500/10' : '' }}">
                            <td class="py-2 pr-3 whitespace-nowrap text-gray-950 dark:text-white">{{ $m['label'] }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $fmt($m['income']) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $fmt($m['expenses']) }}</td>
                            <td class="py-2 pl-3 text-right font-medium tabular-nums {{ $m['result'] >= 0 ? 'text-success-600' : 'text-danger-600' }}">{{ $sign($m['result']) }}{{ $fmt(abs($m['result'])) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
