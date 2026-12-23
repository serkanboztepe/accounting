<x-filament-panels::page>
    @include('filament.pages.partials.report-tabs', ['active' => 'sales'])
    @php
        $rows = $this->getRows();
        $groupLabel = $groupBy === 'project' ? (\App\Support\Labels::project() === 'Proje' ? 'Şantiye / Proje' : \App\Support\Labels::project()) : 'Müşteri';
        $totalNet = collect($rows)->sum('net');
        $hasDisc = collect($rows)->sum('disc') > 0;
    @endphp

    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:10px;flex-wrap:wrap;">
        <label style="font-size:13px;">
            Gruplama:
            <select wire:model.live="groupBy" style="padding:6px 10px;border:1px solid #ccc;border-radius:6px;">
                <option value="party">Müşteriye göre</option>
                <option value="project">{{ \App\Support\Labels::project() === 'Proje' ? 'Şantiyeye / projeye göre' : \App\Support\Labels::project() . 'ye göre' }}</option>
            </select>
        </label>
        <a href="{{ route('sales-summary.print', ['group' => $groupBy]) }}" target="_blank"
           style="display:inline-block;padding:8px 16px;border-radius:8px;background:#0B7350;color:#fff;font-size:13px;text-decoration:none;">
            Yazdır / PDF
        </a>
    </div>

    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:13px;">
            <thead>
                <tr style="background:#f0f0f0;text-align:left;">
                    <th style="border:1px solid #ccc;padding:6px 10px;">{{ $groupLabel }}</th>
                    <th style="border:1px solid #ccc;padding:6px 10px;text-align:right;">Brüt Satış</th>
                    @if ($hasDisc)
                        <th style="border:1px solid #ccc;padding:6px 10px;text-align:right;">İndirim</th>
                    @endif
                    <th style="border:1px solid #ccc;padding:6px 10px;text-align:right;">İade</th>
                    <th style="border:1px solid #ccc;padding:6px 10px;text-align:right;">Net</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $r)
                    <tr>
                        <td style="border:1px solid #ccc;padding:6px 10px;">{{ $r['name'] }}</td>
                        <td style="border:1px solid #ccc;padding:6px 10px;text-align:right;">{{ \App\Support\Money::format($r['gross']) }} ₺</td>
                        @if ($hasDisc)
                            <td style="border:1px solid #ccc;padding:6px 10px;text-align:right;color:#b45309;">{{ \App\Support\Money::format($r['disc']) }} ₺</td>
                        @endif
                        <td style="border:1px solid #ccc;padding:6px 10px;text-align:right;color:#b45309;">{{ \App\Support\Money::format($r['ret']) }} ₺</td>
                        <td style="border:1px solid #ccc;padding:6px 10px;text-align:right;font-weight:bold;">{{ \App\Support\Money::format($r['net']) }} ₺</td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $hasDisc ? 5 : 4 }}" style="text-align:center;color:#888;padding:12px;">Satış yok.</td></tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr style="background:#f7f7f7;font-weight:bold;">
                    <td style="border:1px solid #ccc;padding:6px 10px;">Toplam Net</td>
                    <td colspan="{{ $hasDisc ? 3 : 2 }}" style="border:1px solid #ccc;"></td>
                    <td style="border:1px solid #ccc;padding:6px 10px;text-align:right;">{{ \App\Support\Money::format($totalNet) }} ₺</td>
                </tr>
            </tfoot>
        </table>
    </div>
</x-filament-panels::page>
