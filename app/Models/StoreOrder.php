<?php

namespace App\Models;

use App\Traits\HasEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreOrder extends Model
{
    use HasEmpresa;

    protected $fillable = [
        'empresa_id',
        'customer_id',
        'numero',
        'origen',
        'estado',
        'fecha_programada',
        'subtotal',
        'descuento',
        'total',
        'store_coupon_id',
        'metodo_pago',
        'estado_pago',
        'referencia_pago',
        'direccion_envio',
        'notas_cliente',
        'sale_id',
        'factura_pdf',
        'facturado_at',
    ];

    protected $casts = [
        'fecha_programada' => 'date',
        'subtotal'       => 'decimal:4',
        'descuento'      => 'decimal:4',
        'total'          => 'decimal:4',
        'direccion_envio' => 'array',
        'facturado_at'    => 'datetime',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model) {
            if (empty($model->numero)) {
                $year = now()->year;
                $last = self::withoutGlobalScopes()
                    ->where('empresa_id', $model->empresa_id)
                    ->latest('id')->first();
                $next        = $last ? ((int) substr($last->numero, -5)) + 1 : 1;
                $model->numero = 'ECO-' . $year . '-' . str_pad($next, 5, '0', STR_PAD_LEFT);
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(StoreOrderItem::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(StoreCoupon::class, 'store_coupon_id');
    }

    /** true cuando quien crea el pedido escribe su historial (un registro histórico). */
    public bool $historialManual = false;

    public function historial(): HasMany
    {
        return $this->hasMany(StoreOrderHistorial::class)->orderBy('ocurrido_en')->orderBy('id');
    }

    /** Anota un paso en el historial del pedido, que es lo que el cliente ve en el portal. */
    public function anotar(string $estado, ?string $nota = null): void
    {
        StoreOrderHistorial::create([
            'empresa_id' => $this->empresa_id, 'store_order_id' => $this->id,
            'estado' => $estado, 'ocurrido_en' => now(), 'user_id' => auth()->id(), 'nota' => $nota,
        ]);
    }

    /** Órdenes de producción del pedido: se fabrica bajo pedido. */
    public function productionOrders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductionOrder::class, 'store_order_id');
    }

    /** Jornadas de trabajo del pedido, en orden. */
    public function jornadas(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProduccionJornada::class, 'store_order_id')->orderBy('numero');
    }

    /** La venta de su factura: por su id exacto, también desde el portal del cliente. */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }
}
