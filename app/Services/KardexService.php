<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\PeriodoContable;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Kardex valorado con promedio ponderado.
 *
 * Es la única puerta por la que se mueve inventario. Nadie incrementa
 * stock_actual a mano: el saldo se deriva de los movimientos, y cada movimiento
 * deja escrito el saldo que produjo.
 *
 * Reglas que implementa (NIC 2 · Sección 13 NIIF para PYMES):
 *   - el promedio se recalcula SOLO en las entradas
 *   - las salidas toman el promedio vigente y no lo alteran
 *   - ninguna salida puede dejar el saldo en negativo
 *   - ningún movimiento entra en un periodo cerrado
 *   - el traslado entre ubicaciones mueve stock pero no toca el costo
 */
class KardexService
{
    /** Motivos que suman al saldo. El resto resta, salvo el traslado. */
    private const ENTRADAS = ['compra', 'ingreso_produccion', 'ajuste_sobrante', 'saldo_inicial'];

    /**
     * Salidas que se valoran al costo que se indica, no al promedio vigente, y
     * que por eso lo recalculan: son entradas en negativo. Es el caso de la
     * devolución o anulación de una compra, que debe salir al costo con el que
     * entró (NIC 2 · Sección 13).
     */
    private const REVERSAS = ['devolucion_compra'];

    /** Escalas: cantidades a 6 decimales, valores a 4, costos unitarios a 10. Redondeo a la mitad hacia arriba. */
    private const CANTIDAD = 6;
    private const VALOR = 4;
    private const COSTO = 10;

