<?php

namespace App\Filament\Resources\Agreements\Pages;

use App\Filament\Resources\Agreements\AgreementResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListAgreements extends ListRecords
{
    protected static string $resource = AgreementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Tam sayfa (04.12; eskiden yandan açılan pencere).
            Action::make('newAgreement')
                ->label('Yeni anlaşma')
                ->icon('heroicon-o-plus')
                ->url(AgreementResource::getUrl('create')),
        ];
    }
}
