<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que bodega contó de un producto. Su estado no se guarda: se calcula contra
 * el ERP con evaluar(), para que la pantalla y la aplicación digan lo mismo.
 */
class ConteoInventarioLinea extends Model
{
    public const APLICADA      = 'aplicada';
    public const CUADRA        = 'cuadra';
    public const LISTA         = 'lista';
    public const POR_VERIFICAR = 'por_verificar';

    public const ESTADOS = [
        self::LISTA         => 'Lista para ajustar',
        self::POR_VERIFICAR => 'Por verificar',
        self::CUADRA        => 'Cuadra',
        self::APLICADA      => 'Aplicada',
    ];

    protected $table = 'conteo_inventario_lineas';

    protected $fillable = [
        'conteo_inventario_id', 'descripcion', 'cantidad', 'measurement_unit_id', 'inventory_item_id',
        'confirmado', 'costo_unitario', 'nota', 'inventory_movement_id', 'aplicada_at',
    ];

    protected $casts = [
        'cantidad'       => 'decimal:6',
        'costo_unitario' => 'decimal:10',
        'confirmado'     => 'boolean',
        'aplicada_at'    => 'datetime',
    ];

    /** @var array<string, mixed>|null el resultado de evaluar() en esta petición */
    private ?array $evaluacion = null;

    public function conteo(): BelongsTo
    {
        return $this->belongsTo(ConteoInventario::class, 'conteo_inventario_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id')->withoutGlobalScopes();
    }

    public function unidad(): BelongsTo
    {
        return $this->belongsTo(MeasurementUnit::class, 'measurement_unit_id')->withoutGlobalScopes();
    }

    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'inventory_movement_id')->withoutGlobalScopes();
    }

    /**
     * Qué pasa con esta línea si se aplica el conteo hoy.
     *
     * Solo queda «lista» si el ítem está confirmado, lo contado se puede llevar a la
     * unidad con la que se registró el ítem (la misma o una de su familia: g↔kg,
     * ml↔l), el ítem no se movió después del conteo y la diferencia tiene costo.
     * Cualquier otra cosa queda «por verificar» con el motivo.
     *
     * @return array{estado:string, motivo:?string, unidad:string, contado:?BigDecimal,
     *               stock:?BigDecimal, diferencia:?BigDecimal, costo:?BigDecimal, valor:?BigDecimal}
     */
    public function evaluar(): array
    {
        return $this->evaluacion ??= $this->calcular();
    }

    public function olvidarEvaluacion(): void
    {
        $this->evaluacion = null;
    }

    private function calcular(): array
    {
        $r = ['estado' => self::POR_VERIFICAR, 'motivo' => null, 'unidad' => '', 'contado' => null,
              'stock' => null, 'diferencia' => null, 'costo' => null, 'valor' => null];

        if ($this->aplicada_at) {
            $mov = $this->movimiento;
            return ['estado' => self::APLICADA, 'motivo' => $mov ? null : 'Cuadró con el ERP.',
                    'diferencia' => $mov ? BigDecimal::of((string) $mov->quantity)->multipliedBy($mov->type === 'entrada' ? 1 : -1) : BigDecimal::zero(),
                    'valor' => $mov ? BigDecimal::of((string) $mov->total)->multipliedBy($mov->type === 'entrada' ? 1 : -1) : BigDecimal::zero()] + $r;
        }

        $item = $this->item;
        if (! $item) {
            return ['motivo' => 'No existe en el ERP: créalo en Inventario y elígelo aquí.'] + $r;
        }

        $r['stock'] = BigDecimal::of((string) ($item->stock_actual ?? 0));

        if (! $this->confirmado) {
            return ['motivo' => 'Falta confirmar que es el mismo producto del ERP.'] + $r;
        }

        if ($item->presentation_id) {
            return ['motivo' => 'El ítem se registra por presentación de compra: la cantidad se convierte a mano.'] + $r;
        }

        $unidadItem = $item->purchaseUnit ?? $item->measurementUnit;
        if (! $unidadItem) {
            return ['motivo' => 'El ítem no tiene unidad registrada.'] + $r;
        }
        $r['unidad'] = $unidadItem->abreviatura;

        $unidadContada = $this->unidad;
        if (! $unidadContada) {
            return ['motivo' => 'Falta la unidad de lo contado.'] + $r;
        }

        $contado = $unidadContada->id === $unidadItem->id
            ? (float) $this->cantidad
            : $unidadContada->convertir((float) $this->cantidad, $unidadItem);
        if ($contado === null) {
            return ['motivo' => "Se contó en {$unidadContada->abreviatura} y el ítem se registra en {$unidadItem->abreviatura}."] + $r;
        }
        $r['contado'] = BigDecimal::of((string) $contado)->toScale(6, RoundingMode::HalfUp);

        $fecha = $this->conteo->fecha->toDateString();
        if ($item->movimientos()->withoutGlobalScopes()->where('date', '>', $fecha)->exists()) {
            return ['motivo' => 'El ítem se movió después del conteo: revisa el kardex antes de ajustar.'] + $r;
        }

        $r['diferencia'] = $r['contado']->minus($r['stock'])->toScale(6, RoundingMode::HalfUp);
        if ($r['diferencia']->isZero()) {
            return ['estado' => self::CUADRA] + $r;
        }

        $sobrante = $r['diferencia']->isPositive();
        $r['costo'] = BigDecimal::of((string) ($sobrante && $this->costo_unitario !== null ? $this->costo_unitario : ($item->costo_promedio ?? 0)));
        if (! $r['costo']->isPositive()) {
            return ['motivo' => $sobrante ? 'Sobrante sin costo: escribe el costo unitario.' : 'Faltante sin costo promedio en el kardex.'] + $r;
        }

        $r['valor'] = $r['diferencia']->multipliedBy($r['costo'])->toScale(2, RoundingMode::HalfUp);

        return ['estado' => self::LISTA] + $r;
    }
}
