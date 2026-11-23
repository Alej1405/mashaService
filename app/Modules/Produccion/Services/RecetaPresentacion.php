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
            (float) ($presentacion->capacidad ?? 0),
            (float) ($diseno?->cantidad_base ?? 0),
            (float) ($presentacion->cantidad_minima_produccion ?? 1),
            $presentacion->measurement_unit_id,
            $diseno?->unidad_base_id,
        );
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
    public static function lineasFormulario(array $pres, array $lineasDiseno, float $base, ?int $unidadBase = null): array
    {
        $lineas = array_values($pres['formulaLines'] ?? []);
        $factor = self::factor(
            (float) ($pres['capacidad'] ?? 0),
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

        return "La receta de «{$diseno->nombre}» no se incluye en «{$presentacion->nombre}»: "
            . 'falta la capacidad de la presentación o la cantidad base del diseño, o están en unidades distintas.';
    }
}
