<?php

namespace App\Models;

use App\Traits\HasEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\StoreCategory;
use App\Models\InventoryItem;

class ProductDesign extends Model
{
    use HasEmpresa;
    use \App\Traits\ProtegidoPorVentas;

    protected $fillable = [
        'empresa_id',
        'nombre',
        'categoria',
        'es_semielaborado',
        'solo_bajo_pedido',
        'store_category_id',
        'visibilidad',
        'customer_id',
        'inventory_item_id',
        'precio_distribuidor',
        'margen_distribuidor',
        'cantidad_minima_distribuidor',
        'propuesta_valor',
        'notas_estrategicas',
        'activo',
        'publicado_catalogo',
        'tiene_multiples_presentaciones',
        'capacidad_instalada_mensual',
        'dias_laborales_mes',
        'num_personas',
        'costo_mano_obra_persona',
        'pvp_venta',
        'pvp_incluye_iva',
        'precio_por_unidad_base',
        'margen_venta',
        'dias_venta',
        'meta_ganancia',
        'aplica_ice',
        'ice_categoria',
        'ice_porcentaje',
        'cantidad_base',
        'unidad_base_id',
    ];

    protected $casts = [
        'es_semielaborado'                => 'boolean',
        'solo_bajo_pedido'                => 'boolean',
        'activo'                          => 'boolean',
        'publicado_catalogo'              => 'boolean',
        'tiene_multiples_presentaciones'  => 'boolean',
        'capacidad_instalada_mensual'     => 'decimal:2',
        'costo_mano_obra_persona'         => 'decimal:2',
        'precio_distribuidor'             => 'decimal:4',
        'margen_distribuidor'             => 'decimal:2',
        'cantidad_minima_distribuidor'    => 'integer',
        'pvp_venta'                       => 'decimal:4',
        'pvp_incluye_iva'                 => 'boolean',
        'precio_por_unidad_base'          => 'boolean',
        'margen_venta'                    => 'decimal:2',
        'dias_venta'                      => 'integer',
        'meta_ganancia'                   => 'decimal:2',
        'aplica_ice'                      => 'boolean',
        'ice_porcentaje'                  => 'decimal:2',
        'cantidad_base'                   => 'decimal:4',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $d) {
            if ($d->visibilidad !== 'exclusivo') {
                $d->visibilidad = 'general';
                $d->customer_id = null;
            }
        });

        // Las presentaciones son lo que se vende: en la tienda heredan quién las ve.
        static::saved(function (self $d) {
            if ($d->wasChanged(['visibilidad', 'customer_id'])) {
                StoreProduct::withoutGlobalScopes()
                    ->whereIn('product_presentation_id', $d->presentations()->pluck('id'))
                    ->update(['visibilidad' => $d->visibilidad, 'customer_id' => $d->customer_id]);
            }
        });
    }

    public function storeCategory(): BelongsTo
    {
        return $this->belongsTo(StoreCategory::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    /** La fórmula del producto, para su cantidad base. */
    public function formulaLines(): HasMany
    {
        return $this->hasMany(ProductFormulaLine::class, 'product_design_id');
    }

    public function unidadBase(): BelongsTo
    {
        return $this->belongsTo(MeasurementUnit::class, 'unidad_base_id');
    }

    public function presentations(): HasMany
    {
        return $this->hasMany(ProductPresentation::class);
    }

    public function productionSteps(): HasMany
    {
        return $this->hasMany(ProductProductionStep::class)->orderBy('orden');
    }

    public function indirectCosts(): HasMany
    {
        return $this->hasMany(ProductIndirectCost::class);
    }
}
