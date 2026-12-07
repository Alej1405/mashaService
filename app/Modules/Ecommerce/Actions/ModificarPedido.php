<?php

namespace App\Modules\Ecommerce\Actions;

use App\Models\InventoryMovement;
use App\Models\ProductionOrder;
use App\Models\StoreOrder;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Shared\Attributes\Documentado;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Cambia los productos de un pedido que todavía no se factura: cantidades, líneas
 * nuevas y líneas quitadas. La fecha del pedido no cambia.
 *
 * - Una línea que ya estaba conserva su precio; una nueva toma el precio de hoy, con
 *   la misma regla con la que nació el pedido (portal o tienda).
 * - Producción: lo que está en una orden en marcha queda fijo y no se puede bajar;
 *   el resto va a la orden en borrador del pedido, o a una nueva si no hay.
 *   Si el pedido aún no tiene orden, no se crea: nace con el flujo de siempre.
 * - Si el pedido ya descontó inventario al recibirse, solo se puede agregar.
 * - El cambio queda en el historial que el cliente ve en su portal.
 */
#[Documentado(
    grupo: 'Tienda',
    descripcion: 'Modifica los productos de un pedido sin factura, sin cambiar su fecha, y ajusta su producción.',
    tipo: 'action',
)]
final class ModificarPedido
{
    /** Estados en los que el pedido ya está cerrado. */
    private const CERRADOS = ['cancelado', 'entregado'];

    public static function sePuedeModificar(StoreOrder $pedido): bool
    {
        return ! $pedido->sale_id && ! in_array($pedido->estado, self::CERRADOS, true);
    }

    /**
     * @param array<int, array{id?:?int, store_product_id:int, cantidad:float|string, nota?:?string}> $filas
     * @return string el resumen de lo que cambió
     */
    public function handle(StoreOrder $pedido, array $filas): string
    {
        if (! self::sePuedeModificar($pedido)) {
            throw new RuntimeException('El pedido ya tiene factura o está cerrado: sus productos ya no se cambian.');
        }

        $filas = collect($filas)
            ->filter(fn ($f) => ! empty($f['store_product_id']) && (float) ($f['cantidad'] ?? 0) > 0)
            ->values();

        if ($filas->isEmpty()) {
            throw new RuntimeException('El pedido tiene que quedar con al menos un producto.');
        }

        return DB::transaction(function () use ($pedido, $filas) {
            $pedido->load('customer', 'orderItems.product.productPresentation');
            $antes       = $pedido->orderItems->keyBy('id');
            $totalAntes  = (float) $pedido->total;
            $soloAgregar = $this->yaDescontoInventario($pedido);
            $cambios     = [];
            $objetivo    = [];   // id de la línea => [línea, cantidad final]

            $this->validarMinimos($pedido, $filas);

            foreach ($filas as $fila) {
                $cantidad = round((float) $fila['cantidad'], 4);
                $nota     = filled($fila['nota'] ?? null) ? trim($fila['nota']) : null;
                $linea    = $antes->get((int) ($fila['id'] ?? 0));

                if ($linea) {
                    $previa = (float) $linea->cantidad;
                    if ($cantidad < $previa && $soloAgregar) {
                        throw new RuntimeException("El pedido ya descontó inventario al recibirse: «{$linea->nombre_snapshot}» no se puede bajar.");
                    }
                    if ($cantidad != $previa) {
                        $cambios[] = "{$linea->nombre_snapshot}: " . self::cantidad($previa) . ' → ' . self::cantidad($cantidad);
                    }
                    $linea->update([
                        'cantidad' => $cantidad,
                        'subtotal' => round((float) $linea->precio_unitario * $cantidad, 4),
                        'nota'     => $nota,
                    ]);
                } else {
                    $producto = $this->productoPedible($pedido, (int) $fila['store_product_id']);
                    $precio   = $producto->precioPorCantidad($cantidad, $pedido->origen === 'cliente');
                    $linea    = $pedido->orderItems()->create([
                        'store_product_id'  => $producto->id,
                        'inventory_item_id' => $producto->inventarioDeVenta(),
                        'nombre_snapshot'   => $producto->nombre,
                        'precio_unitario'   => $precio,
                        'cantidad'          => $cantidad,
                        'subtotal'          => round($precio * $cantidad, 4),
                        'nota'              => $nota,
                    ]);
                    $cambios[] = "nuevo: {$producto->nombre} × " . self::cantidad($cantidad);
                }

                $objetivo[$linea->id] = [$linea, $cantidad];
            }

            $quitadas = $antes->except(array_keys($objetivo));
            foreach ($quitadas as $linea) {
                if ($soloAgregar) {
                    throw new RuntimeException("El pedido ya descontó inventario al recibirse: «{$linea->nombre_snapshot}» no se puede quitar.");
                }
                $objetivo[$linea->id] = [$linea, 0.0];
                $cambios[] = "quitado: {$linea->nombre_snapshot}";
            }

            $this->ajustarProduccion($pedido, $objetivo);
            $quitadas->each->delete();

            $subtotal = (float) $pedido->orderItems()->sum('subtotal');
            $pedido->update([
                'subtotal' => $subtotal,
                'total'    => max(0, $subtotal - (float) $pedido->descuento),
            ]);

            if ($cambios === []) {
                return 'Sin cambios en los productos.';
            }

            $resumen = implode('; ', $cambios) . '. Total $' . self::dinero($totalAntes) . ' → $' . self::dinero((float) $pedido->total) . '.';
            $pedido->anotar('modificado', $resumen);

            return $resumen;
        });
    }

