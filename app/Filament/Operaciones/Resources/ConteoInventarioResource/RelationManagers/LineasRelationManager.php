<?php

namespace App\Filament\Operaciones\Resources\ConteoInventarioResource\RelationManagers;

use App\Models\ConteoInventarioLinea;
use App\Models\InventoryItem;
use App\Models\MeasurementUnit;
use Brick\Math\BigDecimal;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Las líneas del conteo. Cada una muestra qué pasaría al aplicar: la diferencia en
 * la unidad del ítem, su valor y, si no concuerda, por qué queda por verificar.
 */
class LineasRelationManager extends RelationManager
{
    protected static string $relationship = 'lineas';

    protected static ?string $title = 'Lo que se contó';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('descripcion')->label('Producto contado')->required()->maxLength(255)->columnSpanFull(),
            Forms\Components\TextInput::make('cantidad')->label('Cantidad contada')->numeric()->minValue(0)->required(),
            Forms\Components\Select::make('measurement_unit_id')->label('Unidad en que se contó')
                ->options(fn () => MeasurementUnit::query()->where('activo', true)->orderBy('nombre')
                    ->get()->mapWithKeys(fn ($u) => [$u->id => "{$u->nombre} ({$u->abreviatura})"]))
                ->searchable(),
            Forms\Components\Select::make('inventory_item_id')->label('Ítem del ERP')
                ->options(fn () => InventoryItem::query()->where('activo', true)->orderBy('nombre')
                    ->get()->mapWithKeys(fn ($i) => [$i->id => "{$i->nombre} · {$i->unidadDeKardex()}"]))
                ->searchable()
                ->helperText('Si no existe, créalo en Inventario y elígelo aquí.')
                ->columnSpanFull(),
            Forms\Components\Toggle::make('confirmado')->label('Confirmado: es el mismo producto')
                ->helperText('Sin confirmar, la línea no mueve el inventario.'),
            Forms\Components\TextInput::make('costo_unitario')->label('Costo unitario (solo para sobrantes)')
                ->numeric()->minValue(0)->prefix('$')
                ->helperText('En la unidad del ítem. Vacío: el costo promedio del kardex.'),
            Forms\Components\TextInput::make('nota')->label('Nota')->maxLength(500)->columnSpanFull(),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('item.purchaseUnit', 'item.measurementUnit', 'unidad', 'conteo', 'movimiento'))
            ->columns([
                Tables\Columns\TextColumn::make('descripcion')->label('Contado')->wrap()
                    ->description(fn (ConteoInventarioLinea $record) => self::num($record->cantidad) . ' ' . ($record->unidad?->abreviatura ?? '¿unidad?')),
                Tables\Columns\TextColumn::make('item.nombre')->label('Ítem del ERP')->wrap()->placeholder('—')
                    ->description(fn (ConteoInventarioLinea $record) => $record->item
                        ? 'Stock ' . self::num($record->item->stock_actual) . ' ' . $record->item->unidadDeKardex() . ($record->confirmado ? '' : ' · sin confirmar')
                        : null),
                Tables\Columns\TextColumn::make('diferencia')->label('Diferencia')
                    ->state(fn (ConteoInventarioLinea $record) => ($d = $record->evaluar()['diferencia']) ? self::num($d, true) . ' ' . $record->evaluar()['unidad'] : '—'),
                Tables\Columns\TextColumn::make('valor')->label('Valor del ajuste')
                    ->state(fn (ConteoInventarioLinea $record) => ($v = $record->evaluar()['valor']) ? '$' . number_format((float) (string) $v, 2, ',', '.') : '—')
                    ->description(fn (ConteoInventarioLinea $record) => ($c = $record->evaluar()['costo']) ? '$' . self::num($c) . ' c/u' : null),
                Tables\Columns\TextColumn::make('estado')->label('Estado')->badge()->wrap()
                    ->state(fn (ConteoInventarioLinea $record) => ConteoInventarioLinea::ESTADOS[$record->evaluar()['estado']])
                    ->color(fn (ConteoInventarioLinea $record) => match ($record->evaluar()['estado']) {
                        ConteoInventarioLinea::LISTA => 'success', ConteoInventarioLinea::POR_VERIFICAR => 'warning',
                        ConteoInventarioLinea::APLICADA => 'info', default => 'gray',
                    })
                    ->description(fn (ConteoInventarioLinea $record) => $record->evaluar()['motivo'] ?? $record->nota),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('estado')->label('Estado')->options(ConteoInventarioLinea::ESTADOS)
                    ->query(fn (Builder $query, array $data) => filled($data['value'])
                        ? $query->whereIn('id', $this->getOwnerRecord()->lineas()->with('item', 'unidad', 'conteo', 'movimiento')->get()
                            ->filter(fn ($l) => $l->evaluar()['estado'] === $data['value'])->modelKeys())
                        : $query),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()->label('Agregar línea'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->visible(fn (ConteoInventarioLinea $record) => ! $record->aplicada_at),
                Tables\Actions\DeleteAction::make()->visible(fn (ConteoInventarioLinea $record) => ! $record->aplicada_at),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('confirmar')->label('Confirmar emparejamiento')->icon('heroicon-o-check')
                    ->action(fn (Collection $records) => $records->whereNull('aplicada_at')->whereNotNull('inventory_item_id')
                        ->each(fn (Model $l) => $l->update(['confirmado' => true])))
                    ->deselectRecordsAfterCompletion(),
                Tables\Actions\BulkAction::make('verificar')->label('Mandar a verificar')->icon('heroicon-o-flag')->color('warning')
                    ->action(fn (Collection $records) => $records->whereNull('aplicada_at')
                        ->each(fn (Model $l) => $l->update(['confirmado' => false])))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->defaultSort('id')
            ->paginated([25, 50, 100, 'all'])
            ->emptyStateHeading('Todavía no hay líneas')
            ->emptyStateDescription('Importa el CSV de bodega o agrega las líneas una por una.');
    }

    private static function num(BigDecimal|string|float|null $n, bool $signo = false): string
    {
        $f = (float) (string) ($n ?? 0);
        $t = rtrim(rtrim(number_format(abs($f), 4, ',', '.'), '0'), ',');

        return ($signo ? ($f > 0 ? '+' : ($f < 0 ? '−' : '')) : ($f < 0 ? '−' : '')) . $t;
    }
}