    /**
     * Registra un movimiento y devuelve la fila del kardex ya valorada.
     *
     * El kardex se lleva en la unidad de COMPRA del ítem (la de la factura). Quien
     * mueve en la unidad de USO (producción: 900 g) lo dice con en_unidad_de_uso y
     * aquí se convierte (900 g → 0,9 kg). Toda la aritmética es exacta (brick/math).
     *
     * @param  array{
     *   item: InventoryItem, motivo: string, cantidad: float|string, fecha: string,
     *   en_unidad_de_uso?: bool, costo_unitario?: float|string, valor?: float|string,
     *   almacen_id?: int, ubicacion_id?: int,
     *   ubicacion_destino_id?: int, documento?: string, referencia_tipo?: string,
     *   referencia_id?: int, lote?: string, acta?: array{numero: string, fecha: string, archivo?: string}
     * }  $datos
     */
    public function registrar(array $datos): InventoryMovement
    {
        $item     = $datos['item'];
        $motivo   = $datos['motivo'];
        $fecha    = $datos['fecha'];

        $cantidad = ! empty($datos['en_unidad_de_uso'])
            ? $item->loadMissing('presentation')->aUnidadDeKardex((string) $datos['cantidad'])
            : self::dec($datos['cantidad'])->toScale(self::CANTIDAD, RoundingMode::HalfUp);

        if ($cantidad->isNegativeOrZero()) {
            throw new \InvalidArgumentException('La cantidad de un movimiento debe ser mayor que cero.');
        }

        $this->exigirPeriodoAbierto($item->empresa_id, $fecha);

        if ($motivo === 'baja' && empty($datos['acta']['numero'])) {
            throw new \InvalidArgumentException(
                'Una baja de inventario necesita número de acta: sin ella el gasto no es deducible.'
            );
        }

        $datos['almacen_id'] = $datos['almacen_id']
            ?? $this->almacenDeLaUbicacion($datos['ubicacion_id'] ?? null);

        return DB::transaction(function () use ($item, $motivo, $cantidad, $fecha, $datos) {
            $bloqueado = InventoryItem::withoutGlobalScopes()->lockForUpdate()->findOrFail($item->id);

            if ($motivo === 'traslado') {
                return $this->trasladar($bloqueado, $cantidad, $fecha, $datos);
            }

            $esEntrada = in_array($motivo, self::ENTRADAS, true);
            $esReversa = in_array($motivo, self::REVERSAS, true);

            $cantidadAnterior = self::dec($bloqueado->stock_actual);
            $valorAnterior    = self::dec($bloqueado->saldo_valorado);
            $promedioAnterior = self::dec($bloqueado->costo_promedio);

            $valorMovimiento = null;

            if ($esEntrada) {
                // Con el valor del documento (la base de la línea de compra), la entrada vale
                // exactamente eso. El costo unitario se guarda con 10 decimales y sale de ahí.
                $valorMovimiento = isset($datos['valor']) ? self::dec($datos['valor'])->toScale(self::VALOR, RoundingMode::HalfUp) : null;
                $costoUnitario = $valorMovimiento !== null
                    ? $valorMovimiento->dividedBy($cantidad, self::COSTO, RoundingMode::HalfUp)
                    : self::dec($datos['costo_unitario'] ?? 0)->toScale(self::COSTO, RoundingMode::HalfUp);
                $valorMovimiento ??= $cantidad->multipliedBy($costoUnitario)->toScale(self::VALOR, RoundingMode::HalfUp);

                if ($costoUnitario->isNegativeOrZero()) {
                    throw new \InvalidArgumentException(
                        'Una entrada sin costo unitario rompe el kardex: no hay valor que asignar a esas unidades.'
                    );
                }

                $cantidadNueva = $cantidadAnterior->plus($cantidad);

                if ($cantidadAnterior->isNegativeOrZero()) {
                    // Saldo en cero o negativo (se vendió sin stock): la entrada cubre primero
                    // lo que faltaba, a su propio costo, y lo que queda vale ese costo.
                    $promedioNuevo = $costoUnitario;
                    $valorNuevo    = $cantidadNueva->isGreaterThan(0)
                        ? $cantidadNueva->multipliedBy($costoUnitario)->toScale(self::VALOR, RoundingMode::HalfUp)
                        : BigDecimal::zero()->toScale(self::VALOR);
                } elseif ($valorAnterior->isNegativeOrZero() && $cantidadAnterior->isGreaterThan(0)) {
                    // Hay stock pero sin valor: es el histórico que quedó sin costear.
                    // Promediar contra cero inventaría un costo más bajo del real, así
                    // que esta entrada pone el costo de todo el saldo.
                    $promedioNuevo = $costoUnitario;
                    $valorNuevo    = $cantidadNueva->multipliedBy($costoUnitario)->toScale(self::VALOR, RoundingMode::HalfUp);
                } else {
                    $valorNuevo    = $valorAnterior->plus($valorMovimiento)->toScale(self::VALOR, RoundingMode::HalfUp);
                    // El promedio solo se mueve aquí.
                    $promedioNuevo = $cantidadNueva->isGreaterThan(0)
                        ? $valorNuevo->dividedBy($cantidadNueva, self::COSTO, RoundingMode::HalfUp)
                        : BigDecimal::zero();
                }
            } else {
                if ($cantidad->isGreaterThan($cantidadAnterior)) {
                    throw new \RuntimeException(sprintf(
                        'No hay stock suficiente de %s: hay %s y se piden %s.',
                        $bloqueado->nombre, $cantidadAnterior, $cantidad
                    ));
                }

                $cantidadNueva = $cantidadAnterior->minus($cantidad);

                if ($esReversa) {
                    // Sale al costo con el que entró: el promedio se recalcula
                    // sobre lo que queda, como si esa compra no hubiera existido.
                    $costoUnitario = self::dec($datos['costo_unitario'] ?? 0)->toScale(self::COSTO, RoundingMode::HalfUp);

                    if ($costoUnitario->isNegativeOrZero()) {
                        throw new \InvalidArgumentException(
                            'Una devolución de compra necesita el costo con el que entró la mercadería.'
                        );
                    }

                    $valorNuevo = $valorAnterior->minus($cantidad->multipliedBy($costoUnitario))->toScale(self::VALOR, RoundingMode::HalfUp);
                    if ($valorNuevo->isNegative()) {
                        $valorNuevo = BigDecimal::zero()->toScale(self::VALOR);
                    }
                    $promedioNuevo = $cantidadNueva->isGreaterThan(0)
                        ? $valorNuevo->dividedBy($cantidadNueva, self::COSTO, RoundingMode::HalfUp)
                        : BigDecimal::zero();
                } else {
                    // La salida se valora al promedio vigente y no lo modifica.
                    $costoUnitario = $promedioAnterior;
                    $valorNuevo    = $valorAnterior->minus($cantidad->multipliedBy($costoUnitario))->toScale(self::VALOR, RoundingMode::HalfUp);
                    $promedioNuevo = $cantidadNueva->isGreaterThan(0) ? $promedioAnterior : BigDecimal::zero();
                }
            }

            $movimiento = InventoryMovement::create([
                'empresa_id'           => $bloqueado->empresa_id,
                'inventory_item_id'    => $bloqueado->id,
                'type'                 => $esEntrada ? 'entrada' : 'salida',
                'motivo'               => $motivo,
                'almacen_id'           => $datos['almacen_id'] ?? null,
                'ubicacion_almacen_id' => $datos['ubicacion_id'] ?? null,
                'quantity'             => (string) $cantidad,
                'unit_price'           => (string) $costoUnitario,
                'total'                => (string) ($valorMovimiento ?? $cantidad->multipliedBy($costoUnitario)->toScale(self::VALOR, RoundingMode::HalfUp)),
                'saldo_cantidad'       => (string) $cantidadNueva,
                'costo_promedio'       => (string) $promedioNuevo,
                'saldo_valor'          => (string) $valorNuevo,
                'lote'                 => $datos['lote'] ?? null,
                'acta_numero'          => $datos['acta']['numero']  ?? null,
                'acta_fecha'           => $datos['acta']['fecha']   ?? null,
                'acta_archivo'         => $datos['acta']['archivo'] ?? null,
                'journal_entry_id'     => $datos['asiento_id'] ?? null,
                'reference_type'       => $datos['referencia_tipo'] ?? null,
                'reference_id'         => $datos['referencia_id']   ?? null,
                'description'          => $datos['documento'] ?? null,
                'date'                 => $fecha,
                'user_id'              => auth()->id(),
            ]);

            $bloqueado->forceFill([
                'stock_actual'   => (string) $cantidadNueva,
                'costo_promedio' => (string) $promedioNuevo,
                'saldo_valorado' => (string) $valorNuevo,
            ])->save();

            $this->moverStockDeUbicacion(
                $bloqueado,
                $datos['almacen_id'] ?? null,
                $datos['ubicacion_id'] ?? null,
                $esEntrada ? $cantidad : $cantidad->negated(),
            );

            return $movimiento;
        });
    }

