<?php

namespace App\Models;

use App\Traits\HasEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un pago del cliente contra una venta a crédito. Una venta puede tener varios
 * (una parte en efectivo y otra por depósito); cada uno con su comprobante y,
 * al confirmarse, su asiento: Dr caja o banco · Cr cuentas por cobrar.
 */
class Cobro extends Model
{
    use HasEmpresa;

    public const POR_CONFIRMAR = 'por_confirmar';
    public const CONFIRMADO    = 'confirmado';
    public const RECHAZADO     = 'rechazado';

    /** Cómo dice el cliente que pagó. */
    public const FORMAS = ['efectivo' => 'Efectivo', 'deposito' => 'Depósito', 'transferencia' => 'Transferencia'];

    protected $fillable = [
        'empresa_id', 'sale_id', 'customer_id', 'fecha', 'monto', 'forma',
        'cash_register_id', 'bank_account_id', 'comprobante', 'estado', 'origen',
        'nota', 'motivo_rechazo', 'registrado_por', 'confirmado_por', 'confirmado_at', 'journal_entry_id',
    ];

    protected $casts = [
        'fecha'         => 'date',
        'monto'         => 'decimal:2',
        'confirmado_at' => 'datetime',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScopes();
    }

    public function cashRegister(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class)->withoutGlobalScopes();
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class)->withoutGlobalScopes();
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class)->withoutGlobalScopes();
    }

    /**
     * A dónde entró el dinero, en el formato de las ventas y compras: así
     * AccountingService::getCuentaPago resuelve la caja o el banco igual que para ellas.
     */
    public function getFormaPagoAttribute(): ?string
    {
        return match (true) {
            (bool) $this->cash_register_id => 'efectivo',
            (bool) $this->bank_account_id  => 'transferencia',
            default                        => null,
        };
    }

    public function formaLegible(): string
    {
        return self::FORMAS[$this->forma] ?? ucfirst((string) $this->forma);
    }
}