    /**
     * Lo que está en una orden en marcha queda fijo; lo que falta va a la orden en borrador.
     *
     * @param array<int, array{0:StoreOrderItem, 1:float}> $objetivo
     */
    private function ajustarProduccion(StoreOrder $pedido, array $objetivo): void
    {
        $ordenes = ProductionOrder::withoutGlobalScopes()->where('store_order_id', $pedido->id)->with('lineas')->get();
        if ($ordenes->isEmpty()) {
            return;
        }

        $borrador = $ordenes->firstWhere('estado', 'borrador');
        $enMarcha = $ordenes->where('estado', '!=', 'borrador')->flatMap->lineas;

        foreach ($objetivo as $lineaId => [$linea, $cantidad]) {
            $fija = (float) $enMarcha->where('store_order_item_id', $lineaId)->sum('cantidad');
            if ($cantidad < $fija) {
                throw new RuntimeException('Ya se están produciendo ' . self::cantidad($fija) . " de «{$linea->nombre_snapshot}»: no se puede bajar de esa cantidad.");
            }

            $falta        = round($cantidad - $fija, 4);
            $enBorrador   = $borrador?->lineas->firstWhere('store_order_item_id', $lineaId);
            $presentacion = $linea->product?->productPresentation;

            if ($falta <= 0 || ! $presentacion) {
                $enBorrador?->delete();
                continue;
            }

            if ($enBorrador) {
                $enBorrador->update(['cantidad' => $falta]);
                continue;
            }

            $borrador ??= ProductionOrder::withoutGlobalScopes()->create(
                ['store_order_id' => $pedido->id] + GenerarOrdenProduccionPedido::datosDeOrden($pedido)
            )->setRelation('lineas', collect());

            $borrador->lineas->push(
                $borrador->lineas()->create(GenerarOrdenProduccionPedido::datosDeLinea($linea, $presentacion, $falta))
            );
        }

        if ($borrador) {
            $unidades = (float) $borrador->lineas()->sum('cantidad');
            $unidades > 0 ? $borrador->update(['cantidad_producida' => $unidades]) : $borrador->delete();
        }
    }

    /** El pedido mínimo se cumple por producto, sumando sus líneas. */
    private function validarMinimos(StoreOrder $pedido, Collection $filas): void
    {
        foreach ($filas->groupBy('store_product_id') as $productoId => $grupo) {
            $producto = $pedido->orderItems->firstWhere('store_product_id', (int) $productoId)?->product
                ?? StoreProduct::withoutGlobalScopes()->with('productPresentation')->find($productoId);
            $minimo = $producto?->pedidoMinimo() ?? 1.0;

            if ($minimo > 1 && $grupo->sum(fn ($f) => (float) $f['cantidad']) < $minimo) {
                throw new RuntimeException("El pedido mínimo de «{$producto->nombre}» es " . self::cantidad($minimo) . '.');
            }
        }
    }

    private function productoPedible(StoreOrder $pedido, int $productoId): StoreProduct
    {
        return StoreProduct::withoutGlobalScopes()
            ->with('productPresentation')
            ->where('empresa_id', $pedido->empresa_id)
            ->pedibleParaCliente($pedido->customer)
            ->find($productoId)
            ?? throw new RuntimeException('Uno de los productos ya no está disponible para este cliente.');
    }

    private function yaDescontoInventario(StoreOrder $pedido): bool
    {
        return InventoryMovement::withoutGlobalScopes()
            ->where('empresa_id', $pedido->empresa_id)
            ->where('reference_type', 'store_order')
            ->where('reference_id', $pedido->id)
            ->exists();
    }

    private static function cantidad(float $n): string
    {
        return rtrim(rtrim(number_format($n, 4, ',', '.'), '0'), ',');
    }

    private static function dinero(float $n): string
    {
        return number_format($n, 2, ',', '.');
    }
}