    /**
     * Corrige lo que entró con una compra (la factura dice 1 funda y entraron 2 kg).
     * El valor de la línea es el de la factura y no cambia: el costo unitario sale de
     * él (0,95 / 2 = 0,475 el kg). Después se recorre el kardex del ítem en orden.
     */
    public function corregirCantidadDeCompra(InventoryMovement $movimiento, BigDecimal|string $cantidad): void
    {
        $cantidad = self::dec($cantidad)->toScale(self::CANTIDAD, RoundingMode::HalfUp);
        if ($movimiento->motivo !== 'compra' || $cantidad->isNegativeOrZero()) {
            throw new \InvalidArgumentException('Solo se corrige la cantidad de una compra, y debe ser mayor que cero.');
        }
        $this->exigirPeriodoAbierto($movimiento->empresa_id, (string) $movimiento->date);

        DB::transaction(function () use ($movimiento, $cantidad) {
            $total = self::dec($movimiento->total);
            $movimiento->forceFill([
                'quantity'   => (string) $cantidad,
                'unit_price' => (string) $total->dividedBy($cantidad, self::COSTO, RoundingMode::HalfUp),
            ])->saveQuietly();

            $this->recorrer(InventoryItem::withoutGlobalScopes()->findOrFail($movimiento->inventory_item_id));
        });
    }

