<?php

namespace App\Modules\Produccion\Services;

use App\Models\InventoryItem;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderLinea;
use App\Models\ProductPresentation;
use App\Models\StoreOrder;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\KardexService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Liquidación de producción: el costo REAL de lo que se produjo en un pedido.
 *
 *  1. Materia prima: cada producto descuenta del kardex su receta completa × lo
 *     producido, en unidad de uso (900 g de un saldo de 1 kg → quedan 100 g). Un
 *     procesado que se elabora solo al pedir (azúcar impalpable) no tiene stock:
 *     descuenta su propia receta. El costo es el de la salida del kardex.
 *  2. Mano de obra: las jornadas del pedido (horas × personas × tarifa por hora),
 *     repartidas por cantidad producida; si los productos están en unidades
 *     distintas, por su costo de materia prima.
 *  3. Costo real = materia prima + mano de obra. El producto entra al kardex con ese
 *     valor, y el asiento lo deja igual en el libro:
 *     Dr inventario de productos terminados · Cr inventario de materias primas e
 *     insumos · Cr costo de mano de obra directa (mano de obra aplicada).
 */
class LiquidacionProduccion
{
    /** Más niveles que esto no tiene ningún producto real: corta recetas que se contienen a sí mismas. */
    private const PROFUNDIDAD_MAXIMA = 8;

    public function __construct(
        private readonly KardexService $kardex,
        private readonly AccountingService $contabilidad,
    ) {}

