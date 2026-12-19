<?php

namespace App\Filament\Resources\Checks\Pages;

use App\Filament\Resources\Checks\CheckResource;
use App\Support\ChecksExport;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListChecks extends ListRecords
{
    protected static string $resource = CheckResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Ekrandaki süzgeç + arama + sıralama neyse Excel'e o çıkar.
            Action::make('export')->label('Excel\'e aktar')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->action(fn () => response()->download(
                    ChecksExport::toFile($this->getFilteredSortedTableQuery()), ChecksExport::fileName()
                )->deleteFileAfterSend()),
            CreateAction::make(),
        ];
    }

    /**
     * Sekmeler (kullanıcı 19.12, çek ciro): eskiden "Durum" + "Yön" süzgeçleriydi. İlk sekme eski varsayılanla aynı (bekleyen, iki yön).
     * Elimdeki = alınmış, elde duran (ciro edilen buradan düşer) · Verdiklerim = ödenecek · Ciro ettiklerim · Kapananlar.
     */
    public function getTabs(): array
    {
        $tab = fn (string $label, array $statuses) => Tab::make($label)
            ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', $statuses))
            ->badge(fn () => \App\Models\Check::whereIn('status', $statuses)->count() ?: null);

        return [
            'open' => $tab('Bekleyen', ['issued', 'portfolio']),
            'in_hand' => $tab('Elimdeki', ['portfolio']),
            'given' => $tab('Verdiklerim', ['issued']),
            'endorsed' => $tab('Ciro ettiklerim', [\App\Support\CheckEndorsement::STATUS]),
            'closed' => $tab('Kapananlar', ['paid', 'collected', 'bounced', 'cancelled']),
            'all' => Tab::make('Hepsi'),
        ];
    }
}