    /**
     * Aplica las reglas del kardex a todo el historial de un ítem. Lo usa la migración
     * que recalcula el kardex de todas las empresas cuando cambian las reglas.
     */
    public function recorrerTodo(InventoryItem $item): void
    {
        DB::transaction(fn () => $this->recorrer($item));
    }

    private function recorrer(InventoryItem $item): void
    {
        $bloqueado = InventoryItem::withoutGlobalScopes()->lockForUpdate()->findOrFail($item->id);
        $movs = InventoryMovement::withoutGlobalScopes()->where('inventory_item_id', $bloqueado->id)
            ->orderBy('date')->orderBy('id')->get();

        $cant = BigDecimal::zero();
        $valor = BigDecimal::zero();
        $prom = BigDecimal::zero();

        foreach ($movs as $m) {
            $q = self::dec($m->quantity);
            $cu = self::dec($m->unit_price);
            $total = self::dec($m->total);

            if ($m->motivo !== 'traslado') {
                if (in_array($m->motivo, self::ENTRADAS, true)) {
                    if (! $cant->isGreaterThan(0)) {
                        // Saldo en cero o negativo: la entrada cubre lo que faltaba a su costo.
                        $cant = $cant->plus($q);
                        $prom = $cu;
                        $valor = $cant->isGreaterThan(0)
                            ? $cant->multipliedBy($cu)->toScale(self::VALOR, RoundingMode::HalfUp)
                            : BigDecimal::zero()->toScale(self::VALOR);
                    } else {
                        $cant = $cant->plus($q);
                        $valor = $valor->plus($total)->toScale(self::VALOR, RoundingMode::HalfUp);
                        $prom = $valor->dividedBy($cant, self::COSTO, RoundingMode::HalfUp);
                    }
                } else {
                    $esReversa = in_array($m->motivo, self::REVERSAS, true);
                    if (! $esReversa) {
                        $cu = $prom;   // las salidas van al promedio vigente
                    }
                    $total = $q->multipliedBy($cu)->toScale(self::VALOR, RoundingMode::HalfUp);
                    $cant = $cant->minus($q);
                    $valor = $valor->minus($total)->toScale(self::VALOR, RoundingMode::HalfUp);
                    if ($valor->isNegative()) {
                        $valor = BigDecimal::zero()->toScale(self::VALOR);
                    }
                    if ($esReversa || ! $cant->isGreaterThan(0)) {
                        $prom = $cant->isGreaterThan(0) ? $valor->dividedBy($cant, self::COSTO, RoundingMode::HalfUp) : BigDecimal::zero();
                    }
                }
            }

            $m->forceFill([
                'unit_price' => (string) $cu, 'total' => (string) $total,
                'saldo_cantidad' => (string) $cant, 'costo_promedio' => (string) $prom, 'saldo_valor' => (string) $valor,
            ])->saveQuietly();
        }

        $bloqueado->forceFill([
            'stock_actual' => (string) $cant, 'costo_promedio' => (string) $prom, 'saldo_valorado' => (string) $valor,
        ])->saveQuietly();
    }

    /** Un valor de la base o del llamador como decimal exacto (nunca pasa por float). */
    private static function dec(BigDecimal|string|int|float|null $valor): BigDecimal
    {
        return BigDecimal::of(is_float($valor) ? (string) $valor : ($valor ?? 0));
    }

