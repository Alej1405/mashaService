<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\ProductDesign;
use App\Models\ProductPresentation;
use App\Models\StoreProduct;
use App\Modules\Produccion\Services\EnlaceTienda;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Una presentación del diseño = un producto de la tienda.
 *
 * El Pinteño nació en la tienda y después se diseñó: se enlaza. Una presentación
 * nueva (el 375) crea su producto en la tienda, sin publicar.
 */
class EnlaceTiendaTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private ProductDesign $diseno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = $this->empresa('Rivet de prueba');
        $this->diseno = ProductDesign::create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Pinteño', 'activo' => true, 'pvp_venta' => 18,
        ]);
    }

    private function empresa(string $nombre): Empresa
    {
        return Empresa::create([
            'name' => $nombre, 'slug' => 'enlace-' . uniqid(),
            'email' => 'enlace-' . uniqid() . '@rivet.ec', 'activo' => true, 'plan' => 'enterprise',
        ]);
    }

    private function producto(string $nombre, ?Empresa $empresa = null): StoreProduct
    {
        return StoreProduct::withoutGlobalScopes()->create([
            'empresa_id' => ($empresa ?? $this->empresa)->id, 'nombre' => $nombre,
            'precio_venta' => 20, 'publicado' => true,
        ]);
    }

    private function presentacion(string $nombre): ProductPresentation
    {
        return ProductPresentation::create([
            'product_design_id' => $this->diseno->id, 'nombre' => $nombre,
            'activa' => true, 'cantidad_minima_produccion' => 1,
        ]);
    }

    public function test_el_select_muestra_solo_productos_sin_diseno_de_la_empresa(): void
    {
        $libre    = $this->producto('Pinteño');
        $enlazado = $this->producto('Ya diseñado');
        $enlazado->update(['product_presentation_id' => $this->presentacion('Otra')->id]);
        $ajeno    = $this->producto('De Zarku', $this->empresa('Zarku de prueba'));

        $opciones = EnlaceTienda::opciones($this->empresa->id);

        $this->assertArrayHasKey($libre->id, $opciones);
        $this->assertArrayNotHasKey($enlazado->id, $opciones);
        $this->assertArrayNotHasKey($ajeno->id, $opciones);
    }

    public function test_el_producto_de_la_tienda_se_enlaza_a_su_presentacion(): void
    {
        $pinteno = $this->producto('Pinteño');
        $p750 = $this->presentacion('Pinteño 750');

        EnlaceTienda::enlazar($p750->fresh(), $pinteno->id);

        $this->assertSame($p750->id, $pinteno->fresh()->product_presentation_id);
        $this->assertTrue((bool) $pinteno->fresh()->publicado, 'enlazar no cambia si estaba publicado');
    }

    public function test_una_presentacion_nueva_ya_trae_su_producto_sin_publicar(): void
    {
        // Lo hace PresentacionComoProducto al guardar; elegir "nada" no agrega otro.
        $p375 = $this->presentacion('Pinteño 375');
        EnlaceTienda::enlazar($p375, null);

        $productos = StoreProduct::withoutGlobalScopes()->where('product_presentation_id', $p375->id)->get();
        $this->assertCount(1, $productos);
        $this->assertSame('Pinteño 375', $productos[0]->nombre);
        $this->assertFalse((bool) $productos[0]->publicado);
    }

    public function test_enlazar_borra_el_duplicado_y_adopta_el_item_de_la_tienda(): void
    {
        // El Pinteño ya existía en la tienda con su ítem de inventario (stock y kardex).
        $pinteno = $this->producto('Pinteño');
        $itemTienda = \App\Models\InventoryItem::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Pinteño', 'codigo' => 'PT' . uniqid(),
            'type' => 'producto_terminado', 'stock_actual' => 12, 'activo' => true,
        ]);
        \App\Models\StoreProductStock::withoutGlobalScopes()->create([
            'empresa_id' => $this->empresa->id, 'store_product_id' => $pinteno->id,
            'inventory_item_id' => $itemTienda->id, 'cantidad' => 1,
        ]);

        // Al guardar la presentación nacen un producto y un ítem nuevos…
        $p750 = $this->presentacion('Pinteño 750');
        $duplicado = $p750->fresh()->storeProduct()->withoutGlobalScopes()->first();
        $itemDuplicado = $p750->fresh()->inventory_item_id;
        $this->assertNotNull($duplicado);

        // …y al elegir el Pinteño de la tienda, sobran: se borran.
        EnlaceTienda::enlazar($p750->fresh(), $pinteno->id);

        $this->assertSame($p750->id, $pinteno->fresh()->product_presentation_id);
        $this->assertNull(StoreProduct::withoutGlobalScopes()->find($duplicado->id));
        $this->assertSame($itemTienda->id, $p750->fresh()->inventory_item_id);
        $this->assertNull(\App\Models\InventoryItem::withoutGlobalScopes()->find($itemDuplicado));
        $this->assertEquals(12, (float) $itemTienda->fresh()->stock_actual);
    }

    public function test_guardar_dos_veces_no_duplica_el_producto(): void
    {
        $pinteno = $this->producto('Pinteño');
        $p750 = $this->presentacion('Pinteño 750');

        EnlaceTienda::enlazar($p750->fresh(), $pinteno->id);
        EnlaceTienda::enlazar($p750->fresh(), $pinteno->id);
        $p750->fresh()->save();   // volver a guardar no crea otro producto

        $this->assertSame(1, StoreProduct::withoutGlobalScopes()->where('product_presentation_id', $p750->id)->count());
    }

    public function test_cambiar_el_enlace_suelta_el_anterior_si_tiene_historia(): void
    {
        $viejo = $this->producto('Pinteño viejo');   // publicado: tiene historia
        $nuevo = $this->producto('Pinteño nuevo');
        $p750 = $this->presentacion('Pinteño 750');

        EnlaceTienda::enlazar($p750->fresh(), $viejo->id);
        EnlaceTienda::enlazar($p750->fresh(), $nuevo->id);

        $this->assertNotNull($viejo->fresh(), 'un producto publicado no se borra');
        $this->assertNull($viejo->fresh()->product_presentation_id);
        $this->assertSame($p750->id, $nuevo->fresh()->product_presentation_id);
    }

    public function test_no_se_enlaza_un_producto_de_otra_empresa_ni_uno_ya_disenado(): void
    {
        $ajeno = $this->producto('De Zarku', $this->empresa('Zarku de prueba'));
        $ocupado = $this->producto('Ocupado');
        $ocupado->update(['product_presentation_id' => $this->presentacion('Otra')->id]);
        $p750 = $this->presentacion('Pinteño 750');

        foreach ([$ajeno, $ocupado] as $producto) {
            try {
                EnlaceTienda::enlazar($p750->fresh(), $producto->id);
                $this->fail("Se enlazó «{$producto->nombre}» y no debía.");
            } catch (ModelNotFoundException) {
                $this->assertNotSame($p750->id, $producto->fresh()->product_presentation_id);
            }
        }
    }
}
