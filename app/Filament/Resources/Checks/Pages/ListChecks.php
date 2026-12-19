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

        // Elde ya da ciro edilmiş çek yoksa (Muhasebe: hep kendi verdiği çekler) o sekmeler görünmez — kafa karıştırıyordu (kullanıcı 19.12).
        $inHand = \App\Support\CheckEndorsement::anyInHand();
        $endorsed = \App\Models\Check::where('status', \App\Support\CheckEndorsement::STATUS)->exists();

        return array_filter([
            'open' => $tab('Bekleyen', ['issued', 'portfolio']),
            'in_hand' => $inHand ? $tab('Elimdeki', ['portfolio']) : null,
            'given' => $tab('Verdiklerim', ['issued']),
            'endorsed' => $endorsed ? $tab('Ciro ettiklerim', [\App\Support\CheckEndorsement::STATUS]) : null,
            'closed' => $tab('Kapananlar', ['paid', 'collected', 'bounced', 'cancelled']),
            'all' => Tab::make('Hepsi'),
        ]);
    }
}
