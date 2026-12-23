<?php

namespace App\Support;

use App\Models\Party;
use App\Models\Product;
use App\Models\Project;
use App\Models\StockMovement;

/**
 * Stok & satış özet raporları — tek kaynak (sayfa + çıktı + testler ona bağlanır).
 * Tümü yalnız stock_movements'tan türetilir; proje maliyetine dokunmaz.
 */
class StockReporting
{
    /** Ürün bazında Giren / Çıkan / Mevcut. */
    public static function stockRows(): array
    {
        $agg = StockMovement::selectRaw(
            "product_id,
             SUM(CASE WHEN direction = 'in' THEN quantity ELSE 0 END)  AS tin,
             SUM(CASE WHEN direction = 'out' THEN quantity ELSE 0 END) AS tout"
        )->groupBy('product_id')->get()->keyBy('product_id');

        return Product::query()
            ->where('type', Product::TYPE_PRODUCT)
            ->with('unit')
            ->orderBy('name')
            ->get()
            ->map(function (Product $p) use ($agg) {
                $in  = (float) ($agg[$p->id]->tin ?? 0);
                $out = (float) ($agg[$p->id]->tout ?? 0);

                return [
                    'id'      => $p->id,
                    'name'    => $p->name,
                    'unit'    => $p->unit?->code ?? $p->unit?->name ?? '',
                    'in'      => $in,
                    'out'     => $out,
                    'current' => $in - $out,
                ];
            })
            ->toArray();
    }

    /**
     * Satış özeti — cari veya proje bazında: brüt satış, iade, net (iade düşülmüş).
     * $groupBy: 'party' | 'project'
     */
    public static function salesSummary(string $groupBy = 'party'): array
    {
        $col = $groupBy === 'project' ? 'project_id' : 'party_id';

        $rows = StockMovement::query()
            // Yalnız satış iadesi (giren); alış iadesi (çıkan/return) satıştan düşülmez.
            ->where(fn ($q) => $q->where('reason', StockMovement::REASON_SALE)
                ->orWhere(fn ($q) => $q->where('reason', StockMovement::REASON_RETURN)->where('direction', StockMovement::DIRECTION_IN)))
            ->selectRaw(
                "$col AS gid,
                 SUM(CASE WHEN reason = 'sale' THEN amount ELSE 0 END)   AS gross,
                 SUM(CASE WHEN reason = 'return' THEN amount ELSE 0 END) AS ret"
            )
            ->groupBy($col)
            ->get();

        $names = $groupBy === 'project'
            ? Project::pluck('name', 'id')
            : Party::pluck('name', 'id');

        // Toplama indirim (23.12): brüt satır toplamından düşer. Yalnız ürünsüz tutarı olmayan satışlar — ürünsüz tutar zaten
        // bu raporun brütünde yok; onun indirimini düşmek neti olduğundan az gösterirdi.
        $discounts = \App\Models\Sale::query()->where('discount_amount', '>', 0)
            ->where(fn ($q) => $q->whereNull('manual_amount')->orWhere('manual_amount', 0))
            ->selectRaw("$col AS gid, SUM(discount_amount) AS disc")->groupBy($col)->pluck('disc', 'gid');

        return $rows->map(function ($r) use ($names, $discounts) {
            $gross = (float) $r->gross;
            $ret   = (float) $r->ret;
            $disc  = (float) ($discounts[$r->gid ?? ''] ?? 0);

            return [
                'id'    => $r->gid,
                'name'  => $r->gid ? ($names[$r->gid] ?? '—') : 'Belirtilmemiş',
                'gross' => $gross,
                'disc'  => $disc,
                'ret'   => $ret,
                'net'   => $gross - $disc - $ret,
            ];
        })
            ->sortByDesc('net')
            ->values()
            ->toArray();
    }
}
