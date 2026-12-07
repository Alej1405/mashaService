<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Empresa;
use App\Models\ProductDesign;
use App\Models\ProductionOrder;
use App\Models\ProductPresentation;
use App\Models\StoreOrder;
use App\Models\StoreProduct;
use App\Modules\Ecommerce\Actions\GenerarOrdenProduccionPedido;
use App\Modules\Ecommerce\Actions\ModificarPedido;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\TestCase;

/**
 * El cliente pidió más: el pedido se modifica sin cambiar su fecha, el total se
 * recalcula y la producción se ajusta. Lo que ya se produce no se baja; lo nuevo,
 * si la orden ya está en marcha, va a otra orden del mismo pedido.
 */
class ModificarPedidoTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private ProductDesign $diseno;
    private Customer $cliente;
    private StoreProduct $leche;
    private StoreOrder $pedido;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create([
            'name' => 'Rivet pedidos', 'slug' => 'pedidos-' . uniqid(),
            'email' => 'pedidos-' . uniqid() . '@rivet.ec', 'activo' => true, 'plan' => 'enterprise',
        ]);
        $this->diseno = ProductDesign::create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Leche', 'activo' => true, 'pvp_venta' => 10,
        ]);
        $this->cliente = Customer::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'CLI-' . uniqid(), 'nombre' => 'ARDILLA PRUEBA',
            'tipo_persona' => 'juridica', 'tipo_identificacion' => 'ruc',
            'numero_identificacion' => '1790000000001', 'activo' => true,
        ]);

        $this->leche = $this->producto('Leche en polvo', 12.25);

        // Pedido de la tienda: 4 de leche, con su orden de producción en borrador.
        $this->pedido = StoreOrder::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'customer_id' => $this->cliente->id, 'origen' => 'tienda',
            'estado' => 'pendiente', 'estado_pago' => 'pendiente', 'subtotal' => 49, 'descuento' => 0,
            'total' => 49, 'direccion_envio' => [],
        ]);
        $this->pedido->orderItems()->create([
            'store_product_id' => $this->leche->id, 'inventory_item_id' => $this->leche->inventarioDeVenta(),
            'nombre_snapshot' => $this->leche->nombre, 'precio_unitario' => 12.25, 'cantidad' => 4, 'subtotal' => 49,
        ]);
        app(GenerarOrdenProduccionPedido::class)->handle($this->pedido->fresh());

        // La fecha del pedido es de otro día.
        $this->pedido->forceFill(['created_at' => '2026-12-01 01:30:00'])->saveQuietly();
        $this->pedido = $this->pedido->fresh();
    }

    /** Un producto de la tienda con diseño: nace de su presentación, con su ítem de inventario. */
    private function producto(string $nombre, float $precio): StoreProduct
    {
        $presentacion = ProductPresentation::create([
            'product_design_id' => $this->diseno->id, 'nombre' => $nombre,
            'activa' => true, 'cantidad_minima_produccion' => 1,
        ]);
        $producto = StoreProduct::withoutGlobalScopes()->where('product_presentation_id', $presentacion->id)->firstOrFail();
        $producto->update(['precio_venta' => $precio, 'publicado' => true, 'visibilidad' => 'general']);

        return $producto->fresh();
    }

    private function filas(array $extra = [], float $leche = 4): array
    {
        $linea = $this->pedido->orderItems()->first();

        return [['id' => $linea->id, 'store_product_id' => $this->leche->id, 'cantidad' => $leche], ...$extra];
    }

    private function ordenes()
    {
        return ProductionOrder::withoutGlobalScopes()->where('store_order_id', $this->pedido->id)->with('lineas')->orderBy('id')->get();
    }

    public function test_subir_la_cantidad_recalcula_el_total_y_la_orden_en_borrador_sin_cambiar_la_fecha(): void
    {
        app(ModificarPedido::class)->handle($this->pedido, $this->filas(leche: 6));

        $pedido = $this->pedido->fresh();
        $this->assertSame('2026-12-01 01:30:00', $pedido->created_at->format('Y-m-d H:i:s'));
        $this->assertEqualsWithDelta(73.50, (float) $pedido->total, 0.001);

        $ordenes = $this->ordenes();
        $this->assertCount(1, $ordenes, 'la misma orden en borrador, no otra');
        $this->assertEqualsWithDelta(6, (float) $ordenes[0]->lineas[0]->cantidad, 0.0001);
        $this->assertSame('modificado', $pedido->historial()->get()->last()->estado);
    }

    public function test_un_producto_nuevo_entra_al_pedido_y_a_su_orden_con_el_precio_de_hoy(): void
    {
        $chocolate = $this->producto('Chocolate en polvo', 8);

        app(ModificarPedido::class)->handle($this->pedido, $this->filas([
            ['store_product_id' => $chocolate->id, 'cantidad' => 3],
        ]));

        $this->assertEqualsWithDelta(49 + 24, (float) $this->pedido->fresh()->total, 0.001);
        $this->assertCount(1, $this->ordenes());
        $this->assertCount(2, $this->ordenes()[0]->lineas);
    }

    public function test_con_la_orden_en_marcha_lo_agregado_va_a_una_orden_nueva(): void
    {
        ProductionOrder::withoutGlobalScopes()->where('store_order_id', $this->pedido->id)->update(['estado' => 'en_proceso']);

        app(ModificarPedido::class)->handle($this->pedido, $this->filas(leche: 10));

        $ordenes = $this->ordenes();
        $this->assertCount(2, $ordenes);
        $this->assertEqualsWithDelta(4, (float) $ordenes[0]->lineas[0]->cantidad, 0.0001, 'la que corre no se toca');
        $this->assertSame('borrador', $ordenes[1]->estado);
        $this->assertEqualsWithDelta(6, (float) $ordenes[1]->lineas[0]->cantidad, 0.0001, 'solo lo agregado');
    }

    public function test_no_se_baja_de_lo_que_ya_se_esta_produciendo(): void
    {
        ProductionOrder::withoutGlobalScopes()->where('store_order_id', $this->pedido->id)->update(['estado' => 'en_proceso']);

        $this->expectException(RuntimeException::class);
        app(ModificarPedido::class)->handle($this->pedido, $this->filas(leche: 2));
    }

    public function test_al_aceptar_el_pedido_no_se_duplica_lo_que_ya_esta_en_produccion(): void
    {
        ProductionOrder::withoutGlobalScopes()->where('store_order_id', $this->pedido->id)->update(['estado' => 'en_proceso']);
        app(ModificarPedido::class)->handle($this->pedido, $this->filas(leche: 10));

        app(GenerarOrdenProduccionPedido::class)->handle($this->pedido->fresh());

        $this->assertEqualsWithDelta(10, (float) $this->ordenes()->flatMap->lineas->sum('cantidad'), 0.0001);
    }

    public function test_un_pedido_facturado_ya_no_se_modifica(): void
    {
        // Con su venta (sin guardar: la regla se lee del pedido antes de tocar nada).
        $facturado = $this->pedido->fresh();
        $facturado->sale_id = 999999;

        $this->assertFalse(ModificarPedido::sePuedeModificar($facturado));
        $this->expectException(RuntimeException::class);
        app(ModificarPedido::class)->handle($facturado, $this->filas(leche: 6));
    }
}
