<?php

namespace App\Filament\Operaciones\Resources\InventarioResource\Pages;

use App\Filament\Operaciones\Resources\InventarioResource;
use App\Models\InventoryMovement;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

/**
 * Ficha del ítem con su kardex valorado.
 *
 * Es la pantalla del producto: cuánto hay, dónde está, cuánto vale y cómo se
 * movió su costo. Editar los datos es una acción sobre esta pantalla, no una
 * pantalla aparte.
 */
class FichaItem extends ViewRecord
{
    protected static string $resource = InventarioResource::class;
    protected static string $view     = 'filament.operaciones.ficha-item';

    public function getTitle(): string
    {
        return $this->record->nombre;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('registrar_movimiento')
                ->label('Registrar movimiento')
                ->icon('heroicon-o-arrows-right-left')
                ->url(fn (): string => \App\Filament\Operaciones\Pages\RegistrarMovimiento::getUrl() . '?item=' . $this->record->id),
            Actions\EditAction::make()->label('Editar datos')->slideOver()
                ->using(fn ($record, array $data) => \App\Filament\Operaciones\Resources\InventarioResource::guardarConReceta($data, $record)),
            Actions\Action::make('etiqueta')
                ->label('Etiqueta')
                ->icon('heroicon-o-qr-code')
                ->color('gray')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Cerrar')
                ->modalContent(fn (): \Illuminate\Support\HtmlString => new \Illuminate\Support\HtmlString(
                    '<div style="display:flex;gap:18px;align-items:center;padding:16px">'
                    . '<div style="flex-shrink:0">' . $this->record->qrSvg(140) . '</div>'
                    . '<div><p style="font-size:12px;color:#64748b">' . e($this->record->codigo) . '</p>'
                    . '<p style="font-size:24px;font-weight:700">' . e($this->ubicacion() ?? 'sin ubicar') . '</p>'
                    . '<p style="font-size:12px;color:#64748b;margin-top:8px">' . e($this->record->urlQr()) . '</p>'
                    . '<p style="margin-top:12px"><a href="' . route('inventario.etiquetas.pdf', ['item' => $this->record->id, 'empresa' => $this->record->empresa_id])
                    . '" style="display:inline-block;background:#4f46e5;color:#fff;font-weight:700;font-size:13px;padding:8px 14px;border-radius:8px;text-decoration:none">Descargar PDF</a></p>'
                    . '</div></div>'
                )),
        ];
    }

    /** Corregir lo que entró con una compra: el total de la factura se queda, el costo unitario se recalcula. */
    public function corregirCantidadAction(): Actions\Action
    {
        return Actions\Action::make('corregirCantidad')
            ->label('Corregir')
            ->link()
            ->size('xs')
            ->icon('heroicon-m-pencil-square')
            ->modalHeading('Corregir lo que entró con esta compra')
            ->modalDescription('El valor de la factura no cambia: el costo unitario se recalcula y el kardex se recorre de nuevo.')
            ->fillForm(fn (array $arguments) => [
                'cantidad' => (string) (InventoryMovement::withoutGlobalScopes()->find($arguments['movimiento'] ?? 0)?->quantity ?? ''),
            ])
            ->form([
                \Filament\Forms\Components\TextInput::make('cantidad')
                    ->label(fn () => 'Cantidad que entró (' . $this->record->unidadDeKardex() . ')')
                    ->numeric()->required()->minValue(0.000001),
            ])
            ->action(function (array $data, array $arguments) {
                $m = InventoryMovement::withoutGlobalScopes()
                    ->where('inventory_item_id', $this->record->id)
                    ->findOrFail($arguments['movimiento'] ?? 0);
                app(\App\Services\KardexService::class)->corregirCantidadDeCompra($m, (string) $data['cantidad']);
                $this->record->refresh();
                \Filament\Notifications\Notification::make()->title('Compra corregida')->success()->send();
            });
    }

    public function ubicacion(): ?string
    {
        $stock = $this->record->stocks->firstWhere('cantidad', '>', 0) ?? $this->record->stocks->first();

        return $stock?->ubicacion?->codigo_ubicacion;
    }

    protected function getViewData(): array
    {
        $item = $this->record;

        return [
            'item'      => $item,
            'ubicacion' => $this->ubicacion(),
            // El kardex y el stock se leen en la unidad de compra (la de la factura).
            'unidad'    => $item->unidadDeKardex(),
            'bajo'      => $item->stock_minimo > 0 && $item->stock_actual < $item->stock_minimo,
            'kardex'    => InventoryMovement::withoutGlobalScopes()
                ->where('inventory_item_id', $item->id)
                ->orderBy('date')->orderBy('id')
                ->limit(25)
                ->get(),
        ];
    }
}