    /** @param Collection<int, ProductionOrder> $ordenes las órdenes del pedido que se terminan */
    public function liquidar(StoreOrder $pedido, Collection $ordenes, User $usuario): void
    {
        $ordenes = $ordenes->filter(fn (ProductionOrder $o) => $o->liquidado_at === null)->values();
        if ($ordenes->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($pedido, $ordenes, $usuario) {
            $fecha = now()->toDateString();
            $lineas = $ordenes->flatMap(fn ($o) => $o->lineas()->with('productPresentation', 'inventoryItem')->get());

            // 1. Materia prima por línea, desde el kardex.
            $consumos = [];   // linea_id => [movimientos]
            foreach ($lineas as $linea) {
                $consumos[$linea->id] = $this->consumir($linea, $ordenes->firstWhere('id', $linea->production_order_id), $fecha);
            }

            // 2. Mano de obra del pedido, repartida.
            $manoDeObra = BigDecimal::of((string) $pedido->jornadas()->whereNotNull('fin')->sum('costo_mano_obra'))->toScale(2);
            $reparto = $this->repartir($manoDeObra, $lineas, $consumos);

            // 3. Asiento: el haber por cuenta (2 decimales), el debe por producto cuadrado contra él.
            $haber = [];
            foreach ($consumos as $movimientos) {
                foreach ($movimientos as [$item, $mov]) {
                    $cuenta = AccountingService::getMapeo($pedido->empresa_id, $item->type ?: 'materia_prima', 'salida_produccion');
                    $haber[$cuenta->id] ??= ['cuenta' => $cuenta, 'monto' => BigDecimal::zero(), 'descripcion' => 'Consumo de producción - ' . $cuenta->name];
                    $haber[$cuenta->id]['monto'] = $haber[$cuenta->id]['monto']->plus($mov->total);
                }
            }
            foreach ($haber as &$h) {
                $h['monto'] = $h['monto']->toScale(2, RoundingMode::HalfUp);
            }
            unset($h);
            if ($manoDeObra->isGreaterThan(0)) {
                $cuentaMo = $this->contabilidad->cuentaConPlanBase($pedido->empresa_id, 'mano_de_obra', 'aplicacion_produccion');
                $haber[] = ['cuenta' => $cuentaMo, 'monto' => $manoDeObra, 'descripcion' => 'Mano de obra aplicada - ' . $pedido->numero];
            }
            $totalHaber = array_reduce($haber, fn ($s, $h) => $s->plus($h['monto']), BigDecimal::zero());

            // Valor de cada producto: su materia prima + su mano de obra, a 2 decimales; el
            // último absorbe el centavo del redondeo para que el debe sea igual al haber.
            $valores = [];
            $acumulado = BigDecimal::zero();
            foreach ($lineas->values() as $i => $linea) {
                $mp = $this->sumar($consumos[$linea->id]);
                $valor = $i === $lineas->count() - 1
                    ? $totalHaber->minus($acumulado)
                    : $mp->plus($reparto[$linea->id])->toScale(2, RoundingMode::HalfUp);
                $valores[$linea->id] = $valor;
                $acumulado = $acumulado->plus($valor);
            }

            $debe = [];
            foreach ($lineas as $linea) {
                $item = $linea->inventoryItem;
                $debe[] = [
                    'cuenta'      => AccountingService::getMapeo($pedido->empresa_id, $item?->type ?: 'producto_terminado', 'entrada_produccion'),
                    'monto'       => $valores[$linea->id],
                    'descripcion' => 'Producción terminada - ' . $linea->descripcion,
                ];
            }

            $orden = $ordenes->first();
            $asiento = $this->contabilidad->generarAsientoLiquidacion(
                $orden, $fecha, "Liquidación de producción {$pedido->numero}", $debe, $haber,
            );

            // 4. Entrada de cada producto al kardex con el mismo valor del asiento.
            foreach ($lineas as $linea) {
                $valor = $valores[$linea->id];
                if ($linea->inventoryItem && $valor->isGreaterThan(0)) {
                    $this->kardex->registrar([
                        'item'            => $linea->inventoryItem,
                        'motivo'          => 'ingreso_produccion',
                        'cantidad'        => (string) $linea->cantidad,
                        'valor'           => (string) $valor,
                        'fecha'           => $fecha,
                        'ubicacion_id'    => $linea->inventoryItem->ubicacion_almacen_id,
                        'documento'       => 'Ingreso por producción ' . $orden->referencia . ($linea->lote ? " · lote {$linea->lote}" : ''),
                        'referencia_tipo' => 'production_order',
                        'referencia_id'   => $linea->production_order_id,
                        'lote'            => $linea->lote,
                        'asiento_id'      => $asiento->id,
                    ]);
                }

                $mo = $reparto[$linea->id];
                $linea->update([
                    'costo_mano_obra'     => (string) $mo,
                    'costo_materia_prima' => (string) $valor->minus($mo),
                    'costo_total'         => (string) $valor,
                    'costo_unitario'      => (string) $valor->dividedBy((string) $linea->cantidad, 10, RoundingMode::HalfUp),
                ]);
            }

            \App\Models\InventoryMovement::withoutGlobalScopes()
                ->where('reference_type', 'production_order')
                ->whereIn('reference_id', $ordenes->pluck('id'))
                ->whereNull('journal_entry_id')
                ->update(['journal_entry_id' => $asiento->id]);

            foreach ($ordenes as $o) {
                $suyas = $lineas->where('production_order_id', $o->id);
                $total = $suyas->reduce(fn ($s, $l) => $s->plus($valores[$l->id]), BigDecimal::zero());
                $mo = $suyas->reduce(fn ($s, $l) => $s->plus($reparto[$l->id]), BigDecimal::zero());
                $o->updateQuietly([
                    'costo_total'         => (string) $total,
                    'costo_mano_obra'     => (string) $mo,
                    'costo_materia_prima' => (string) $total->minus($mo),
                    'journal_entry_id'    => $asiento->id,
                    'liquidado_at'        => now(),
                    'liquidado_por'       => $usuario->id,
                ]);
            }
        });
    }

    /**
     * Descuenta del kardex la receta de la línea y devuelve [ítem, movimiento] por insumo.
     *
     * @return array<int, array{0: InventoryItem, 1: \App\Models\InventoryMovement}>
     */
    private function consumir(ProductionOrderLinea $linea, ProductionOrder $orden, string $fecha): array
    {
        $presentacion = $linea->productPresentation;
        if (! $presentacion) {
            return [];
        }

        // Las líneas de la receta van por lote: lo producido / lote.
        $lote = BigDecimal::of((string) max((float) $presentacion->cantidad_minima_produccion, 0.0001));
        $veces = BigDecimal::of((string) $linea->cantidad)->dividedBy($lote, 10, RoundingMode::HalfUp);

        $movimientos = [];
        foreach (RecetaPresentacion::lineas($presentacion) as $l) {
            if ($l->inventoryItem) {
                $cantidad = RecetaPresentacion::necesario($l, $veces);
                $this->descontar($l->inventoryItem, $cantidad, $orden, $fecha, $linea->descripcion, $movimientos, []);
            }
        }

        return $movimientos;
    }

