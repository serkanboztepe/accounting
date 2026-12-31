<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\Actions\BulkCreateProductsAction;
use App\Filament\Resources\Products\Actions\BulkEditProductsAction;
use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [BulkEditProductsAction::make(), BulkCreateProductsAction::make(), CreateAction::make()];
    }
}
