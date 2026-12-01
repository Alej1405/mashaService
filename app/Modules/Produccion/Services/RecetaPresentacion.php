<?php

namespace App\Modules\Produccion\Services;

use App\Models\ProductFormulaLine;
use App\Models\ProductPresentation;
use Illuminate\Support\Collection;

/**
 * La receta completa de una presentación, en un solo lugar.
 *
 * La fórmula vive en dos partes:
 *  - el diseño guarda lo que lleva el producto (el líquido, la mezcla) para su
 *    `cantidad_base` (p. ej. 1000 ml);
 *  - la presentación guarda lo propio de ese formato (botella, tapa, etiqueta)
 *    para su lote (`cantidad_minima_produccion`).
 *
 * Producir, costear y planificar necesitan las dos. Aquí se juntan y se
 * devuelven "por lote", que es el formato que ya usan todos los cálculos:
 * cantidad_necesaria = cantidad_linea × unidades_a_producir / lote.
 *
 * La línea del diseño se escala así: cantidad × capacidad / base × lote.
 * Pinteño 750 (base 1000 ml, capacidad 750 ml, lote 1): 340 ml de macerado
 * pasan a 255 ml por botella.
 */
class RecetaPresentacion
{
    /** Relaciones que se cargan en las líneas de las dos partes. */
    private const RELACIONES_LINEA = ['inventoryItem.measurementUnit', 'inventoryItem.presentation', 'measurementUnit'];

    /**
     * Líneas del envase + líneas del diseño escaladas, todas por lote.
     *
     * Las del diseño son copias en memoria (no se guardan): solo cambia su cantidad.
     *
     * @return Collection<int, ProductFormulaLine>
     */
    public static function lineas(ProductPresentation $presentacion): Collection
    {
        $presentacion->loadMissing(array_merge(
            array_map(fn ($r) => "formulaLines.$r", self::RELACIONES_LINEA),
            array_map(fn ($r) => "productDesign.formulaLines.$r", self::RELACIONES_LINEA),
        ));

        $lineas  = $presentacion->formulaLines->values();
        $diseno  = $presentacion->productDesign;
        $factor  = self::factorDiseno($presentacion);

        if (! $diseno || $factor === null) {
            return $lineas;
        }

        $escaladas = $diseno->formulaLines->map(function (ProductFormulaLine $linea) use ($factor) {
            $copia = $linea->replicate();
            $copia->cantidad = round((float) $linea->cantidad * $factor, 6);

            return $copia;
        });

        return $lineas->concat($escaladas)->values();
    }

    /**
     * Cuánto de una línea del diseño entra en un lote de la presentación:
     * capacidad / base × lote. Null si no se puede saber (falta capacidad o
     * base, o están en unidades distintas): entonces no se inventa.
     */
    public static function factorDiseno(ProductPresentation $presentacion): ?float
    {
        $diseno = $presentacion->productDesign;

        return self::factor(
            self::capacidad($presentacion),
            (float) ($diseno?->cantidad_base ?? 0),
            (float) ($presentacion->cantidad_minima_produccion ?? 1),
            $presentacion->measurement_unit_id,
            $diseno?->unidad_base_id,
        );
    }

    /**
     * Cuánto de la receta lleva una unidad. Si el diseño tiene una sola presentación
     * y no se llenó la capacidad, la unidad es 1 de la unidad de la receta (1 kg).
     */
    public static function capacidad(ProductPresentation $presentacion): float
    {
        $capacidad = (float) ($presentacion->capacidad ?? 0);
        $diseno = $presentacion->productDesign;

        // Un solo producto: se vende por la unidad de la receta (1 kg de una receta de 4 kg);
        // la receta completa es el lote mínimo.
        if ($capacidad <= 0 && $diseno && ! $diseno->tiene_multiples_presentaciones) {
            return (float) ($diseno->cantidad_base ?? 0) > 0 ? 1.0 : 0.0;
        }

        return $capacidad;
    }

    /** La misma regla para el formulario del diseño, que trabaja con arreglos. */
    public static function factor(float $capacidad, float $base, float $lote, ?int $unidadCapacidad = null, ?int $unidadBase = null): ?float
    {
        if ($capacidad <= 0 || $base <= 0) {
            return null;
        }
        if ($unidadCapacidad && $unidadBase && $unidadCapacidad !== $unidadBase) {
            return null;
        }

        return $capacidad / $base * max($lote, 0.0001);
    }

