<?php

namespace App\Filament\Operaciones\Resources;

use App\Filament\Operaciones\Resources\ConteoInventarioResource\Pages;
use App\Filament\Operaciones\Resources\ConteoInventarioResource\RelationManagers\LineasRelationManager;
use App\Models\ConteoInventario;
use App\Models\ConteoInventarioLinea;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Conteo físico: lo que bodega contó en una fecha, cotejado con el ERP. Lo que
 * concuerda se ajusta en el kardex; lo que no, queda por verificar.
 */
class ConteoInventarioResource extends Resource
{
    protected static ?string $model = ConteoInventario::class;

    protected static ?string $tenantRelationshipName = 'conteosInventario';

    protected static ?string $navigationIcon   = 'heroicon-o-clipboard-document-check';
    protected static ?string $navigationLabel  = 'Conteo físico';
    protected static ?string $modelLabel       = 'conteo físico';
    protected static ?string $pluralModelLabel = 'Conteos físicos';
    protected static ?int    $navigationSort   = 3;

    public static function canAccess(): bool
    {
        return \App\Helpers\PlanHelper::hasModule('inventario');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\DatePicker::make('fecha')->label('Fecha del conteo')
                ->required()->default(now())->native(false)->displayFormat('d/m/Y')
                ->helperText('Los ajustes se registran con esta fecha.')
                ->disabled(fn (?ConteoInventario $record) => $record?->tieneLineasAplicadas()),
            Forms\Components\TextInput::make('notas')->label('Notas')->maxLength(500)
                ->placeholder('Quién contó, qué bodega'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('fecha')->label('Fecha')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('notas')->label('Notas')->limit(60)->placeholder('—'),
                Tables\Columns\TextColumn::make('lineas_count')->counts('lineas')->label('Líneas'),
                Tables\Columns\TextColumn::make('por_verificar')->label('Por verificar')->badge()->color('warning')
                    ->state(fn (ConteoInventario $record) => $record->lineas()->whereNull('aplicada_at')->with('item', 'unidad', 'conteo')->get()
                        ->filter(fn ($l) => $l->evaluar()['estado'] === ConteoInventarioLinea::POR_VERIFICAR)->count()),
                Tables\Columns\TextColumn::make('aplicadas')->label('Aplicadas')->badge()->color('info')
                    ->state(fn (ConteoInventario $record) => $record->lineas()->whereNotNull('aplicada_at')->count()),
            ])
            ->defaultSort('fecha', 'desc')
            ->recordUrl(fn (ConteoInventario $record) => static::getUrl('edit', ['record' => $record]))
            ->emptyStateHeading('Todavía no hay conteos')
            ->emptyStateDescription('Crea uno con la fecha en que bodega contó y carga lo que contó.');
    }

    public static function getRelations(): array
    {
        return [LineasRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListConteos::route('/'),
            'edit'  => Pages\RevisarConteo::route('/{record}'),
        ];
    }
}
