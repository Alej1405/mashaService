<?php

namespace App\Filament\Operaciones\Resources\ProductDesignResource\Pages;

use App\Filament\Operaciones\Resources\ProductDesignResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditProductDesign extends EditRecord
{
    use \App\Filament\Concerns\RegresaAlListado;

    protected static string $resource = ProductDesignResource::class;

    protected function getHeaderActions(): array
    {
        return [\App\Filament\Compartido\BorradoSeguro::eliminar(DeleteAction::make())];
    }

    /** Precios de cada presentación: se guardan aparte (van a la presentación y a la tienda). */
    private array $precios = [];

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->precios = $data['_precios'] ?? [];
        unset($data['_precios']);

        return $data;
    }

    protected function afterSave(): void
    {
        $servicio = app(\App\Modules\Produccion\Services\PrecioPresentacion::class);
        $incluyeIva = (bool) $this->record->pvp_incluye_iva;

        foreach ($this->precios as $fila) {
            $p = $this->record->presentations()->find($fila['presentacion_id'] ?? null);
            if ($p) {
                $aviso = $servicio->guardar($p,
                    isset($fila['margen']) && $fila['margen'] !== '' ? (float) $fila['margen'] : null,
                    isset($fila['pvp']) && $fila['pvp'] !== '' ? (float) $fila['pvp'] : null,
                    $incluyeIva,
                    isset($fila['costo_manual']) && $fila['costo_manual'] !== '' ? (float) $fila['costo_manual'] : null);
                if ($aviso) {
                    \Filament\Notifications\Notification::make()->warning()->title('Precio de la tienda sin actualizar')
                        ->body($aviso)->persistent()->send();
                }
            }
        }
    }
}