    /**
     * Descuenta una cantidad en unidad de uso. Un procesado que se elabora solo al pedir
     * no tiene stock: se descuenta su receta, en proporción a lo que da (1390 g de blanca
     * dan 1390 g de impalpable).
     */
    private function descontar(InventoryItem $item, BigDecimal $cantidad, ProductionOrder $orden, string $fecha, string $para, array &$movimientos, array $visitados): void
    {
        if ($cantidad->isNegativeOrZero()) {
            return;
        }

        $receta = $item->product_presentation_id ? ProductPresentation::withoutGlobalScopes()->find($item->product_presentation_id) : null;
        $seElaboraAlPedir = $item->type === 'materia_prima_procesada' && $item->solo_bajo_pedido && $receta
            && ! in_array($item->id, $visitados, true) && count($visitados) < self::PROFUNDIDAD_MAXIMA;

        if ($seElaboraAlPedir) {
            $lineas = RecetaPresentacion::lineas($receta)->filter(fn ($l) => $l->inventoryItem);
            $rinde = $lineas->reduce(fn ($s, $l) => $s->plus(RecetaPresentacion::cantidadEnUso($l, $l->inventoryItem)), BigDecimal::zero());
            if ($rinde->isGreaterThan(0)) {
                $proporcion = $cantidad->dividedBy($rinde, 10, RoundingMode::HalfUp);
                foreach ($lineas as $l) {
                    $sub = RecetaPresentacion::necesario($l, $proporcion);
                    $this->descontar($l->inventoryItem, $sub, $orden, $fecha, "{$para} ({$item->nombre})", $movimientos, [...$visitados, $item->id]);
                }

                return;
            }
        }

        $movimientos[] = [$item, $this->kardex->registrar([
            'item'             => $item,
            'motivo'           => 'consumo_produccion',
            'cantidad'         => (string) $cantidad->toScale(6, RoundingMode::HalfUp),
            'en_unidad_de_uso' => true,
            'fecha'            => $fecha,
            'ubicacion_id'     => $item->ubicacion_almacen_id,
            'documento'        => "Consumo por producción {$orden->referencia} · {$para}",
            'referencia_tipo'  => 'production_order',
            'referencia_id'    => $orden->id,
        ])];
    }

    private function sumar(array $movimientos): BigDecimal
    {
        return array_reduce($movimientos, fn ($s, $m) => $s->plus($m[1]->total), BigDecimal::zero());
    }

    /**
     * Mano de obra por línea: por cantidad producida si todas están en la misma unidad;
     * si no, por costo de materia prima. La última línea lleva el resto: la suma es exacta.
     *
     * @return array<int, BigDecimal> linea_id => mano de obra (2 decimales)
     */
    private function repartir(BigDecimal $total, Collection $lineas, array $consumos): array
    {
        $unidades = $lineas->map(fn ($l) => $l->productPresentation?->measurement_unit_id)->unique();
        $porCantidad = $unidades->count() === 1 && $unidades->first() !== null;

        $base = $lineas->mapWithKeys(fn ($l) => [$l->id => $porCantidad ? BigDecimal::of((string) $l->cantidad) : $this->sumar($consumos[$l->id])]);
        $suma = $base->reduce(fn ($s, $b) => $s->plus($b), BigDecimal::zero());

        $reparto = [];
        $asignado = BigDecimal::zero();
        foreach ($lineas->values() as $i => $l) {
            $parte = match (true) {
                $i === $lineas->count() - 1 => $total->minus($asignado),
                $suma->isZero()             => BigDecimal::zero()->toScale(2),
                default                     => $total->multipliedBy($base[$l->id])->dividedBy($suma, 2, RoundingMode::HalfUp),
            };
            $reparto[$l->id] = $parte;
            $asignado = $asignado->plus($parte);
        }

        return $reparto;
    }
}
