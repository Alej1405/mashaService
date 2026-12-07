<?php

namespace App\Filament\Operaciones\Resources\ConteoInventarioResource\Pages;

use App\Filament\Operaciones\Resources\ConteoInventarioResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListConteos extends ListRecords
{
    protected static string $resource = ConteoInventarioResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Nuevo conteo')
                ->mutateFormDataUsing(fn (array $data) => $data + ['user_id' => auth()->id()])
                ->successRedirectUrl(fn ($record) => ConteoInventarioResource::getUrl('edit', ['record' => $record])),
        ];
    }
}
