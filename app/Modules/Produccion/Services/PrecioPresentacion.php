<?php

namespace App\Modules\Produccion\Services;

use App\Models\ProductPresentation;
use App\Models\StoreProduct;
use App\Services\ServicioCostos;

/**
 * Margen ↔ PVP de cada presentación, calculado por el servicio de costos.
 *
 * Al guardar, el PVP (lo que paga el cliente, con IVA) queda en la presentación
 * y baja al producto de la tienda: el precio se define en el diseño, una sola vez.
 */
class PrecioPresentacion
{
    public function __construct(private ServicioCostos $costos) {}

    /**
     * Recalcula a partir de lo que se fijó: el margen (sale el PVP) o el PVP (sale el margen).
     *
     * @return array{ok: bool, margen?: float, pvp?: float, resultado?: array, error?: string}
     */
    public function recalcular(ProductPresentation $p, string $modo, ?float $margen, ?float $pvp, bool $incluyeIva, ?float $costoManual = null): array
    {
        // El PVP escrito es por unidad (1 kg) o por la cantidad base completa (4 kg):
        // el servicio calcula el precio sobre esas unidades y redondea una sola vez.
        $unidades = self::unidadesDelPrecio($p);
        $r = $this->costos->calcular($p, [
            'modo' => $modo, 'margen' => $margen, 'pvp' => $pvp,
            'incluye_iva' => $incluyeIva, 'costo_manual' => $costoManual, 'unidades' => $unidades,
        ]);
        if (! $r['ok'] || empty($r['precio'])) {
            return ['ok' => false, 'error' => $r['error'] ?? 'Sin precio.'];
        }

        // Precio por unidad: además se muestra lo que vale la cantidad base completa, como en una
        // factura: subtotal sin IVA (10,65 × 4 = 42,60) y el IVA sobre ese subtotal (6,39) → 48,99.
        // Lo calcula el mismo servicio, para que no haya otra regla del IVA aquí.
        $base = (float) ($p->productDesign?->cantidad_base ?? 0);
        $r['por_base'] = null;
        if ($base > 0 && $unidades == 1.0) {
            $subtotal = \Brick\Math\BigDecimal::of((string) $r['precio']['pvp_sin_iva'])->multipliedBy((string) $base);
            $b = $this->costos->calcular($p, [
                'modo' => 'pvp', 'margen' => null, 'pvp' => (string) $subtotal,
                'incluye_iva' => false, 'costo_manual' => $costoManual, 'unidades' => $base,
            ]);
            if ($b['ok'] && ! empty($b['precio'])) {
                $r['por_base'] = [
                    'cantidad'    => $base,
                    'unidad'      => $p->productDesign?->unidadBase?->abreviatura ?? '',
                    'costo'       => $b['precio']['costo_unitario'],
                    'pvp_sin_iva' => $b['precio']['pvp_sin_iva'],
                    'iva'         => $b['precio']['iva'],
                    'pvp_con_iva' => $b['precio']['pvp_con_iva'],
                ];
            }
        }

        return [
            'ok'        => true,
            'margen'    => (float) $r['precio']['margen_porcentaje'],
            // El PVP se muestra como se escribe: con o sin IVA, por unidad o por la base.
            'pvp'       => (float) ($incluyeIva ? $r['precio']['pvp_con_iva'] : $r['precio']['pvp_sin_iva']),
            'resultado' => $r,
        ];
    }

    /** 1 si el precio es por unidad de la base; la cantidad base (4) si es por la base completa. */
    public static function unidadesDelPrecio(ProductPresentation $p): float
    {
        $diseno = $p->productDesign;
        $base = (float) ($diseno?->cantidad_base ?? 0);

        return ($diseno && ! $diseno->precio_por_unidad_base && $base > 0) ? $base : 1.0;
    }

    /**
     * Guarda en la presentación el PVP tal como se escribió (con o sin IVA según el
     * diseño), el margen y el costo; a la tienda baja el precio final, con IVA.
     */
    public function guardar(ProductPresentation $p, ?float $margen, ?float $pvp, bool $incluyeIva, ?float $costoManual = null): void
    {
        if ($pvp === null || $pvp <= 0) {
            return;
        }

        $r = $this->recalcular($p, 'pvp', null, $pvp, $incluyeIva, $costoManual);
        // A la tienda va el precio final con IVA, por la misma cantidad en que se escribió.
        $pvpFinal = $r['ok'] ? (float) $r['resultado']['precio']['pvp_con_iva'] : $pvp;

        $p->updateQuietly([
            'margen_objetivo' => $r['ok'] ? $r['margen'] : $margen,
            'pvp_estimado'    => $pvp,
            // No se guarda una copia del costo calculado (se lee del kardex cada vez):
            // solo el escrito a mano, que no existe en ningún otro lado.
            'costo_estandar'  => ($r['ok'] && ($r['resultado']['costo_unitario']['manual'] ?? false)) ? $costoManual : null,
        ]);

        // La tienda vende al precio final: el pedido de la tienda no suma IVA encima.
        StoreProduct::withoutGlobalScopes()
            ->where('product_presentation_id', $p->id)
            ->update(['precio_venta' => $pvpFinal]);
    }
}
