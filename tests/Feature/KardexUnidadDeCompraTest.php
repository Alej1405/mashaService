<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\InventoryItem;
use App\Models\MeasurementUnit;
use App\Services\KardexService;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * El kardex se lleva en la unidad de COMPRA (la de la factura) y producción
 * consume en la de USO. El kardex convierte, con aritmética exacta.
 */
class KardexUnidadDeCompraTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create([
            'name' => 'Kardex', 'slug' => 'kardex-' . uniqid(),
            'email' => 'kardex-' . uniqid() . '@rivet.ec', 'activo' => true, 'plan' => 'enterprise',
        ]);
        foreach ([['Gramo', 'g', 'masa', 1], ['Kilo', 'kg', 'masa', 1000], ['Libra', 'lb', 'masa', 453.592]] as [$n, $a, $t, $f]) {
            $this->u[$a] = MeasurementUnit::withoutGlobalScopes()->create([
                'empresa_id' => $this->empresa->id, 'nombre' => $n, 'abreviatura' => $a, 'tipo' => $t, 'factor' => $f, 'activo' => true,
            ])->id;
        }
    }

    private function item(string $nombre, string $compra, string $factor): InventoryItem
    {
        return InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => $nombre, 'codigo' => 'K' . uniqid(),
            'type' => 'materia_prima', 'measurement_unit_id' => $this->u['g'], 'purchase_unit_id' => $this->u[$compra],
            'conversion_factor' => $factor, 'stock_actual' => 0, 'saldo_valorado' => 0, 'costo_promedio' => 0, 'activo' => true,
        ]);
    }

    private function mover(InventoryItem $i, string $motivo, string $cantidad, array $extra = [])
    {
        return app(KardexService::class)->registrar(['item' => $i->fresh(), 'motivo' => $motivo,
            'cantidad' => $cantidad, 'fecha' => now()->toDateString()] + $extra);
    }

    public function test_la_compra_entra_tal_como_la_factura(): void
    {
        $azucar = $this->item('Azúcar', 'kg', '1000');
        $m = $this->mover($azucar, 'compra', '2', ['costo_unitario' => '0.95', 'valor' => '1.90']);

        $this->assertEquals('2.000000', (string) $m->quantity);          // 2 kg, no 2000 g ni 2 g
        $this->assertEquals('0.95', rtrim(rtrim((string) $azucar->fresh()->costo_promedio, '0'), '.'));
        $this->assertSame('kg', $azucar->fresh()->unidadDeKardex());
    }

    public function test_1_kg_menos_900_g_quedan_0_1_kg(): void
    {
        $azucar = $this->item('Azúcar', 'kg', '1000');
        $this->mover($azucar, 'compra', '1', ['costo_unitario' => '0.95', 'valor' => '0.95']);

        $salida = $this->mover($azucar, 'consumo_produccion', '900', ['en_unidad_de_uso' => true]);
        $a = $azucar->fresh();

        $this->assertTrue(BigDecimal::of('0.9')->isEqualTo((string) $salida->quantity));
        $this->assertTrue(BigDecimal::of('0.1')->isEqualTo((string) $a->stock_actual));
        $this->assertTrue(BigDecimal::of('0.855')->isEqualTo((string) $salida->total));   // 0,9 kg × 0,95
        $this->assertTrue(BigDecimal::of('100')->isEqualTo($a->stockEnUnidadDeUso()));    // 100 g
    }

    public function test_en_libras_la_conversion_no_pierde_decimales(): void
    {
        $leche = $this->item('Leche', 'lb', '453.592');
        $this->mover($leche, 'compra', '3', ['costo_unitario' => '2.55', 'valor' => '7.65']);

        // 900 g = 900 / 453,592 = 1,984162 lb (6 decimales)
        $salida = $this->mover($leche, 'consumo_produccion', '900', ['en_unidad_de_uso' => true]);

        $this->assertEquals('1.984162', (string) $salida->quantity);
        $this->assertEquals('1.015838', (string) $leche->fresh()->stock_actual);
    }

    public function test_el_costo_por_unidad_de_uso_sale_del_kardex(): void
    {
        $azucar = $this->item('Azúcar', 'kg', '1000');
        $this->mover($azucar, 'compra', '2', ['costo_unitario' => '0.95', 'valor' => '1.90']);

        // $0,95 el kg → $0,00095 el g
        $this->assertTrue(BigDecimal::of('0.00095')->isEqualTo($azucar->fresh()->costoPorUnidadDeUso()));
    }

    public function test_muchos_consumos_no_desvian_el_saldo(): void
    {
        $azucar = $this->item('Azúcar', 'kg', '1000');
        $this->mover($azucar, 'compra', '1', ['costo_unitario' => '1', 'valor' => '1']);
        for ($n = 0; $n < 10; $n++) {
            $this->mover($azucar, 'consumo_produccion', '100', ['en_unidad_de_uso' => true]);   // 10 × 100 g
        }
        $a = $azucar->fresh();

        $this->assertTrue(BigDecimal::zero()->isEqualTo((string) $a->stock_actual));
        $this->assertTrue(BigDecimal::zero()->isEqualTo((string) $a->saldo_valorado));
    }

    public function test_no_se_consume_mas_de_lo_que_hay(): void
    {
        $azucar = $this->item('Azúcar', 'kg', '1000');
        $this->mover($azucar, 'compra', '1', ['costo_unitario' => '0.95', 'valor' => '0.95']);

        $this->expectException(\RuntimeException::class);
        $this->mover($azucar, 'consumo_produccion', '1001', ['en_unidad_de_uso' => true]);
    }

    public function test_el_valor_del_gramo_sale_de_lo_registrado(): void
    {
        // Dos compras de 1 kg a $0,95 = $1,90 en bodega; el stock declarado es 4 kg.
        $azucar = $this->item('Azúcar', 'kg', '1000');
        $this->mover($azucar, 'compra', '1', ['costo_unitario' => '0.95', 'valor' => '0.95']);
        $this->mover($azucar, 'compra', '1', ['costo_unitario' => '0.95', 'valor' => '0.95']);
        $azucar->fresh()->forceFill(['stock_actual' => '4'])->save();

        // $1,90 ÷ 4000 g = $0,000475 el gramo; 1390 g de receta = $0,66
        $gramo = $azucar->fresh()->costoPorUnidadDeUso();
        $this->assertTrue(BigDecimal::of('0.000475')->isEqualTo($gramo));
        $this->assertEquals('0.66', (string) $gramo->multipliedBy('1390')->toScale(2, \Brick\Math\RoundingMode::HalfUp));
    }

    public function test_el_precio_de_toda_la_compra_se_reparte_entre_lo_que_hay(): void
    {
        // Sin kardex: precio de $1,90 por toda la compra y 4 kg en stock.
        $azucar = $this->item('Azúcar', 'kg', '1000');
        $azucar->forceFill(['purchase_price' => '1.90', 'precio_compra_es_total' => true, 'stock_actual' => '4'])->save();

        $this->assertTrue(BigDecimal::of('0.000475')->isEqualTo($azucar->fresh()->costoPorUnidadDeUso()));

        // El mismo precio por unidad de compra: $1,90 el kg → $0,0019 el g.
        $azucar->forceFill(['precio_compra_es_total' => false])->save();
        $this->assertTrue(BigDecimal::of('0.0019')->isEqualTo($azucar->fresh()->costoPorUnidadDeUso()));
    }

    public function test_corregir_lo_que_entro_con_la_compra(): void
    {
        // La factura dice 1 a $0,95, dos veces; en realidad cada una es una funda de 2 kg.
        $azucar = $this->item('Azúcar', 'kg', '1000');
        $a = $this->mover($azucar, 'compra', '1', ['costo_unitario' => '0.95', 'valor' => '0.95']);
        $b = $this->mover($azucar, 'compra', '1', ['costo_unitario' => '0.95', 'valor' => '0.95']);

        app(KardexService::class)->corregirCantidadDeCompra($a->fresh(), '2');
        app(KardexService::class)->corregirCantidadDeCompra($b->fresh(), '2');

        $i = $azucar->fresh();
        $this->assertTrue(BigDecimal::of('2')->isEqualTo((string) $a->fresh()->quantity));
        $this->assertTrue(BigDecimal::of('0.475')->isEqualTo((string) $a->fresh()->unit_price));   // 0,95 / 2
        $this->assertTrue(BigDecimal::of('4')->isEqualTo((string) $i->stock_actual));
        $this->assertTrue(BigDecimal::of('1.90')->isEqualTo((string) $i->saldo_valorado));
        // 0,475 el kg / 1000 = 0,000475 el g → 1390 g = 0,66
        $this->assertEquals('0.66', (string) $i->costoPorUnidadDeUso()->multipliedBy('1390')->toScale(2, \Brick\Math\RoundingMode::HalfUp));
    }
}
