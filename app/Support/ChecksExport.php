<?php

namespace App\Support;

use App\Filament\Resources\Checks\Schemas\CheckForm;
use App\Filament\Resources\Checks\Tables\ChecksTable;
use App\Models\Check;
use Illuminate\Database\Eloquent\Builder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Çekler listesinin Excel dökümü (salt okuma). Ekrandaki süzgeç / arama / sıralama neyse dosyaya o çıkar;
 * metinler listedekiyle aynı yardımcılardan gelir (ChecksTable::purposeOf / statusLabel / daysLeft).
 */
class ChecksExport
{
    /** @return array<int, array<int, mixed>> başlık + satırlar (tutar ve tarihler ham; biçim Excel'de) */
    public static function rows(Builder $query): array
    {
        $rows = [['Yön', 'Kişi / Firma', 'Ne için', 'Tutar (₺)', 'Keşide', 'Vade', 'Kalan', 'Durum', 'Çek No', 'Banka', Labels::project()]];

        $query->with(['party', 'project', 'contractPayment', 'ledgerEntry'])->each(function (Check $r) use (&$rows) {
            $rows[] = [
                CheckForm::directionOf($r->status) === 'received' ? 'Aldığım' : 'Verdiğim',
                $r->party?->name,
                ChecksTable::purposeOf($r),
                (float) $r->amount,
                $r->issue_date,
                $r->due_date,
                ChecksTable::daysLeft($r),
                ChecksTable::statusLabel($r->status),
                $r->check_number,
                $r->bank_name,
                $r->project?->name,
            ];
        });

        return $rows;
    }

    /** .xlsx dosyasını geçici klasöre yazar, yolunu döner. */
    public static function toFile(Builder $query): string
    {
        $rows = self::rows($query);
        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet()->setTitle('Çekler');

        foreach ($rows as $i => $row) {
            foreach ($row as $c => $value) {
                $cell = $sheet->getCell([$c + 1, $i + 1]);
                if ($value instanceof \DateTimeInterface) {
                    $cell->setValue(ExcelDate::PHPToExcel($value));
                    $cell->getStyle()->getNumberFormat()->setFormatCode('dd.mm.yyyy');
                } else {
                    $cell->setValue($value);
                }
            }
        }

        $last = count($rows);
        $sheet->getStyle('D2:D' . max(2, $last + 1))->getNumberFormat()->setFormatCode('#,##0.00');
        if ($last > 1) {
            $sheet->setCellValue('C' . ($last + 1), 'Toplam');
            $sheet->setCellValue('D' . ($last + 1), '=SUM(D2:D' . $last . ')');
            $sheet->getStyle('C' . ($last + 1) . ':D' . ($last + 1))->getFont()->setBold(true);
        }

        $sheet->getStyle('A1:K1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:K' . $last);
        foreach (range('A', 'K') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $path = tempnam(sys_get_temp_dir(), 'checks_') . '.xlsx';
        IOFactory::createWriter($ss, 'Xlsx')->save($path);

        return $path;
    }

    public static function fileName(): string
    {
        return 'Cekler-' . now()->format('Y-m-d') . '.xlsx';
    }
}
