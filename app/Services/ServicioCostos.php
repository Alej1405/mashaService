<?php

namespace App\Services;

use App\Models\InventoryItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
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
                'cantidad'         => $this->cantidadEnUso($l, $l->inventoryItem),
                // Costo de una unidad de USO (g, ml). Un procesado que se elabora solo
                // bajo pedido no tiene kardex: su costo sale de su propia receta.
                'costo_unitario'   => (string) $this->costoUnitarioDeUso($l->inventoryItem),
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
                'pvp'               => $precio['modo'] === 'pvp' ? (string) ($precio['pvp'] ?? 0) : null,
                'pvp_incluye_iva'   => (bool) $precio['incluye_iva'],
                'iva_porcentaje'    => self::ivaVigente($diseno->empresa_id),
                // El precio cubre 1 unidad o la cantidad base completa (ver PrecioPresentacion).
                'unidades'          => (float) ($precio['unidades'] ?? 1),
            ],
            // Solo cuenta si la receta da cero (insumos sin costo registrado).
            'costo_unitario_manual'    => isset($precio['costo_manual']) && $precio['costo_manual'] > 0
                ? (float) $precio['costo_manual'] : null,
        ];
    }

    /** Más niveles que esto no tiene ningún producto real: corta recetas que se contienen a sí mismas. */
    private const PROFUNDIDAD_MAXIMA = 8;

    /**
     * Costo de una unidad de USO del insumo.
     *
     * - Lo normal: el del kardex (o el precio de compra si aún no tiene historia).
     * - Materia prima procesada que se elabora solo bajo pedido (azúcar impalpable):
     *   no tiene stock ni costo propio. Todo en unidad de uso: el valor de su receta
     *   ÷ lo que da su receta. 1390 g de blanca → 1390 g de impalpable: el gramo de
     *   impalpable cuesta lo que el gramo de blanca, y sirve en cualquier receta.
     */
    public function costoUnitarioDeUso(InventoryItem $item, array $visitados = []): BigDecimal
    {
        $receta = $item->product_presentation_id
            ? ProductPresentation::withoutGlobalScopes()->find($item->product_presentation_id)
            : null;

        $seElaboraAlPedir = $item->type === 'materia_prima_procesada' && $item->solo_bajo_pedido && $receta;
        if (! $seElaboraAlPedir || in_array($item->id, $visitados, true) || count($visitados) >= self::PROFUNDIDAD_MAXIMA) {
            return $item->costoPorUnidadDeUso();
        }

        $visitados[] = $item->id;
        $total = BigDecimal::zero();
        $gramos = BigDecimal::zero();   // lo que da la receta, en unidad de uso
        foreach ($receta->lineasReceta() as $linea) {
            if (! $linea->inventoryItem) {
                continue;
            }
            $cantidad = BigDecimal::of($this->cantidadEnUso($linea, $linea->inventoryItem));
            $gramos = $gramos->plus($cantidad);
            $merma = BigDecimal::of((string) ($linea->merma_porcentaje ?? 0));
            if ($merma->isGreaterThan(0) && $merma->isLessThan(100)) {
                // La merma encarece: para que queden 100 g útiles con 20 % de pérdida, 125 g.
                $cantidad = $cantidad->dividedBy(BigDecimal::one()->minus($merma->dividedBy(100, 10, RoundingMode::HalfUp)), 10, RoundingMode::HalfUp);
            }
            $total = $total->plus($cantidad->multipliedBy($this->costoUnitarioDeUso($linea->inventoryItem, $visitados)));
        }

        // Valor de una unidad de uso del procesado = valor de su receta ÷ lo que da su receta
        // en unidad de uso: 1390 g de blanca dan 1390 g de impalpable.
        return $gramos->isGreaterThan(0)
            ? $total->dividedBy($gramos, 10, RoundingMode::HalfUp)
            : BigDecimal::zero();
    }

    /** La línea de la receta en la unidad de USO del ítem: si la receta la pide en la de compra, se multiplica. */
    private function cantidadEnUso(ProductFormulaLine $linea, InventoryItem $item): string
    {
        $cantidad = BigDecimal::of((string) $linea->cantidad);

        if ($linea->measurement_unit_id && $item->purchase_unit_id
            && $linea->measurement_unit_id === $item->purchase_unit_id
            && $item->purchase_unit_id !== $item->measurement_unit_id) {
            $cantidad = $cantidad->multipliedBy($item->usoPorUnidadDeKardex());
        }

        return (string) $cantidad->toScale(6, RoundingMode::HalfUp);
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
