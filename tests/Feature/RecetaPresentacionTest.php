<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\InventoryItem;
use App\Models\MeasurementUnit;
use App\Models\ProductDesign;
use App\Models\ProductFormulaLine;
use App\Models\ProductPresentation;
use App\Modules\Produccion\Services\RecetaPresentacion;
use App\Services\ServicioFormulacion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * La receta de una presentación son dos partes: lo que lleva el producto
 * (en el diseño, para su cantidad base) y lo propio del formato (en la
 * presentación: botella, tapa). Producir y costear necesitan las dos.
 *
 * Antes solo se leía la presentación: una orden de Pinteño 750 descargaba la
 * botella y dejaba el líquido fuera del kardex y del costo.
 */
class RecetaPresentacionTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private array $u = [];
    private ProductDesign $diseno;
    private InventoryItem $macerado;
    private InventoryItem $azucar;
    private InventoryItem $agua;
    private InventoryItem $botella;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create([
            'name' => 'Receta', 'slug' => 'receta-' . uniqid(),
            'email' => 'r@rivet.ec', 'activo' => true, 'plan' => 'enterprise',
        ]);

        foreach ([['Mililitro', 'ml', 'volumen', 1], ['Litro', 'l', 'volumen', 1000],
                  ['Gramo', 'g', 'masa', 1], ['Kilo', 'kg', 'masa', 1000],
                  ['Unidad', 'u', 'conteo', 1]] as [$nombre, $abr, $tipo, $factor]) {
            $this->u[$abr] = MeasurementUnit::withoutGlobalScopes()->create([
                'empresa_id' => $this->empresa->id, 'nombre' => $nombre,
                'abreviatura' => $abr, 'tipo' => $tipo, 'factor' => $factor, 'activo' => true,
            ])->id;
        }

        $this->macerado = $this->item('Macerado de sunfo', 'l', 20.00);   // $20 el litro
        $this->azucar   = $this->item('Azúcar invertido', 'kg', 2.00);    // $2 el kilo
        $this->agua     = $this->item('Agua', 'l', 0.00);
        $this->botella  = $this->item('Botella 750', 'u', 1.50, 'insumo');

        // El Pinteño: la receta del líquido para 1000 ml.
        $this->diseno = ProductDesign::create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Pinteño de prueba', 'activo' => true,
            'cantidad_base' => 1000, 'unidad_base_id' => $this->u['ml'],
        ]);
        $this->lineaDiseno($this->macerado, 340, 'ml');
        $this->lineaDiseno($this->azucar, 24, 'g');
        $this->lineaDiseno($this->agua, 660, 'ml');
    }

    private function item(string $nombre, string $unidad, float $costo, string $tipo = 'materia_prima'): InventoryItem
    {
        return InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => $nombre,
            'codigo' => strtoupper(substr(md5($nombre . uniqid()), 0, 8)),
            'type' => $tipo, 'measurement_unit_id' => $this->u[$unidad],
            'purchase_price' => $costo, 'costo_promedio' => $costo,
            'stock_actual' => 0, 'saldo_valorado' => 0, 'activo' => true,
        ]);
    }

    private function lineaDiseno(InventoryItem $i, float $cantidad, string $unidad): void
    {
        ProductFormulaLine::create([
            'product_design_id' => $this->diseno->id, 'inventory_item_id' => $i->id,
            'cantidad' => $cantidad, 'measurement_unit_id' => $this->u[$unidad],
        ]);
    }

    private function presentacion(string $nombre, ?float $capacidad, float $lote = 1, bool $conBotella = true): ProductPresentation
    {
        $p = ProductPresentation::create([
            'product_design_id' => $this->diseno->id, 'nombre' => $nombre,
            'capacidad' => $capacidad, 'measurement_unit_id' => $this->u['ml'],
            'activa' => true, 'cantidad_minima_produccion' => $lote,
        ]);

        if ($conBotella) {
            // El envase va por lote: un lote de N botellas lleva N botellas.
            ProductFormulaLine::create([
                'presentation_id' => $p->id, 'inventory_item_id' => $this->botella->id,
                'cantidad' => $lote, 'measurement_unit_id' => $this->u['u'],
            ]);
        }

        return $p;
    }

    private function cantidades(ProductPresentation $p): array
    {
        return $p->fresh()->lineasReceta()
            ->mapWithKeys(fn ($l) => [$l->inventoryItem->nombre => round((float) $l->cantidad, 4)])
            ->all();
    }

    public function test_la_receta_junta_el_envase_y_el_liquido_escalado(): void
    {
        $c = $this->cantidades($this->presentacion('Pinteño 750', 750));

        // 750 de 1000 ml: cada línea del diseño × 0,75, más la botella.
        $this->assertSame([
            'Botella 750'       => 1.0,
            'Macerado de sunfo' => 255.0,
            'Azúcar invertido'  => 18.0,
            'Agua'              => 495.0,
        ], $c);
    }

    public function test_el_lote_multiplica_las_dos_partes(): void
    {
        // Un lote de 12 botellas de 375 ml: 12 botellas y 12 × 0,375 de receta.
        $c = $this->cantidades($this->presentacion('Pinteño 375 × 12', 375, 12));

        $this->assertSame(12.0, $c['Botella 750']);
        $this->assertSame(1530.0, $c['Macerado de sunfo']);   // 340 × 0,375 × 12
        $this->assertSame(108.0, $c['Azúcar invertido']);     // 24 × 0,375 × 12
    }

    public function test_con_varias_presentaciones_sin_capacidad_no_inventa_y_avisa(): void
    {
        $this->diseno->update(['tiene_multiples_presentaciones' => true]);
        $p = $this->presentacion('Pinteño sin capacidad', null);

        $this->assertSame(['Botella 750' => 1.0], $this->cantidades($p));
        $this->assertNotNull(RecetaPresentacion::aviso($p->fresh()));
    }

    public function test_con_una_sola_presentacion_la_unidad_es_1_de_la_receta(): void
    {
        // Filtro «¿Tiene múltiples presentaciones?» desactivado: se vende por la unidad de la
        // receta (1 ml de una receta de 1000 ml); la receta completa es el lote mínimo.
        $c = $this->cantidades($this->presentacion('Pinteño único', null, 1000, false));

        $this->assertSame(340.0, $c['Macerado de sunfo']);   // lote de 1000 unidades = la receta entera
        $this->assertSame(660.0, $c['Agua']);
    }

    public function test_unidades_distintas_no_se_mezclan(): void
    {
        $this->diseno->update(['tiene_multiples_presentaciones' => true]);
        // Capacidad en litros y base en mililitros: sin conversión, no se escala.
        $p = $this->presentacion('Pinteño en litros', 0.75);
        $p->update(['measurement_unit_id' => $this->u['l']]);

        $this->assertNull(RecetaPresentacion::factorDiseno($p->fresh()));
        $this->assertNotNull(RecetaPresentacion::aviso($p->fresh()));
    }

    public function test_las_lineas_del_diseno_no_se_tocan_en_la_base(): void
    {
        $this->presentacion('Pinteño 750', 750)->fresh()->lineasReceta();

        $this->assertEquals(340, (float) ProductFormulaLine::where('product_design_id', $this->diseno->id)
            ->where('inventory_item_id', $this->macerado->id)->value('cantidad'));
        $this->assertSame(3, ProductFormulaLine::where('product_design_id', $this->diseno->id)->count());
    }

    public function test_el_microservicio_costea_el_liquido_y_la_botella(): void
    {
        if (! app(ServicioFormulacion::class)->configurado()) {
            $this->markTestSkipped('el servicio de formulación no está configurado en este entorno');
        }

        $r = app(ServicioFormulacion::class)->costear($this->presentacion('Pinteño 750', 750)->fresh());

        $this->assertTrue($r['ok'], $r['error'] ?? '');
        // Macerado 0,255 l × $20 = 5,10 · azúcar 0,018 kg × $2 = 0,036 · agua 0 · botella 1,50
        $this->assertEquals(6.636, round($r['costo_unitario'], 4));
    }

    public function test_el_precio_de_compra_se_lleva_a_la_unidad_del_kardex(): void
    {
        if (! app(ServicioFormulacion::class)->configurado()) {
            $this->markTestSkipped('el servicio de formulación no está configurado en este entorno');
        }

        // Se usa en ml y el kardex va por litro a $10: el ml vale $0,01, no $10.
        $macerado = InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Macerado por litro',
            'codigo' => strtoupper(substr(md5(uniqid()), 0, 8)), 'type' => 'materia_prima',
            'measurement_unit_id' => $this->u['ml'], 'purchase_unit_id' => $this->u['l'],
            'conversion_factor' => 1000, 'purchase_price' => 10, 'costo_promedio' => 10,
            'stock_actual' => 0, 'saldo_valorado' => 0, 'activo' => true,
        ]);
        $this->assertEquals(0.01, $macerado->costoPorUnidadDeUso()->toFloat());

        $p = ProductPresentation::create([
            'product_design_id' => $this->diseno->id, 'nombre' => 'Solo macerado',
            'measurement_unit_id' => $this->u['u'], 'activa' => true, 'cantidad_minima_produccion' => 1,
        ]);
        ProductFormulaLine::create([
            'presentation_id' => $p->id, 'inventory_item_id' => $macerado->id,
            'cantidad' => 255, 'measurement_unit_id' => $this->u['ml'],
        ]);

        $r = app(ServicioFormulacion::class)->costear($p->fresh());

        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertEquals(2.55, round($r['costo_unitario'], 4));   // 255 ml × $0,01
    }
}
