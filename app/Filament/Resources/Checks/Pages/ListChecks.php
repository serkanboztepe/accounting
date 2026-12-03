<?php

namespace App\Filament\Resources\Checks\Pages;

use App\Filament\Resources\Checks\CheckResource;
use App\Support\ChecksExport;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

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
}
