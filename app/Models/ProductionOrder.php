<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Traits\HasEmpresa;
use App\Models\ProductPresentation;
use App\Models\InventoryItem;
use Illuminate\Support\Str;

class ProductionOrder extends Model
{
    use HasEmpresa;

    protected $guarded = [];

    protected $casts = [
        'fecha'              => 'date',
        'fecha_fin'          => 'date',
        'cantidad_producida' => 'decimal:4',
        'costo_total'        => 'decimal:4',
        'costo_materia_prima' => 'decimal:4',
        'costo_mano_obra'    => 'decimal:4',
        'liquidado_at'       => 'datetime',
        'inicio_real'        => 'datetime',
        'fin_real'           => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->referencia)) {
                $year = now()->year;
                $last = self::withoutGlobalScopes()
                    ->where('empresa_id', $model->empresa_id)
                    ->where('referencia', 'like', "PROD-{$year}-%")
                    ->latest('id')
                    ->first();

                $next = $last ? ((int) substr($last->referencia, -5)) + 1 : 1;
                $model->referencia = "PROD-{$year}-" . str_pad($next, 5, '0', STR_PAD_LEFT);
            }

            // Auto-crear/vincular InventoryItem (producto terminado) desde el diseño
            if (empty($model->inventory_item_id) && $model->product_presentation_id) {
                $presentation = ProductPresentation::with('productDesign')->find($model->product_presentation_id);
                $design = $presentation?->productDesign;
                if ($design) {
                    $item = InventoryItem::withoutGlobalScopes()
                        ->firstOrCreate(
                            [
                                'empresa_id' => $model->empresa_id,
                                'nombre'     => $design->nombre,
                                'type'       => 'producto_terminado',
                            ],
                            [
                                'codigo'       => 'PT-' . strtoupper(Str::limit(Str::slug($design->nombre), 8, '')),
                                'activo'       => true,
                                'stock_actual' => 0,
                                'stock_minimo' => 0,
                            ]
                        );
                    $model->inventory_item_id = $item->id;

                    // Guardar referencia en el diseño para futuras órdenes
                    if (!$design->inventory_item_id) {
                        $design->updateQuietly(['inventory_item_id' => $item->id]);
                    }
                }
            }
        });
    }

    /** Los productos de la orden de un pedido, cada uno con su lote. */
    public function lineas(): HasMany
    {
        return $this->hasMany(ProductionOrderLinea::class, 'production_order_id')->orderBy('id');
    }

    /** El pedido del que nace (producción bajo pedido). */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(StoreOrder::class, 'store_order_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ProductionPlan::class, 'production_plan_id');
    }

    public function finishedProduct(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function productPresentation(): BelongsTo
    {
        return $this->belongsTo(ProductPresentation::class);
    }

    public function materials(): HasMany
    {
        return $this->hasMany(ProductionMaterial::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completado_por');
    }

    // Scopes de estado
    public function scopeBorrador($query)
    {
        return $query->where('estado', 'borrador');
    }

    public function scopeCompletado($query)
    {
        return $query->where('estado', 'completado');
    }

    /**
     * Revisa todas las órdenes en 'abastecimiento' de una empresa y las libera
     * a 'borrador' si todos sus materiales ya tienen stock suficiente.
     */
    public static function liberarAbastecimiento(int $empresaId): void
    {
        $ordenes = static::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('estado', 'abastecimiento')
            ->with('materials.inventoryItem')
            ->get();

        foreach ($ordenes as $orden) {
            $todosDisponibles = $orden->materials->every(
                fn ($m) => $m->inventoryItem
                    && $m->inventoryItem->stockEnUnidadDeUso()->toFloat() >= (float) $m->cantidad_consumida
            );

            if ($todosDisponibles) {
                $orden->updateQuietly(['estado' => 'borrador']);
            }
        }
    }
}
