<?php

namespace App\Models;

use App\Traits\HasEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un conteo físico de bodega en una fecha. Sus líneas dicen qué se contó. */
class ConteoInventario extends Model
{
    use HasEmpresa;

    protected $table = 'conteos_inventario';

    protected $fillable = ['empresa_id', 'fecha', 'notas', 'user_id'];

    protected $casts = ['fecha' => 'date'];

    public function lineas(): HasMany
    {
        return $this->hasMany(ConteoInventarioLinea::class)->orderBy('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Con alguna línea ya en el kardex, la fecha del conteo queda fija. */
    public function tieneLineasAplicadas(): bool
    {
        return $this->lineas()->whereNotNull('aplicada_at')->exists();
    }
}
