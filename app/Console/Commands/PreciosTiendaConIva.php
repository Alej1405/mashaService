<?php

namespace App\Console\Commands;

use App\Models\ProductPresentation;
use App\Models\StoreProduct;
use App\Modules\Produccion\Services\PrecioPresentacion;
use Illuminate\Console\Command;

/**
 * Recalcula el precio de los productos de la tienda que vienen de un diseño con la
 * regla de siempre (PrecioPresentacion::precioTienda): el PVP del diseño con IVA.
 * No toca lo que se escribió en el diseño, solo el precio que la tienda copió.
 *
 * Solo corrige el error conocido: la tienda tiene exactamente el PVP sin IVA del
 * diseño. Un precio distinto (un producto que nació en la tienda con su precio y
 * luego se enlazó a un diseño) se lista para revisarlo a mano, no se cambia.
 *
 * Sin --aplicar solo muestra qué cambiaría.
 */
class PreciosTiendaConIva extends Command
{
    protected $signature = 'tienda:precios-con-iva
                            {--empresa= : Solo esta empresa (id)}
                            {--aplicar : Guarda los precios; sin esto solo muestra los cambios}';

    protected $description = 'Pone en la tienda el precio con IVA que sale del diseño de cada producto';

    public function handle(PrecioPresentacion $precios): int
    {
        $productos = StoreProduct::withoutGlobalScopes()
            ->whereNotNull('product_presentation_id')
            ->when($this->option('empresa'), fn ($q, $e) => $q->where('empresa_id', $e))
            ->orderBy('empresa_id')->orderBy('nombre')
            ->get();

        $filas = [];
        $cambios = 0;
        foreach ($productos as $sp) {
            $p = ProductPresentation::withoutGlobalScopes()->find($sp->product_presentation_id);
            $nuevo = $p ? $precios->precioTienda($p) : null;

            if ($nuevo === null) {
                $filas[] = [$sp->empresa_id, $sp->nombre, $this->dinero($sp->precio_venta), '—', 'sin PVP en el diseño o sin cálculo de IVA: no se toca'];
                continue;
            }
            if (abs($nuevo - (float) $sp->precio_venta) < 0.005) {
                continue;
            }

            $copiaSinIva = ! $p->productDesign()->withoutGlobalScopes()->value('pvp_incluye_iva')
                && abs((float) $sp->precio_venta - (float) $p->pvp_estimado) < 0.005;
            if (! $copiaSinIva) {
                $filas[] = [$sp->empresa_id, $sp->nombre, $this->dinero($sp->precio_venta), $this->dinero($nuevo), 'distinto del diseño: revisar a mano, no se toca'];
                continue;
            }

            $cambios++;
            $filas[] = [$sp->empresa_id, $sp->nombre, $this->dinero($sp->precio_venta), $this->dinero($nuevo), $this->option('aplicar') ? 'actualizado' : 'cambiaría'];
            if ($this->option('aplicar')) {
                $sp->forceFill(['precio_venta' => $nuevo])->saveQuietly();
            }
        }

        $filas
            ? $this->table(['Empresa', 'Producto', 'Precio en la tienda', 'Con IVA', ''], $filas)
            : $this->info('Todos los precios de la tienda ya están con IVA.');

        $this->line(($this->option('aplicar') ? 'Actualizados: ' : 'Por actualizar: ') . $cambios . ' de ' . $productos->count() . ' productos ligados a un diseño.');

        return self::SUCCESS;
    }

    private function dinero($v): string
    {
        return '$' . number_format((float) $v, 2);
    }
}
