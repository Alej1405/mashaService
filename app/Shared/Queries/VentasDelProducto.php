<?php

namespace App\Shared\Queries;

use App\Models\InventoryItem;
use App\Models\ProductDesign;
use App\Models\ProductPresentation;
use App\Models\StoreProduct;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Cuántas ventas y pedidos generó un producto, mirado desde cualquiera de sus
 * caras: el diseño, una presentación, el producto de la tienda o el ítem de
 * inventario. Es lo que impide eliminar un producto que ya se vendió: borrarlo
 * dejaría ventas sin producto o se llevaría en cascada las líneas de los pedidos.
 */
final class VentasDelProducto
{
    /** @return array{ventas: int, pedidos: int} */
    public function contar(Model $producto): array
    {
        [$items, $tienda] = $this->caras($producto);

        $ventas = $items ? DB::table('sale_items')->whereIn('inventory_item_id', $items)->distinct()->count('sale_id') : 0;
        $pedidos = ($items || $tienda)
            ? DB::table('store_order_items')
                ->where(fn ($q) => $q->whereIn('store_product_id', $tienda ?: [0])->orWhereIn('inventory_item_id', $items ?: [0]))
                ->distinct()->count('store_order_id')
            : 0;

        return ['ventas' => $ventas, 'pedidos' => $pedidos];
    }

    /** El mensaje para el usuario, o null si se puede eliminar. */
    public function impedimento(Model $producto): ?string
    {
        ['ventas' => $ventas, 'pedidos' => $pedidos] = $this->contar($producto);
        if ($ventas === 0 && $pedidos === 0) {
            return null;
        }

        $nombre = $producto->nombre ?? $producto->name ?? 'este producto';
        $partes = array_filter([
            $ventas ? $ventas . ($ventas === 1 ? ' venta' : ' ventas') : null,
            $pedidos ? $pedidos . ($pedidos === 1 ? ' pedido' : ' pedidos') : null,
        ]);

        return "No se puede eliminar «{$nombre}»: generó " . implode(' y ', $partes)
            . '. Si ya no lo vendes, desactívalo en lugar de eliminarlo.';
    }

    /**
     * Los ítems de inventario y los productos de la tienda que son este producto.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private function caras(Model $producto): array
    {
        if (! ($producto instanceof InventoryItem || $producto instanceof ProductDesign
            || $producto instanceof ProductPresentation || $producto instanceof StoreProduct)) {
            return [[], []];
        }

        // Las presentaciones son el puente: la tienda apunta a una presentación, y la
        // presentación al ítem de inventario que se vende.
        $presentaciones = match (true) {
            $producto instanceof ProductDesign       => ProductPresentation::withoutGlobalScopes()->where('product_design_id', $producto->id)->get(['id', 'inventory_item_id']),
            $producto instanceof ProductPresentation => collect([$producto]),
            $producto instanceof InventoryItem       => ProductPresentation::withoutGlobalScopes()->where('inventory_item_id', $producto->id)->get(['id', 'inventory_item_id']),
            $producto instanceof StoreProduct        => ProductPresentation::withoutGlobalScopes()->whereKey($producto->product_presentation_id)->get(['id', 'inventory_item_id']),
        };

        $tienda = StoreProduct::withoutGlobalScopes()
            ->where(fn ($q) => $q->whereIn('product_presentation_id', $presentaciones->pluck('id')->all() ?: [0])
                ->when($producto instanceof StoreProduct, fn ($q) => $q->orWhere('id', $producto->id)))
            ->pluck('id')->all();

        $items = collect([$producto instanceof InventoryItem ? $producto->id : null])
            ->merge($presentaciones->pluck('inventory_item_id'))
            ->filter()->unique()->values()->all();

        return [$items, $tienda];
    }
}
