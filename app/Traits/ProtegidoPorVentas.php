<?php

namespace App\Traits;

use App\Exceptions\ProductoConVentas;
use App\Shared\Queries\VentasDelProducto;
use Illuminate\Database\Eloquent\Model;

/**
 * Un producto que generó ventas o pedidos no se elimina, venga de donde venga el
 * borrado (pantalla, API, script). Las pantallas avisan antes con un mensaje
 * (App\Filament\Compartido\BorradoSeguro); esto es la última barrera.
 */
trait ProtegidoPorVentas
{
    public static function bootProtegidoPorVentas(): void
    {
        static::deleting(function (Model $producto) {
            if ($motivo = app(VentasDelProducto::class)->impedimento($producto)) {
                throw new ProductoConVentas($motivo);
            }
        });
    }
}
