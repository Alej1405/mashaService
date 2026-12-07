<?php

namespace Tests\Feature;

use App\Models\AccountingMap;
use App\Models\AccountPlan;
use App\Models\ConteoInventario;
use App\Models\ConteoInventarioLinea;
use App\Models\Empresa;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\MeasurementUnit;
use App\Modules\Inventario\Actions\AplicarConteo;
use App\Modules\Inventario\Actions\ImportarConteo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Conteo físico: solo entra al kardex lo que concuerda con el ERP. Lo que no
 * (sin ítem, sin confirmar, otra unidad, sin costo) queda por verificar.
 */
class ConteoInventarioTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private ConteoInventario $conteo;
    /** @var array<string, MeasurementUnit> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create([
            'name' => 'Bodega de prueba', 'slug' => 'conteo-' . uniqid(),
            'email' => 'conteo-' . uniqid() . '@prueba.ec', 'activo' => true,
        ]);

        foreach ([['Gramos', 'g', 'masa', 1], ['Kilos', 'k', 'masa', 1000], ['Mililitro', 'ml', 'volumen', 1], ['Unidad', 'U', 'conteo', 1]] as [$n, $a, $t, $f]) {
            $this->u[$a] = MeasurementUnit::withoutGlobalScopes()->create([
                'empresa_id' => $this->empresa->id, 'nombre' => $n, 'abreviatura' => $a, 'tipo' => $t, 'factor' => $f, 'activo' => true,
            ]);
        }

        $inv    = $this->cuenta('1.1.03.01', 'Inventario de materia prima', 'activo');
        $ingreso = $this->cuenta('4.3.01.01', 'Sobrante de inventario', 'ingreso', 'acreedora');
        $gasto  = $this->cuenta('5.2.01.01', 'Faltante de inventario', 'gasto');
        foreach (['compra_contado' => $inv, 'ajuste_sobrante' => $ingreso, 'ajuste_inventario' => $gasto] as $mov => $cuenta) {
            AccountingMap::withoutGlobalScopes()->create([
                'empresa_id' => $this->empresa->id, 'tipo_item' => 'materia_prima', 'tipo_movimiento' => $mov, 'account_plan_id' => $cuenta->id,
            ]);
        }

        $this->conteo = ConteoInventario::withoutGlobalScopes()->create(['empresa_id' => $this->empresa->id, 'fecha' => '2026-11-24']);
    }

    private function cuenta(string $code, string $name, string $type, string $nature = 'deudora'): AccountPlan
    {
        return AccountPlan::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'code' => $code, 'name' => $name, 'type' => $type,
            'nature' => $nature, 'level' => 4, 'accepts_movements' => true, 'is_active' => true,
        ]);
    }

    /** Maltodextrina en kilos: 4,1 kg a $1,50. */
    private function item(string $unidad = 'k', float $stock = 4.1, float $costo = 1.5): InventoryItem
    {
        return InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'MP-' . uniqid(), 'nombre' => 'Maltodextrina',
            'type' => 'materia_prima', 'measurement_unit_id' => $this->u[$unidad]->id, 'activo' => true,
            'stock_actual' => $stock, 'costo_promedio' => $costo, 'saldo_valorado' => $stock * $costo,
        ]);
    }

    private function linea(array $datos): ConteoInventarioLinea
    {
        return $this->conteo->lineas()->create($datos + ['descripcion' => 'Maltodextrina', 'confirmado' => true]);
    }

    public function test_lo_contado_en_gramos_se_lleva_a_kilos_y_el_faltante_entra_con_su_asiento_y_la_fecha_del_conteo(): void
    {
        $item  = $this->item();
        $linea = $this->linea(['cantidad' => 919, 'measurement_unit_id' => $this->u['g']->id, 'inventory_item_id' => $item->id]);

        $e = $linea->evaluar();
        $this->assertSame(ConteoInventarioLinea::LISTA, $e['estado'], (string) $e['motivo']);
        $this->assertEqualsWithDelta(-3.181, (float) (string) $e['diferencia'], 0.000001);

        $r = app(AplicarConteo::class)->handle($this->conteo);
        $this->assertSame(1, $r['ajustadas']);

        $this->assertEqualsWithDelta(0.919, (float) $item->fresh()->stock_actual, 0.000001);
        $mov = InventoryMovement::withoutGlobalScopes()->findOrFail($linea->fresh()->inventory_movement_id);
        $this->assertSame('ajuste_faltante', $mov->motivo);
        $this->assertSame('2026-11-24', \Illuminate\Support\Carbon::parse($mov->date)->toDateString());

        // El faltante va a gasto contra inventario, no al revés.
        $asiento = JournalEntry::withoutGlobalScopes()->where('referencia_tipo', 'adjustment')->where('referencia_id', $mov->id)->firstOrFail();
        $debe = $asiento->lines()->where('debe', '>', 0)->first();
        $this->assertSame('5.2.01.01', AccountPlan::withoutGlobalScopes()->find($debe->account_plan_id)->code);
        $this->assertEqualsWithDelta(4.77, (float) $debe->debe, 0.01);
    }

    public function test_sin_confirmar_no_mueve_nada(): void
    {
        $item  = $this->item();
        $linea = $this->linea(['cantidad' => 2, 'measurement_unit_id' => $this->u['k']->id, 'inventory_item_id' => $item->id, 'confirmado' => false]);

        $this->assertSame(ConteoInventarioLinea::POR_VERIFICAR, $linea->evaluar()['estado']);
        app(AplicarConteo::class)->handle($this->conteo);

        $this->assertEqualsWithDelta(4.1, (float) $item->fresh()->stock_actual, 0.000001);
        $this->assertNull($linea->fresh()->aplicada_at);
    }

    public function test_otra_familia_de_unidad_queda_por_verificar(): void
    {
        $item  = $this->item();
        $linea = $this->linea(['cantidad' => 30, 'measurement_unit_id' => $this->u['ml']->id, 'inventory_item_id' => $item->id]);

        $e = $linea->evaluar();
        $this->assertSame(ConteoInventarioLinea::POR_VERIFICAR, $e['estado']);
        $this->assertStringContainsString('ml', $e['motivo']);
    }

    public function test_sin_item_en_el_erp_queda_por_verificar(): void
    {
        $linea = $this->linea(['cantidad' => 173, 'measurement_unit_id' => $this->u['U']->id, 'descripcion' => 'Tapas verdes con liner']);

        $this->assertSame(ConteoInventarioLinea::POR_VERIFICAR, $linea->evaluar()['estado']);
    }

    public function test_un_sobrante_sin_costo_queda_por_verificar_y_con_costo_entra(): void
    {
        $item  = $this->item('ml', 0, 0);
        $linea = $this->linea(['cantidad' => 40, 'measurement_unit_id' => $this->u['ml']->id, 'inventory_item_id' => $item->id]);
        $this->assertSame(ConteoInventarioLinea::POR_VERIFICAR, $linea->evaluar()['estado']);

        $linea->update(['costo_unitario' => 0.05]);
        $linea = $linea->fresh();
        $this->assertSame(ConteoInventarioLinea::LISTA, $linea->evaluar()['estado']);

        app(AplicarConteo::class)->handle($this->conteo);
        $this->assertEqualsWithDelta(40, (float) $item->fresh()->stock_actual, 0.000001);
        $this->assertEqualsWithDelta(2.0, (float) $item->fresh()->saldo_valorado, 0.0001);
    }

    public function test_lo_que_cuadra_se_cierra_sin_movimiento(): void
    {
        $item  = $this->item();
        $linea = $this->linea(['cantidad' => 4.1, 'measurement_unit_id' => $this->u['k']->id, 'inventory_item_id' => $item->id]);

        $r = app(AplicarConteo::class)->handle($this->conteo);

        $this->assertSame(1, $r['cuadradas']);
        $this->assertNotNull($linea->fresh()->aplicada_at);
        $this->assertNull($linea->fresh()->inventory_movement_id);
    }

    public function test_si_el_item_se_movio_despues_del_conteo_queda_por_verificar(): void
    {
        $item = $this->item();
        InventoryMovement::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'inventory_item_id' => $item->id, 'type' => 'salida', 'motivo' => 'consumo_produccion',
            'quantity' => 1, 'unit_price' => 1.5, 'total' => 1.5, 'date' => '2026-11-30',
        ]);
        $linea = $this->linea(['cantidad' => 2, 'measurement_unit_id' => $this->u['k']->id, 'inventory_item_id' => $item->id]);

        $this->assertSame(ConteoInventarioLinea::POR_VERIFICAR, $linea->evaluar()['estado']);
    }

    public function test_el_csv_llega_sin_confirmar_con_su_unidad_y_su_item(): void
    {
        $item = $this->item();
        $csv  = tempnam(sys_get_temp_dir(), 'conteo');
        file_put_contents($csv, "producto;cantidad;unidad;item\nMaltodextrina;919;g;{$item->id}\nTapas verdes;173;U;\nCosa rara;1,5;frasco;\n");

        $n = app(ImportarConteo::class)->handle($this->conteo, $csv);

        $this->assertSame(3, $n);
        $lineas = $this->conteo->lineas()->get();
        $this->assertSame($item->id, $lineas[0]->inventory_item_id);
        $this->assertSame($this->u['g']->id, $lineas[0]->measurement_unit_id);
        $this->assertFalse($lineas[0]->confirmado);
        $this->assertNull($lineas[2]->measurement_unit_id);
        $this->assertEqualsWithDelta(1.5, (float) $lineas[2]->cantidad, 0.0001);
    }
}
