<?php

namespace App\Models;

use App\Traits\HasEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashMovement extends Model
{
    use HasEmpresa;

    protected $guarded = [];

    protected static function boot()
    {
        parent::boot();

        static::created(function ($movement) {
            // Actualizar saldo en Caja
            $cashRegister = $movement->cashRegister;
            if ($movement->tipo === 'ingreso') {
                $cashRegister->increment('saldo_actual', $movement->monto);
            } else {
                $cashRegister->decrement('saldo_actual', $movement->monto);
            }

            // Actualizar totales en Sesión
            if ($movement->cash_session_id) {
                $session = $movement->cashSession;
                if ($movement->tipo === 'ingreso') {
                    $session->increment('total_ingresos', $movement->monto);
                } else {
                    $session->increment('total_egresos', $movement->monto);
                }
            }
        });
    }

    /**
     * Dinero que entra a una caja por un documento (una venta de contado, un cobro):
     * se anota en la sesión abierta de esa caja, con el asiento que lo respalda.
     */
    public static function ingreso(int $empresaId, int $cajaId, string $origen, string $referenciaTipo, int $referenciaId,
                                   ?int $asientoId, $monto, string $descripcion, $fecha): self
    {
        $sesion = CashSession::where('cash_register_id', $cajaId)->where('estado', 'abierta')->latest()->first();

        return self::create([
            'empresa_id'       => $empresaId,
            'cash_register_id' => $cajaId,
            'cash_session_id'  => $sesion?->id,
            'tipo'             => 'ingreso',
            'origen'           => $origen,
            'referencia_tipo'  => $referenciaTipo,
            'referencia_id'    => $referenciaId,
            'journal_entry_id' => $asientoId,
            'monto'            => $monto,
            'descripcion'      => $descripcion,
            'fecha'            => $fecha,
        ]);
    }

    public function cashRegister(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class);
    }

    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
