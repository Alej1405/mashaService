<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\InventoryItem;
use App\Models\MeasurementUnit;
use App\Models\ProductDesign;
use App\Models\ProductFormulaLine;
use App\Models\ProductPresentation;
use App\Models\StoreProduct;
use App\Modules\Produccion\Services\PrecioPresentacion;
use App\Services\ServicioCostos;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Costo y precio al diseñar: el ERP arma la receta en unidades del kardex y el
 * servicio de Costos y PVP devuelve el costo por unidad y margen ↔ PVP.
 */
class CostoPrecioDisenoTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private array $u = [];
    private ProductPresentation $p750;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create([
            'name' => 'Costos', 'slug' => 'costos-' . uniqid(),
            'email' => 'costos-' . uniqid() . '@rivet.ec', 'activo' => true, 'plan' => 'enterprise',
        ]);
        foreach ([['Mililitro', 'ml', 'volumen', 1], ['Litro', 'l', 'volumen', 1000], ['Unidad', 'u', 'conteo', 1]] as [$n, $a, $t, $f]) {
            $this->u[$a] = MeasurementUnit::withoutGlobalScopes()->create([
                'empresa_id' => $this->empresa->id, 'nombre' => $n, 'abreviatura' => $a, 'tipo' => $t, 'factor' => $f, 'activo' => true,
            ])->id;
        }

        // Macerado: kardex en ml, se compra por litro a $20, sin historia → $0,02 el ml.
        $macerado = InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Macerado', 'codigo' => 'M' . uniqid(),
            'type' => 'materia_prima', 'measurement_unit_id' => $this->u['ml'], 'purchase_unit_id' => $this->u['l'],
            'conversion_factor' => 1000, 'purchase_price' => 20, 'costo_promedio' => 0, 'stock_actual' => 0, 'activo' => true,
        ]);
        $botella = InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Botella', 'codigo' => 'B' . uniqid(),
            'type' => 'insumo', 'measurement_unit_id' => $this->u['u'], 'costo_promedio' => 1.5, 'stock_actual' => 0, 'activo' => true,
        ]);

        $diseno = ProductDesign::create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Pinteño', 'activo' => true,
            'cantidad_base' => 1, 'unidad_base_id' => $this->u['l'],          // receta para 1 litro
            'num_personas' => 2, 'costo_mano_obra_persona' => 600, 'capacidad_instalada_mensual' => 1000,
        ]);
        $diseno->indirectCosts()->create(['tipo' => 'arriendo', 'descripcion' => 'Arriendo', 'monto_mensual' => 300, 'frecuencia' => 'mensual']);
        // La receta pide 0,34 l de macerado (unidad de compra) por litro.
        ProductFormulaLine::create(['product_design_id' => $diseno->id, 'inventory_item_id' => $macerado->id,
            'cantidad' => 0.34, 'measurement_unit_id' => $this->u['l']]);

        $this->p750 = ProductPresentation::create([
            'product_design_id' => $diseno->id, 'nombre' => 'Pinteño 750', 'capacidad' => 0.75,
            'measurement_unit_id' => $this->u['l'], 'activa' => true, 'cantidad_minima_produccion' => 1,
        ]);
        ProductFormulaLine::create(['presentation_id' => $this->p750->id, 'inventory_item_id' => $botella->id,
            'cantidad' => 1, 'measurement_unit_id' => $this->u['u']]);
    }

    public function test_la_peticion_lleva_la_receta_en_unidades_del_kardex(): void
    {
        $q = app(ServicioCostos::class)->peticion($this->p750->fresh(),
            ['modo' => 'margen', 'margen' => 30, 'incluye_iva' => true]);

        $insumos = collect($q['insumos'])->keyBy('nombre');
        // 0,34 l × 0,75 = 0,255 l → 255 ml a $0,02
        $this->assertEquals(255.0, $insumos['Macerado']['cantidad']);
        $this->assertEquals(0.02, $insumos['Macerado']['costo_unitario']);
        $this->assertEquals(1.5, $insumos['Botella']['costo_unitario']);
        $this->assertEquals(1000.0, $q['capacidad_normal_mensual']);
        $this->assertEquals(['personas' => 2.0, 'costo_mensual_persona' => 600.0], $q['mano_de_obra']);
        $this->assertSame('Arriendo', $q['indirectos'][0]['nombre']);
        $this->assertEquals(15.0, $q['precio']['iva_porcentaje']);
    }

    public function test_guardar_deja_el_pvp_final_en_la_presentacion_y_en_la_tienda(): void
    {
        config(['services.costos.url' => 'https://costos.prueba', 'services.costos.token' => 't']);
        Http::fake(['costos.prueba/*' => Http::response([
            'costo_unitario' => ['materia_prima' => 6.6, 'mano_de_obra' => 1.2, 'indirectos' => 0.3, 'total' => 8.1],
            'lineas' => [], 'avisos' => [],
            'precio' => ['costo_unitario' => 8.1, 'pvp_sin_iva' => 12.0, 'iva' => 1.8, 'pvp_con_iva' => 13.8,
                         'utilidad_unitaria' => 3.9, 'margen_porcentaje' => 32.5],
        ])]);

        app(PrecioPresentacion::class)->guardar($this->p750->fresh(), null, 13.80, true);

        $p = $this->p750->fresh();
        $this->assertEquals(13.80, (float) $p->pvp_estimado);
        $this->assertEquals(32.5, (float) $p->margen_objetivo);
        $this->assertEquals(8.1, (float) $p->costo_estandar);
        $this->assertEquals(13.80, (float) StoreProduct::withoutGlobalScopes()
            ->where('product_presentation_id', $p->id)->value('precio_venta'));
    }

    public function test_el_servicio_real_calcula_ida_y_vuelta(): void
    {
        if (! app(ServicioCostos::class)->configurado()) {
            $this->markTestSkipped('el servicio de costos no está configurado en este entorno');
        }
        $servicio = app(PrecioPresentacion::class);

        $ida = $servicio->recalcular($this->p750->fresh(), 'margen', 30, null, true);
        $this->assertTrue($ida['ok'], $ida['error'] ?? '');
        // costo = 255 × 0,02 + 1,50 + 1200/1000 + 300/1000 = 8,10 → sin IVA 8,10/0,70 = 11,57 → con IVA 13,31
        $this->assertEquals(8.1, $ida['resultado']['costo_unitario']['total']);
        $this->assertEquals(13.31, $ida['pvp']);

        $vuelta = $servicio->recalcular($this->p750->fresh(), 'pvp', null, $ida['pvp'], true);
        $this->assertEqualsWithDelta(30, $vuelta['margen'], 0.05);
    }
}
