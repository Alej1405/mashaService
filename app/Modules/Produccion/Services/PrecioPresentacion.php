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
        $r = $this->costos->calcular($p, [
            'modo' => $modo, 'margen' => $margen, 'pvp' => $pvp, 'incluye_iva' => $incluyeIva, 'costo_manual' => $costoManual,
        ]);
        if (! $r['ok'] || empty($r['precio'])) {
            return ['ok' => false, 'error' => $r['error'] ?? 'Sin precio.'];
        }

        return [
            'ok'        => true,
            'margen'    => (float) $r['precio']['margen_porcentaje'],
            // El PVP se muestra en la misma base en que se escribe.
            'pvp'       => (float) ($incluyeIva ? $r['precio']['pvp_con_iva'] : $r['precio']['pvp_sin_iva']),
            'resultado' => $r,
        ];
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
