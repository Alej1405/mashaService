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

        // Macerado: se usa en ml, el kardex va por litro a $20 → $0,02 el ml.
        $macerado = InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Macerado', 'codigo' => 'M' . uniqid(),
            'type' => 'materia_prima', 'measurement_unit_id' => $this->u['ml'], 'purchase_unit_id' => $this->u['l'],
            'conversion_factor' => 1000, 'costo_promedio' => 20, 'stock_actual' => 0, 'activo' => true,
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
        // Contra el servicio real del laboratorio, nunca contra una respuesta inventada.
        if (! app(ServicioCostos::class)->configurado()) {
            $this->markTestSkipped('el servicio de costos no está configurado en este entorno');
        }

        // El cliente paga 13,80 con IVA → 12,00 sin IVA; costo 8,10 → margen (12 − 8,10) / 12 = 32,5 %
        app(PrecioPresentacion::class)->guardar($this->p750->fresh(), null, 13.80, true);

        $p = $this->p750->fresh();
        $this->assertEquals(13.80, (float) $p->pvp_estimado);
        $this->assertEquals(32.5, (float) $p->margen_objetivo);
        $this->assertNull($p->costo_estandar);   // el costo no se copia: se lee del kardex cada vez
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

    public function test_sin_iva_el_pvp_se_guarda_como_se_escribio_y_la_tienda_recibe_el_final(): void
    {
        if (! app(ServicioCostos::class)->configurado()) {
            $this->markTestSkipped('el servicio de costos no está configurado en este entorno');
        }

        // Se escribe 12,00 sin IVA: el desglose suma el 15 % y el cliente paga 13,80.
        app(PrecioPresentacion::class)->guardar($this->p750->fresh(), null, 12.00, false);

        $p = $this->p750->fresh();
        $this->assertEquals(12.00, (float) $p->pvp_estimado);
        $this->assertEquals(32.5, (float) $p->margen_objetivo);
        $this->assertEquals(13.80, (float) StoreProduct::withoutGlobalScopes()
            ->where('product_presentation_id', $p->id)->value('precio_venta'));
    }

    public function test_si_los_insumos_no_tienen_costo_manda_el_costo_escrito_a_mano(): void
    {
        if (! app(ServicioCostos::class)->configurado()) {
            $this->markTestSkipped('el servicio de costos no está configurado en este entorno');
        }

        // Una presentación con un insumo sin costo y sin mano de obra ni indirectos.
        $diseno = ProductDesign::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Mezcla sin costos', 'activo' => true]);
        $leche = InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Leche sin costo', 'codigo' => 'L' . uniqid(),
            'type' => 'materia_prima', 'measurement_unit_id' => $this->u['u'], 'costo_promedio' => 0, 'purchase_price' => 0,
            'stock_actual' => 0, 'activo' => true,
        ]);
        $p = ProductPresentation::create(['product_design_id' => $diseno->id, 'nombre' => 'Mezcla 4 kg',
            'activa' => true, 'cantidad_minima_produccion' => 1]);
        ProductFormulaLine::create(['presentation_id' => $p->id, 'inventory_item_id' => $leche->id, 'cantidad' => 1]);

        $servicio = app(PrecioPresentacion::class);
        $sinCosto = $servicio->recalcular($p->fresh(), 'margen', 90, null, false);
        $this->assertEquals(0.0, (float) $sinCosto['resultado']['costo_unitario']['total']);

        // Costo a mano $2 y margen 90 %: 2 / 0,10 = 20,00 sin IVA, 23,00 con IVA.
        $aMano = $servicio->recalcular($p->fresh(), 'margen', 90, null, false, 2.00);
        $this->assertTrue($aMano['resultado']['costo_unitario']['manual']);
        $this->assertEquals(20.00, $aMano['pvp']);
        $this->assertEquals(23.00, (float) $aMano['resultado']['precio']['pvp_con_iva']);

        $servicio->guardar($p->fresh(), 90, 20.00, false, 2.00);
        $this->assertEquals(2.00, (float) $p->fresh()->costo_estandar);
    }

    public function test_el_procesado_bajo_pedido_se_costea_con_su_receta(): void
    {
        if (! app(ServicioCostos::class)->configurado()) {
            $this->markTestSkipped('el servicio de costos no está configurado en este entorno');
        }
        $g  = MeasurementUnit::withoutGlobalScopes()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Gramo', 'abreviatura' => 'g', 'tipo' => 'masa', 'factor' => 1, 'activo' => true])->id;
        $kg = MeasurementUnit::withoutGlobalScopes()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Kilo', 'abreviatura' => 'kg', 'tipo' => 'masa', 'factor' => 1000, 'activo' => true])->id;

        // Azúcar blanca: se compra por kilo a $0,95 (kardex en kg), se usa en gramos.
        $blanca = InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Azúcar blanca', 'codigo' => 'AB' . uniqid(), 'type' => 'materia_prima',
            'measurement_unit_id' => $g, 'purchase_unit_id' => $kg, 'conversion_factor' => 1000,
            'costo_promedio' => 0.95, 'stock_actual' => 10, 'activo' => true,
        ]);

        // Azúcar impalpable: se elabora solo bajo pedido; su receta rinde 1390 g con 1390 g de blanca.
        $semi = ProductDesign::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Azúcar impalpable', 'activo' => true, 'es_semielaborado' => true]);
        $presSemi = ProductPresentation::create(['product_design_id' => $semi->id, 'nombre' => 'Azúcar impalpable',
            'measurement_unit_id' => $g, 'activa' => true, 'cantidad_minima_produccion' => 1390]);
        ProductFormulaLine::create(['presentation_id' => $presSemi->id, 'inventory_item_id' => $blanca->id, 'cantidad' => 1390, 'measurement_unit_id' => $g]);
        $impalpable = InventoryItem::withoutGlobalScopes()->find($presSemi->fresh()->inventory_item_id);
        $impalpable->update(['solo_bajo_pedido' => true, 'measurement_unit_id' => $g]);

        // El gramo de impalpable cuesta lo que el de blanca: 0,95 / 1000.
        $this->assertEquals('0.0009500000', (string) app(ServicioCostos::class)->costoUnitarioDeUso($impalpable->fresh()));

        // La mezcla pide 1390 g de impalpable: materia prima 1390 × 0,00095 = 1,3205.
        $mezcla = ProductDesign::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Mezcla', 'activo' => true]);
        $p = ProductPresentation::create(['product_design_id' => $mezcla->id, 'nombre' => 'Mezcla 4 kg', 'activa' => true, 'cantidad_minima_produccion' => 1]);
        ProductFormulaLine::create(['presentation_id' => $p->id, 'inventory_item_id' => $impalpable->id, 'cantidad' => 1390, 'measurement_unit_id' => $g]);

        $r = app(PrecioPresentacion::class)->recalcular($p->fresh(), 'margen', 30, null, false);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertEquals(1.3205, (float) $r['resultado']['costo_unitario']['materia_prima']);
    }
}