    /**
     * Traslado entre ubicaciones: cambia dónde está, no cuánto vale.
     * Por eso no genera asiento contable ni toca el promedio.
     */
    private function trasladar(InventoryItem $item, BigDecimal $cantidad, string $fecha, array $datos): InventoryMovement
    {
        $origen  = $datos['ubicacion_id'] ?? null;
        $destino = $datos['ubicacion_destino_id'] ?? null;

        if (! $origen || ! $destino || $origen === $destino) {
            throw new \InvalidArgumentException('Un traslado necesita una ubicación de origen y otra distinta de destino.');
        }

        $disponible = self::dec(InventoryStock::withoutGlobalScopes()
            ->where('inventory_item_id', $item->id)
            ->where('ubicacion_almacen_id', $origen)
            ->value('cantidad'));

        if ($cantidad->isGreaterThan($disponible)) {
            throw new \RuntimeException("En esa ubicación solo hay {$disponible} y se piden {$cantidad}.");
        }

        $this->moverStockDeUbicacion($item, $datos['almacen_id'] ?? null, $origen, $cantidad->negated());
        $this->moverStockDeUbicacion($item, $datos['almacen_destino_id'] ?? ($datos['almacen_id'] ?? null), $destino, $cantidad);

        return InventoryMovement::create([
            'empresa_id'           => $item->empresa_id,
            'inventory_item_id'    => $item->id,
            'type'                 => 'salida',
            'motivo'               => 'traslado',
            'almacen_id'           => $datos['almacen_id'] ?? null,
            'ubicacion_almacen_id' => $origen,
            'quantity'             => (string) $cantidad,
            'unit_price'           => (string) self::dec($item->costo_promedio),
            'total'                => 0,
            'saldo_cantidad'       => (string) self::dec($item->stock_actual),
            'costo_promedio'       => (string) self::dec($item->costo_promedio),
            'saldo_valor'          => (string) self::dec($item->saldo_valorado),
            'description'          => $datos['documento'] ?? 'Traslado interno',
            'date'                 => $fecha,
            'user_id'              => auth()->id(),
        ]);
    }

    private function moverStockDeUbicacion(InventoryItem $item, ?int $almacenId, ?int $ubicacionId, BigDecimal $delta): void
    {
        $almacenId ??= $this->almacenDeLaUbicacion($ubicacionId);

        if (! $almacenId) {
            return;
        }

        $fila = InventoryStock::withoutGlobalScopes()->firstOrCreate(
            [
                'inventory_item_id'    => $item->id,
                'almacen_id'           => $almacenId,
                'ubicacion_almacen_id' => $ubicacionId,
            ],
            ['empresa_id' => $item->empresa_id, 'cantidad' => 0],
        );

        $fila->cantidad = (string) self::dec($fila->cantidad)->plus($delta)->toScale(self::CANTIDAD, RoundingMode::HalfUp);
        $fila->save();
    }

    /**
     * Una compra no dice bodega, pero el ítem sí sabe en qué gaveta vive: de ahí
     * se deduce el almacén y el stock por ubicación deja de estar vacío.
     */
    private function almacenDeLaUbicacion(?int $ubicacionId): ?int
    {
        if (! $ubicacionId) {
            return null;
        }

        return \App\Models\UbicacionAlmacen::withoutGlobalScopes()
            ->with('zona')
            ->find($ubicacionId)?->zona?->almacen_id;
    }

    private function exigirPeriodoAbierto(int $empresaId, string $fecha): void
    {
        $momento = \Illuminate\Support\Carbon::parse($fecha);

        if (app(ContabilidadService::class)->permiteCuadre($empresaId, $momento)) {
            return;
        }

        $cerrado = PeriodoContable::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('anio', $momento->year)
            ->where('mes', $momento->month)
            ->whereNotNull('cerrado_en')
            ->exists();

        if ($cerrado) {
            throw new \RuntimeException(
                "El periodo {$momento->month}/{$momento->year} está cerrado: no admite movimientos nuevos."
            );
        }
    }
}
