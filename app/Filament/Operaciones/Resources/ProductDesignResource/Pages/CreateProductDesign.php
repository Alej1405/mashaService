<?php

namespace App\Filament\Operaciones\Resources\ProductDesignResource\Pages;

use App\Filament\Operaciones\Resources\ProductDesignResource;
use Filament\Resources\Pages\CreateRecord;

class CreateProductDesign extends CreateRecord
{
    use \App\Filament\Concerns\RegresaAlListado;

    protected static string $resource = ProductDesignResource::class;
}
