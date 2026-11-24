<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\ProductFormulaLine;
use App\Models\ProductPresentation;
use App\Models\TarifaIva;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente del microservicio de Costos y PVP (Java, laboratorio).
 *
 * Actúa al DISEÑAR un producto: cuánto cuesta producir una unidad de cada
 * presentación y, con eso, el PVP si se da el margen o el margen si se da el PVP.
 * (En producción manda el servicio de formulación.)
 *
 * El ERP entrega la receta ya en las unidades del kardex y con el costo por esa
 * unidad; el servicio solo trabaja con dinero. Si no responde, el ERP sigue: solo
 * no se puede calcular el precio, y se dice en pantalla.
 */
class ServicioCostos
{
    public function __construct(
        private readonly ?string $base = null,
        private readonly ?string $token = null,
    ) {}

    private function url(): string
    {
        return rtrim((string) ($this->base ?? config('services.costos.url')), '/');
    }

    public function configurado(): bool
    {
        return $this->url() !== '';
    }

    /**
     * @param array{modo: 'margen'|'pvp', margen?: float|null, pvp?: float|null, incluye_iva: bool, costo_manual?: float|null} $precio
     * @return array{ok: bool, costo_unitario?: array, precio?: array|null, lineas?: array, avisos?: array, error?: string}
     */
    public function calcular(ProductPresentation $presentacion, array $precio): array
    {
        if (! $this->configurado()) {
            return ['ok' => false, 'error' => 'El servicio de costos no está configurado.'];
        }

        try {
            $r = Http::timeout(15)->acceptJson()
                ->withToken($this->token ?? config('services.costos.token'))
                ->post($this->url() . '/costos/calcular', $this->peticion($presentacion, $precio));

            if (! $r->successful()) {
                return ['ok' => false, 'error' => $r->json('error') ?: 'El servicio de costos respondió ' . $r->status() . '.'];
            }

            $datos = $r->json();
            // La receta que no se pudo llevar a esta presentación (falta capacidad) también se avisa aquí.
            if ($aviso = \App\Modules\Produccion\Services\RecetaPresentacion::aviso($presentacion)) {
                $datos['avisos'][] = ['nivel' => 'advierte', 'texto' => $aviso];
            }

            return ['ok' => true] + $datos;
        } catch (\Throwable $e) {
            Log::warning('ServicioCostos: sin respuesta', ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'El servicio de costos no respondió.'];
        }
    }

    /** Lo que se le manda al servicio: todo por lote y en unidades del kardex. */
    public function peticion(ProductPresentation $presentacion, array $precio): array
    {
        $presentacion->loadMissing('productDesign.indirectCosts');
        $diseno = $presentacion->productDesign;

        $insumos = $presentacion->lineasReceta()
            ->filter(fn (ProductFormulaLine $l) => $l->inventoryItem)
            ->map(fn (ProductFormulaLine $l) => [
                'nombre'           => $l->inventoryItem->nombre,
                'cantidad'         => round($this->cantidadEnKardex($l, $l->inventoryItem), 6),
                'costo_unitario'   => round($this->costoPorUnidadKardex($l->inventoryItem), 8),
                'merma_porcentaje' => (float) ($l->merma_porcentaje ?? 0),
            ])->values()->all();

        return [
            'insumos'                  => $insumos,
            'lote'                     => max((float) $presentacion->cantidad_minima_produccion, 0.0001),
            'mano_de_obra'             => [
                'personas'              => (float) ($diseno->num_personas ?? 0),
                'costo_mensual_persona' => (float) ($diseno->costo_mano_obra_persona ?? 0),
            ],
            'indirectos'               => $diseno->indirectCosts->map(fn ($c) => [
                'nombre'     => $c->descripcion ?: $c->tipo,
                'monto'      => (float) $c->monto_mensual,
                'frecuencia' => $c->frecuencia ?: 'mensual',
            ])->values()->all(),
            'capacidad_normal_mensual' => (float) ($diseno->capacidad_instalada_mensual ?? 0),
            'precio'                   => [
                'modo'              => $precio['modo'],
                'margen_porcentaje' => $precio['modo'] === 'margen' ? (float) ($precio['margen'] ?? 0) : null,
                'pvp'               => $precio['modo'] === 'pvp' ? (float) ($precio['pvp'] ?? 0) : null,
                'pvp_incluye_iva'   => (bool) $precio['incluye_iva'],
                'iva_porcentaje'    => self::ivaVigente($diseno->empresa_id),
            ],
            // Solo cuenta si la receta da cero (insumos sin costo registrado).
            'costo_unitario_manual'    => isset($precio['costo_manual']) && $precio['costo_manual'] > 0
                ? (float) $precio['costo_manual'] : null,
        ];
    }

    /** La línea de la receta llevada a la unidad del kardex del ítem (misma regla que producción). */
    private function cantidadEnKardex(ProductFormulaLine $linea, InventoryItem $item): float
    {
        $cantidad = (float) $linea->cantidad;

        if ($linea->measurement_unit_id && $item->purchase_unit_id
            && $linea->measurement_unit_id === $item->purchase_unit_id
            && $item->purchase_unit_id !== $item->measurement_unit_id) {
            return $cantidad * max((float) $item->conversion_factor, 0.000001);
        }

        return $cantidad;
    }

    /** El costo real del kardex; si el ítem aún no tiene historia, el precio de compra por unidad de kardex. */
    private function costoPorUnidadKardex(InventoryItem $item): float
    {
        return (float) $item->costo_promedio > 0
            ? (float) $item->costo_promedio
            : $item->precioCompraPorUnidadStock();
    }

    /** IVA general vigente hoy (código 4 del SRI); 15 si la tabla no lo tiene. */
    public static function ivaVigente(?int $empresaId = null): float
    {
        $hoy = now()->toDateString();

        $tarifa = TarifaIva::withoutGlobalScopes()
            ->where('codigo', '4')
            ->where(fn ($q) => $q->whereNull('empresa_id')->orWhere('empresa_id', $empresaId))
            ->where('vigente_desde', '<=', $hoy)
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $hoy))
            ->orderByDesc('vigente_desde')
            ->value('porcentaje');

        return $tarifa !== null ? (float) $tarifa : 15.0;
    }
}