    /**
     * Versión para el formulario del diseño (estado en arreglos): las líneas del
     * envase de `$pres` más las del diseño escaladas, por lote.
     */
    public static function lineasFormulario(array $pres, array $lineasDiseno, float $base, ?int $unidadBase = null, bool $unaSola = false): array
    {
        $lineas = array_values($pres['formulaLines'] ?? []);
        $capacidad = (float) ($pres['capacidad'] ?? 0);
        $factor = self::factor(
            $capacidad <= 0 && $unaSola ? ($base > 0 ? 1.0 : 0.0) : $capacidad,
            $base,
            (float) ($pres['cantidad_minima_produccion'] ?? 1),
            isset($pres['measurement_unit_id']) ? (int) $pres['measurement_unit_id'] : null,
            $unidadBase,
        );

        if ($factor === null) {
            return $lineas;
        }

        foreach ($lineasDiseno as $linea) {
            $linea['cantidad'] = round((float) ($linea['cantidad'] ?? 0) * $factor, 6);
            $lineas[] = $linea;
        }

        return $lineas;
    }

    /** La línea de la receta en la unidad de USO del ítem: si la receta la pide en la de compra, se multiplica. */
    public static function cantidadEnUso(ProductFormulaLine $linea, \App\Models\InventoryItem $item): string
    {
        $cantidad = \Brick\Math\BigDecimal::of((string) $linea->cantidad);

        if ($linea->measurement_unit_id && $item->purchase_unit_id
            && $linea->measurement_unit_id === $item->purchase_unit_id
            && $item->purchase_unit_id !== $item->measurement_unit_id) {
            $cantidad = $cantidad->multipliedBy($item->usoPorUnidadDeKardex());
        }

        return (string) $cantidad->toScale(6, \Brick\Math\RoundingMode::HalfUp);
    }

    /**
     * Cuánto pide una línea de la receta para producir `$veces` lotes, en unidad de uso
     * y con su merma: 1 kg de azúcar por lote, 3 lotes, 10 % de merma → 3,333 kg.
     */
    public static function necesario(ProductFormulaLine $linea, \Brick\Math\BigDecimal $veces): \Brick\Math\BigDecimal
    {
        $cantidad = \Brick\Math\BigDecimal::of(self::cantidadEnUso($linea, $linea->inventoryItem))->multipliedBy($veces);

        return self::conMerma($cantidad, $linea->merma_porcentaje);
    }

    /** La cantidad que hay que poner para que, tras perder el % de merma, quede la pedida. */
    public static function conMerma(\Brick\Math\BigDecimal $cantidad, $merma): \Brick\Math\BigDecimal
    {
        $m = \Brick\Math\BigDecimal::of((string) ($merma ?? 0));
        if ($m->isLessThanOrEqualTo(0) || $m->isGreaterThanOrEqualTo(100)) {
            return $cantidad;
        }

        return $cantidad->dividedBy(\Brick\Math\BigDecimal::one()->minus($m->dividedBy(100, 10, \Brick\Math\RoundingMode::HalfUp)), 10, \Brick\Math\RoundingMode::HalfUp);
    }

    /**
     * Aviso para mostrar cuando el diseño tiene receta pero no se puede llevar
     * a esta presentación. Null si no hay nada que avisar.
     */
    public static function aviso(ProductPresentation $presentacion): ?string
    {
        $diseno = $presentacion->productDesign;
        if (! $diseno || $diseno->formulaLines->isEmpty() || self::factorDiseno($presentacion) !== null) {
            return null;
        }

        $base = (float) ($diseno->cantidad_base ?? 0);
        $unidad = $diseno->unidadBase?->abreviatura ?? '';

        if ($base <= 0) {
            return 'La receta no tiene cantidad base: en «Presentaciones y Fórmulas», llena para cuánto está hecha la fórmula.';
        }
        if (self::capacidad($presentacion) <= 0) {
            return "La receta está hecha para " . rtrim(rtrim(number_format($base, 4, ',', '.'), '0'), ',') . " {$unidad}, pero no sé cuánto lleva una unidad de «{$presentacion->nombre}»: "
                . 'llena su Capacidad en «Presentaciones y Fórmulas». Mientras tanto, su costo no incluye la receta.';
        }

        return "La capacidad de «{$presentacion->nombre}» está en otra unidad que la receta ({$unidad}): ponlas en la misma unidad.";
    }
}
