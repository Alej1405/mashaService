<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Empresa;
use App\Models\StoreCoupon;
use App\Models\StoreOrder;
use App\Models\StoreProduct;
use Illuminate\Support\Facades\DB;

class StoreOrderService
{
    /**
     * Crea una orden pendiente de pago.
     * La venta (contabilidad e inventario) nace al agregar la factura del pedido (FacturarPedido).
     */
    public function createOrder(
        Empresa $empresa,
        Customer $customer,
        array $items,
        array $shippingAddress,
        ?string $couponCode = null,
        ?string $notes = null,
        string $origen = 'cliente',
        bool $soloExclusivos = false,
        bool $bajoPedido = false,
        bool $precioDelPortal = false,
    ): StoreOrder {
        return DB::transaction(function () use ($empresa, $customer, $items, $shippingAddress, $couponCode, $notes, $origen, $soloExclusivos, $bajoPedido, $precioDelPortal) {
            $subtotal   = 0;
            $orderItems = [];

            foreach ($items as $item) {
                $product = StoreProduct::withoutGlobalScopes()
                    ->where('empresa_id', $empresa->id)
                    ->where('id', $item['store_product_id'])
                    ->when($soloExclusivos,
                        fn ($q) => $q->exclusivosDe($customer),
                        fn ($q) => $q->where('publicado', true)->visiblePara($customer))
                    ->first()
                    ?? throw new \Exception('Uno de los productos ya no está disponible para ti. Revisa el pedido.');

                $qty = (float) $item['cantidad'];

                // Stock leído del inventario real (store_product_stock → inventory_items).
                // Sin items enlazados el producto es "bajo pedido": no se valida stock.
                // Bajo pedido no se mira el stock: lo que falte se fabrica.
                if (! $bajoPedido && $product->gestiona_stock && (float) ($product->stock_disponible ?? 0) < $qty) {
                    throw new \Exception("Stock insuficiente para: {$product->nombre} (disponible: " . ($product->stock_disponible ?? 0) . ")");
                }

                // Precio distribuidor si compra la cantidad mínima configurada
                $cantMinDist    = (int) ($product->cantidad_minima_distribuidor ?? 10);
                $precioAplicado = ($qty >= $cantMinDist && (float) $product->precio_distribuidor > 0)
                    ? (float) $product->precio_distribuidor
                    // El portal cobra lo que muestra: con IVA, del desglose del diseño si lo tiene.
                    : ($precioDelPortal ? $product->precioPortal() : (float) $product->precio_venta);

                $lineTotal  = $precioAplicado * $qty;
                $subtotal  += $lineTotal;

                // La línea apunta al ítem que se vende: el de su presentación o el primero enlazado.
                $inventarioId = $product->productPresentation?->inventory_item_id
                    ?? $product->stockItems()->value('inventory_item_id')
                    ?? throw new \Exception("{$product->nombre} no tiene inventario enlazado: no se puede pedir todavía.");

                $orderItems[] = [
                    'store_product_id'  => $product->id,
                    'inventory_item_id' => $inventarioId,
                    'nombre_snapshot'   => $product->nombre,
                    'precio_unitario'   => $precioAplicado,
                    'cantidad'          => $qty,
                    'subtotal'          => $lineTotal,
                    'nota'              => filled($item['nota'] ?? null) ? trim($item['nota']) : null,
                ];
            }

            // Cupón
            $descuento = 0;
            $coupon    = null;

            if ($couponCode) {
                $coupon = StoreCoupon::withoutGlobalScopes()
                    ->where('empresa_id', $empresa->id)
                    ->where('codigo', strtoupper($couponCode))
                    ->first();

                if ($coupon && $coupon->isValid($subtotal)) {
                    $descuento = $coupon->calcularDescuento($subtotal);
                }
            }

            $order = StoreOrder::create([
                'empresa_id'        => $empresa->id,
                'customer_id' => $customer->id,
                'origen'            => in_array($origen, ['cliente', 'tienda', 'erp'], true) ? $origen : 'cliente',
                'estado'            => 'pendiente',
                'subtotal'          => $subtotal,
                'descuento'         => $descuento,
                'total'             => max(0, $subtotal - $descuento),
                'store_coupon_id'   => $coupon?->id,
                'estado_pago'       => 'pendiente',
                'direccion_envio'   => $shippingAddress,
                'notas_cliente'     => $notes,
            ]);

            foreach ($orderItems as $lineData) {
                $order->orderItems()->create($lineData);
            }

            if ($coupon) {
                $coupon->increment('usos_actuales');
            }

            return $order->load('orderItems');
        });
    }
}
