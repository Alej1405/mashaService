<?php

namespace App\Modules\Produccion\Services;

use App\Models\InventoryItem;
use App\Models\ProductionOrderLinea;
use App\Models\StoreOrder;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Qué materiales necesita un pedido para producirse, sumados por insumo, contra lo
 * que hay en bodega. Es la receta de cada producto escalada a lo pedido (regla de
 * tres por lote, con merma), la misma cuenta que usa la liquidación al descontar.
 *
 * Un procesado que se elabora solo al pedir no se compara con la bodega: se marca
 * para prepararlo antes de iniciar la producción. La bodega es el stock total del
 * ítem; los pedidos que compiten por el mismo insumo se verán con la corrida.
 */
class MaterialesDePedido
{
    /**
     * @return array{materiales: list<array{item: InventoryItem, necesario: BigDecimal, en_bodega: BigDecimal, se_prepara: bool}>, avisos: list<string>}
     */
    public function handle(StoreOrder $pedido): array
    {
        $lineas = ProductionOrderLinea::whereHas('orden', fn ($q) => $q->where('store_order_id', $pedido->id))
            ->with('productPresentation.productDesign.unidadBase')->get();

        $materiales = [];
        $avisos = [];

        foreach ($lineas as $linea) {
            $presentacion = $linea->productPresentation;
            if (! $presentacion) {
                continue;
            }

            if ($aviso = RecetaPresentacion::aviso($presentacion)) {
                $avisos[] = "{$linea->descripcion}: {$aviso}";
            }

            // Las líneas de la receta van por lote: lo pedido / lote.
            $lote = BigDecimal::of((string) max((float) $presentacion->cantidad_minima_produccion, 0.0001));
            $veces = BigDecimal::of((string) $linea->cantidad)->dividedBy($lote, 10, RoundingMode::HalfUp);

            foreach (RecetaPresentacion::lineas($presentacion) as $l) {
                $item = $l->inventoryItem;
                if (! $item) {
                    continue;
                }

                $materiales[$item->id] ??= [
                    'item'       => $item,
                    'necesario'  => BigDecimal::zero(),
                    'en_bodega'  => $item->stockEnUnidadDeUso(),
                    'se_prepara' => $item->type === 'materia_prima_procesada' && $item->solo_bajo_pedido,
                ];
                $materiales[$item->id]['necesario'] = $materiales[$item->id]['necesario']->plus(RecetaPresentacion::necesario($l, $veces));
            }
        }

        return ['materiales' => array_values($materiales), 'avisos' => array_values(array_unique($avisos))];
    }
}
