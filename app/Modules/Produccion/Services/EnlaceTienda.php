<?php

namespace App\Modules\Produccion\Services;

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\ProductPresentation;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Models\StoreProductStock;
use Illuminate\Support\Facades\DB;

/**
 * Una presentación del diseño = un producto de la tienda.
 *
 * El camino diseño → tienda ya lo hace PresentacionComoProducto: al guardar una
 * presentación crea su ítem de inventario y su producto de tienda, sin publicar.
 *
 * Esto cubre el otro camino: el producto nació en la tienda (Pinteño) y después
 * se diseñó. Se elige el producto y la presentación lo adopta: queda enlazada a
 * él y a su ítem de inventario, y lo que PresentacionComoProducto acababa de
 * crear de más (producto e ítem sin historia) se borra para no duplicar.
 */
class EnlaceTienda
{
    /**
     * Productos de la tienda de la empresa que todavía no tienen diseño, más el
     * que ya está enlazado a esta presentación (para que el select lo muestre).
     *
     * @return array<int, string> id => nombre
     */
    public static function opciones(int $empresaId, ?int $enlazadoId = null): array
    {
        return StoreProduct::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where(fn ($q) => $q->whereNull('product_presentation_id')
                ->when($enlazadoId, fn ($q) => $q->orWhere('id', $enlazadoId)))
            ->orderBy('nombre')
            ->pluck('nombre', 'id')
            ->all();
    }

    /**
     * Enlaza la presentación al producto de la tienda elegido. Sin elección no
     * hace nada: el producto propio ya lo creó PresentacionComoProducto.
     */
    public static function enlazar(ProductPresentation $presentacion, ?int $productoId): ?StoreProduct
    {
        $presentacion->loadMissing('productDesign');
        $empresaId = $presentacion->productDesign->empresa_id;

        $actual = StoreProduct::withoutGlobalScopes()
            ->where('product_presentation_id', $presentacion->id)->first();

        if ($productoId === null || $actual?->id === $productoId) {
            return $actual;
        }

        return DB::transaction(function () use ($presentacion, $productoId, $empresaId, $actual) {
            // Solo un producto de la misma empresa y sin otro diseño.
            $elegido = StoreProduct::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where(fn ($q) => $q->whereNull('product_presentation_id')
                    ->orWhere('product_presentation_id', $presentacion->id))
                ->with('stockItems')
                ->findOrFail($productoId);

            // El producto que tenía la presentación: si nació recién (sin publicar
            // y sin pedidos) era un duplicado y se borra; si tiene historia, se suelta.
            if ($actual) {
                $sinHistoria = ! $actual->publicado
                    && ! StoreOrderItem::where('store_product_id', $actual->id)->exists();
                if ($sinHistoria) {
                    StoreProductStock::withoutGlobalScopes()->where('store_product_id', $actual->id)->delete();
                    $actual->delete();
                } else {
                    $actual->update(['product_presentation_id' => null]);
                }
            }

            $elegido->update(['product_presentation_id' => $presentacion->id]);
            self::adoptarItem($presentacion, $elegido);

            return $elegido;
        });
    }

    /**
     * Un producto, un ítem de inventario. Si el producto de la tienda ya tenía su
     * ítem (con su stock y su kardex), la presentación usa ese; el que se creó al
     * guardar la presentación, sin movimientos ni stock, se borra.
     */
    private static function adoptarItem(ProductPresentation $presentacion, StoreProduct $producto): void
    {
        $itemTienda = $producto->stockItems->first()?->inventory_item_id;
        $itemNuevo  = $presentacion->inventory_item_id;

        if (! $itemTienda) {
            // El producto no tenía ítem: usa el de la presentación.
            if ($itemNuevo) {
                StoreProductStock::withoutGlobalScopes()->create([
                    'empresa_id' => $producto->empresa_id, 'store_product_id' => $producto->id,
                    'inventory_item_id' => $itemNuevo, 'cantidad' => 1,
                ]);
            }

            return;
        }

        if ($itemTienda === $itemNuevo) {
            return;
        }

        $nuevo = $itemNuevo ? InventoryItem::withoutGlobalScopes()->find($itemNuevo) : null;
        $sinHistoria = $nuevo
            && (float) $nuevo->stock_actual == 0.0
            && ! InventoryMovement::withoutGlobalScopes()->where('inventory_item_id', $nuevo->id)->exists();

        if ($nuevo && ! $sinHistoria) {
            return;   // los dos tienen historia: no se mezcla, queda cada uno con lo suyo
        }

        InventoryItem::withoutGlobalScopes()->whereKey($itemTienda)
            ->update(['product_presentation_id' => $presentacion->id]);
        $presentacion->updateQuietly(['inventory_item_id' => $itemTienda]);
        $nuevo?->delete();
    }
}
