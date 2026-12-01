<?php

namespace App\Filament\Compartido;

use App\Shared\Queries\VentasDelProducto;
use Filament\Actions\DeleteAction as DeleteActionPagina;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\DeleteBulkAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Eliminar un producto (diseño, presentación, producto de la tienda o ítem de
 * inventario) solo si no generó ventas ni pedidos. Si generó, la acción se
 * detiene y el usuario ve por qué, en lugar de un error de la base.
 */
final class BorradoSeguro
{
    public static function eliminar(DeleteAction|DeleteActionPagina $accion): DeleteAction|DeleteActionPagina
    {
        return $accion->before(function ($action, Model $record) {
            if ($motivo = app(VentasDelProducto::class)->impedimento($record)) {
                self::avisar($motivo);
                $action->cancel();
            }
        });
    }

    public static function eliminarVarios(DeleteBulkAction $accion): DeleteBulkAction
    {
        return $accion->before(function ($action, Collection $records) {
            $consulta = app(VentasDelProducto::class);
            $bloqueados = $records->filter(fn (Model $r) => $consulta->impedimento($r) !== null);
            if ($bloqueados->isNotEmpty()) {
                self::avisar('No se puede eliminar un producto que generó ventas o pedidos: '
                    . $bloqueados->map(fn (Model $r) => '«' . ($r->nombre ?? $r->name ?? $r->getKey()) . '»')->implode(', ')
                    . '. Quítalos de la selección o desactívalos en lugar de eliminarlos. No se eliminó nada.');
                $action->cancel();
            }
        });
    }

    private static function avisar(string $motivo): void
    {
        Notification::make()->danger()->title('No se puede eliminar')->body($motivo)->persistent()->send();
    }
}
