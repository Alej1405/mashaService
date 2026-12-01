<?php

namespace App\Modules\Produccion\Services;

use App\Models\ProductPresentation;
use App\Models\StoreProduct;
use App\Services\ServicioCostos;

/**
 * Margen ↔ PVP de cada presentación, calculado por el servicio de costos.
 *
 * Al guardar, el PVP queda en la presentación tal como se escribió, y a la tienda
 * baja el precio final con IVA (lo que paga el cliente): el precio se define en el
 * diseño, una sola vez, y en la tienda y el portal nunca hay precios sin IVA.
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
     *
     * @return string|null aviso para el usuario si el precio de la tienda no se pudo actualizar
     */
    public function guardar(ProductPresentation $p, ?float $margen, ?float $pvp, bool $incluyeIva, ?float $costoManual = null): ?string
    {
        if ($pvp === null || $pvp <= 0) {
            return null;
        }

        $r = $this->recalcular($p, 'pvp', null, $pvp, $incluyeIva, $costoManual);

        $p->updateQuietly([
            'margen_objetivo' => $r['ok'] ? $r['margen'] : $margen,
            'pvp_estimado'    => $pvp,
            // No se guarda una copia del costo calculado (se lee del kardex cada vez):
            // solo el escrito a mano, que no existe en ningún otro lado.
            'costo_estandar'  => ($r['ok'] && ($r['resultado']['costo_unitario']['manual'] ?? false)) ? $costoManual : null,
        ]);

        $final = $this->final($r, $pvp, $incluyeIva);
        if ($final === null) {
            return "El precio de «{$p->nombre}» en la tienda no se actualizó: no se pudo calcular el IVA ({$r['error']}).";
        }

        // La tienda vende al precio final: el pedido de la tienda no suma IVA encima.
        StoreProduct::withoutGlobalScopes()
            ->where('product_presentation_id', $p->id)
            ->update(['precio_venta' => $final]);

        return null;
    }

    /**
     * El precio que va a la tienda: el PVP de la presentación con IVA, por la misma
     * cantidad en que se escribió. Null si no tiene PVP o si el IVA no se pudo calcular.
     */
    public function precioTienda(ProductPresentation $p): ?float
    {
        $pvp = (float) $p->pvp_estimado;
        if ($pvp <= 0) {
            return null;
        }

        $incluyeIva = (bool) $p->productDesign()->withoutGlobalScopes()->value('pvp_incluye_iva');
        $manual = (float) $p->costo_estandar > 0 ? (float) $p->costo_estandar : null;

        return $this->final($this->recalcular($p, 'pvp', null, $pvp, $incluyeIva, $manual), $pvp, $incluyeIva);
    }

    /**
     * El precio con IVA de un cálculo. Si el servicio no respondió, solo vale el PVP que
     * ya se escribió con IVA: uno sin IVA nunca baja a la tienda como si fuera final.
     */
    private function final(array $r, float $pvp, bool $incluyeIva): ?float
    {
        if ($r['ok']) {
            return (float) $r['resultado']['precio']['pvp_con_iva'];
        }

        return $incluyeIva ? $pvp : null;
    }
}
