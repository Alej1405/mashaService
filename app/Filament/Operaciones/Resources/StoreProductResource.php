<?php

namespace App\Filament\Operaciones\Resources;

use App\Filament\Operaciones\Resources\StoreProductResource\Pages;
use App\Models\InventoryItem;
use App\Models\MeasurementUnit;
use App\Models\StoreProduct;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\Tabs\Tab;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Illuminate\Support\HtmlString;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

/**
 * Módulo Producto — opera sobre la tabla ÚNICA de productos (store_products).
 *
 * Es la misma tabla que usa la Tienda: un detalle agregado aquí se ve en la
 * Tienda y viceversa (una sola verdad, sin duplicar). Costos, presentaciones e
 * inventario quedan FUERA por decisión de arquitectura (ver memoria).
 *
 * Publicación: aquí (ERP) NO se publica por defecto — el usuario decide con el
 * toggle "Publicar en la tienda". Desde el panel de Tienda sí se publica directo.
 */
class StoreProductResource extends Resource
{
    protected static ?string $model = StoreProduct::class;

    protected static ?string $tenantRelationshipName = 'storeProducts';

    protected static ?string $navigationIcon   = 'heroicon-o-cube';
    protected static ?string $navigationLabel  = 'Catálogo de tienda';
    protected static ?string $navigationGroup  = 'Producto';
    protected static ?string $modelLabel       = 'Producto';
    protected static ?string $pluralModelLabel = 'Productos';
    protected static ?int    $navigationSort   = 4;

    public static function canAccess(): bool
    {
        // En modo AISLAR PRODUCTO es el único visible (se auto-permite).
        if (\App\Helpers\PlanHelper::aislarProducto()) {
            return true;
        }

        return \App\Helpers\PlanHelper::hasModule('tienda');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /** El mismo formulario del panel Tienda: los mismos datos en los dos lados. */
    public static function form(Form $form): Form
    {
        return \App\Filament\Ecommerce\Resources\StoreProductResource::form($form);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('imagen_principal')
                    ->label('')
                    ->disk('public')
                    ->width(48)
                    ->height(48)
                    ->circular(),
                TextColumn::make('nombre')
                    ->label('Producto')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('storeCategory.nombre')
                    ->label('Categoría')
                    ->badge()
                    ->placeholder('Sin categoría'),
                TextColumn::make('precio_venta')
                    ->label('Precio')
                    ->money('USD')
                    ->sortable(),
                \App\Filament\Compartido\VisibilidadProducto::columna(),
                IconColumn::make('publicado')
                    ->label('Publicado')
                    ->boolean(),
                IconColumn::make('destacado')
                    ->label('Destacado')
                    ->boolean(),
            ])
            ->defaultSort('orden')
            ->filters([
                TernaryFilter::make('publicado'),
                TernaryFilter::make('destacado'),
            ])
            ->actions([
                EditAction::make(),
                \App\Filament\Compartido\BorradoSeguro::eliminar(DeleteAction::make()),
            ])
            ->bulkActions([
                \App\Filament\Compartido\VisibilidadProducto::accionMasiva(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListStoreProducts::route('/'),
            'create' => Pages\CreateStoreProduct::route('/create'),
            'edit'   => Pages\EditStoreProduct::route('/{record}/edit'),
        ];
    }
}
