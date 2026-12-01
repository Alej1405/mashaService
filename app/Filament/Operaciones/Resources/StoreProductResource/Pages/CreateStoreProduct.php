<?php

namespace App\Filament\Operaciones\Resources\StoreProductResource\Pages;

use App\Filament\Operaciones\Resources\StoreProductResource;

/** Igual que crear en Tienda: el producto nace con su ítem de inventario y sus existencias. */
class CreateStoreProduct extends \App\Filament\Ecommerce\Resources\StoreProductResource\Pages\CreateStoreProduct
{
    protected static string $resource = StoreProductResource::class;
}
