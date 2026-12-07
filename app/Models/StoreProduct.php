<?php

namespace App\Models;

use App\Traits\HasEmpresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class StoreProduct extends Model
{
    use HasEmpresa;
    use \App\Traits\ProtegidoPorVentas;

    protected $fillable = [
        'empresa_id',
        'store_category_id',
        'product_presentation_id',
        'nombre',
        'slug',
        'sku',
        'descripcion',
        'precio_venta',
        'precio_distribuidor',
        'cantidad_minima_distribuidor',
        'imagen_principal',
        'galeria',
        'caracteristicas',
        'unidad_precio',
        'meta_titulo',
        'meta_descripcion',
        'publicado',
        'visibilidad',
        'customer_id',
        'destacado',
        'orden',
    ];

    protected $casts = [
        'precio_venta'                 => 'decimal:4',
        'precio_distribuidor'          => 'decimal:4',
        'cantidad_minima_distribuidor' => 'integer',
        'caracteristicas'              => 'array',
        'publicado'                    => 'boolean',
        'destacado'                    => 'boolean',
        'orden'                        => 'integer',
    ];

    /**
     * Columnas NOT NULL en la BD. Su default solo aplica si la columna NO viaja en el
     * INSERT; un null explícito (campo vacío del form, payload de la API) lo ignora y
     * revienta contra la constraint. Aquí se normalizan antes de tocar la base.
     */
    public const VISIBILIDADES = [
        'general'   => 'General · lo ven todos los clientes',
        'exclusivo' => 'Exclusivo · solo un cliente',
    ];

    private const SIN_NULOS = [
        'precio_distribuidor'          => 0,
        'cantidad_minima_distribuidor' => 1,
        'orden'                        => 0,
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::saving(function (self $model) {
            // Si su producto (diseño) es de un solo cliente, la presentación lo respeta.
            $diseno = $model->product_presentation_id
                ? ProductDesign::withoutGlobalScopes()->whereHas('presentations', fn ($q) => $q->whereKey($model->product_presentation_id))->first()
                : null;
            if ($diseno?->visibilidad === 'exclusivo') {
                $model->visibilidad = 'exclusivo';
                $model->customer_id = $diseno->customer_id;
            }

            // Un general no guarda cliente: si se cambia de exclusivo a general, se suelta.
            if ($model->visibilidad !== 'exclusivo') {
                $model->visibilidad = 'general';
                $model->customer_id = null;
            }

            foreach (self::SIN_NULOS as $columna => $porDefecto) {
                if ($model->{$columna} === null) {
                    $model->{$columna} = $porDefecto;
                }
            }
        });

        static::creating(function (self $model) {
            if (empty($model->slug)) {
                $model->slug = static::uniqueSlug($model->empresa_id, Str::slug($model->nombre));
            }
        });
    }

    /** El cliente al que pertenece un producto exclusivo. */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * Lo que puede ver y pedir quien entra a la tienda: los generales, y los
     * exclusivos solo si son suyos. Sin sesión, solo los generales.
     */
    public function scopeVisiblePara(Builder $query, ?Customer $cliente): Builder
    {
        return $query->where(fn ($q) => $q->where('visibilidad', 'general')
            ->when($cliente, fn ($q) => $q->orWhere(fn ($e) => $e
                ->where('visibilidad', 'exclusivo')->where('customer_id', $cliente->id))));
    }

    /** Lo que la empresa le puede agregar al pedido de un cliente: lo publicado general y sus exclusivos. */
    public function scopePedibleParaCliente(Builder $query, Customer $cliente): Builder
    {
        return $query->where(fn ($q) => $q
            ->where(fn ($g) => $g->where('publicado', true)->where('visibilidad', 'general'))
            ->orWhere(fn ($e) => $e->where('visibilidad', 'exclusivo')->where('customer_id', $cliente->id)));
    }

    /** Los productos que son solo de este cliente: lo que ve y pide en su portal. */
    public function scopeExclusivosDe(Builder $query, Customer $cliente): Builder
    {
        return $query->where('visibilidad', 'exclusivo')->where('customer_id', $cliente->id);
    }

    private static function uniqueSlug(int $empresaId, string $base): string
    {
        $slug = $base;
        $i    = 1;
        while (static::withoutGlobalScopes()->where('empresa_id', $empresaId)->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$i}";
            $i++;
        }
        return $slug;
    }

    /** La presentación de la que nace este producto (solo en el plan completo). */
    public function productPresentation(): BelongsTo
    {
        return $this->belongsTo(ProductPresentation::class);
    }

    /**
     * El precio de una línea de pedido: el de distribuidor si se llega a su cantidad
     * mínima; si no, el del portal (con IVA) o el de la tienda.
     */
    public function precioPorCantidad(float $cantidad, bool $delPortal): float
    {
        $minimoDistribuidor = (int) ($this->cantidad_minima_distribuidor ?? 10);

        if ($cantidad >= $minimoDistribuidor && (float) $this->precio_distribuidor > 0) {
            return (float) $this->precio_distribuidor;
        }

        return $delPortal ? $this->precioPortal() : (float) $this->precio_venta;
    }

    /** El ítem de inventario que se vende: el de su presentación o el primero enlazado. */
    public function inventarioDeVenta(): int
    {
        return $this->productPresentation?->inventory_item_id
            ?? $this->stockItems()->value('inventory_item_id')
            ?? throw new \Exception("{$this->nombre} no tiene inventario enlazado: no se puede pedir todavía.");
    }

    /** El pedido mínimo del producto: el lote base de su presentación, o 1. */
    public function pedidoMinimo(): float
    {
        return (float) ($this->productPresentation?->cantidad_minima_produccion ?: 1);
    }

    /**
     * El precio que ve y paga el cliente en el portal, siempre con IVA.
     *
     * Con diseño: el «cliente paga» del desglose del diseño; el precio de la tienda es
     * solo informativo. Sin diseño: el precio de la tienda, que ya se escribe con IVA.
     * Si el desglose no se puede calcular (servicio de costos caído), el de la tienda.
     */
    public function precioPortal(): float
    {
        $presentacion = $this->product_presentation_id
            ? ProductPresentation::withoutGlobalScopes()->with('productDesign')->find($this->product_presentation_id)
            : null;

        if (! $presentacion || ! $presentacion->productDesign) {
            return (float) $this->precio_venta;
        }

        // El precio con IVA solo cambia si cambia el PVP o la forma de escribirlo (diseño o presentación).
        $clave = 'precio-portal:' . $presentacion->id . ':' . $presentacion->updated_at?->timestamp . ':' . $presentacion->productDesign->updated_at?->timestamp;
        $conIva = \Illuminate\Support\Facades\Cache::remember($clave, now()->addDay(),
            fn () => app(\App\Modules\Produccion\Services\PrecioPresentacion::class)->precioTienda($presentacion) ?? false);

        return $conIva !== false ? (float) $conIva : (float) $this->precio_venta;
    }

    public function storeCategory(): BelongsTo
    {
        return $this->belongsTo(StoreCategory::class);
    }

    /** Imágenes del producto (tabla normalizada product_images), ordenadas. */
    public function imagenes(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('orden');
    }

    // ── Imágenes: imagen_principal/galeria son VIRTUALES sobre product_images ──
    // (las columnas físicas se retiraron; una sola fuente = product_images).
    private array $imagenesPendientes = [];
    private bool $sincronizarImagenesPendiente = false;

    public function getImagenPrincipalAttribute(): ?string
    {
        return optional($this->imagenes->firstWhere('es_principal', true) ?? $this->imagenes->first())->path;
    }

    public function getGaleriaAttribute(): array
    {
        return $this->imagenes->where('es_principal', false)->sortBy('orden')->pluck('path')->values()->all();
    }

    public function setImagenPrincipalAttribute($value): void
    {
        $this->imagenesPendientes['principal'] = $value ?: null;
        $this->sincronizarImagenesPendiente = true;
    }

    public function setGaleriaAttribute($value): void
    {
        $this->imagenesPendientes['galeria'] = is_array($value) ? array_values(array_filter($value)) : [];
        $this->sincronizarImagenesPendiente = true;
    }

    protected static function booted(): void
    {
        // Al guardar, reconstruye product_images desde lo asignado a
        // imagen_principal / galeria (portada primero, luego galería).
        static::saved(function (self $m) {
            if (! $m->sincronizarImagenesPendiente) {
                return;
            }
            $m->sincronizarImagenesPendiente = false;

            $principal = array_key_exists('principal', $m->imagenesPendientes)
                ? $m->imagenesPendientes['principal']
                : $m->getImagenPrincipalAttribute();
            $galeria = array_key_exists('galeria', $m->imagenesPendientes)
                ? $m->imagenesPendientes['galeria']
                : $m->getGaleriaAttribute();
            $m->imagenesPendientes = [];

            $m->imagenes()->delete();
            $orden = 0;
            if ($principal) {
                $m->imagenes()->create(['empresa_id' => $m->empresa_id, 'path' => $principal, 'es_principal' => true, 'orden' => $orden++]);
            }
            foreach ($galeria as $p) {
                if ($p === $principal) {
                    continue;
                }
                $m->imagenes()->create(['empresa_id' => $m->empresa_id, 'path' => $p, 'es_principal' => false, 'orden' => $orden++]);
            }
            $m->unsetRelation('imagenes');
        });
    }

    /** Insumos / materia prima que componen el producto (pivote product_materials). */
    public function materiales(): HasMany
    {
        return $this->hasMany(ProductMaterial::class);
    }

    /** Origen(es) de stock: items de inventario terminado que respaldan al producto. */
    public function stockItems(): HasMany
    {
        return $this->hasMany(StoreProductStock::class);
    }

    // ── Stock VIRTUAL: se lee del inventario real, no se guarda en store_products ──
    // Reemplaza a las columnas físicas stock / stock_minimo / gestionar_stock, que
    // se retiraron (una sola fuente de verdad = inventory_items.stock_actual).

    /**
     * ¿El producto controla stock? Sí cuando tiene al menos un item de inventario
     * enlazado. Sin enlace = no se valida stock (se trata como bajo pedido).
     */
    public function getGestionarStockAttribute(): bool
    {
        // Usa la relación ya cargada si existe (evita N+1 en listados con eager-load).
        return $this->relationLoaded('stockItems')
            ? $this->stockItems->isNotEmpty()
            : $this->stockItems()->exists();
    }

    /** Alias legible del anterior. */
    public function getGestionaStockAttribute(): bool
    {
        return $this->getGestionarStockAttribute();
    }

    /**
     * Unidades vendibles disponibles = el mínimo, entre todos los items enlazados,
     * de floor(stock_actual / cantidad). Null cuando el producto no gestiona stock.
     */
    public function getStockDisponibleAttribute(): ?int
    {
        $items = $this->relationLoaded('stockItems')
            ? $this->stockItems
            : $this->stockItems()->with('inventoryItem')->get();

        if ($items->isEmpty()) {
            return null;
        }

        return (int) $items->min(function (StoreProductStock $si): int {
            $porUnidad = (float) $si->cantidad ?: 1.0;
            $existencia = (float) ($si->inventoryItem?->stock_actual ?? 0);

            return (int) floor($existencia / $porUnidad);
        });
    }

    /** Compatibilidad: lectura de `stock` como número (0 si no gestiona stock). */
    public function getStockAttribute(): int
    {
        return $this->getStockDisponibleAttribute() ?? 0;
    }
}
