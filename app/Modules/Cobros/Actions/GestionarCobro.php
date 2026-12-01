<?php

namespace App\Modules\Cobros\Actions;

use App\Mail\CobroMail;
use App\Models\CashMovement;
use App\Models\Cobro;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\StoreOrder;
use App\Models\User;
use App\Modules\Ecommerce\Actions\NotificarPedido;
use App\Services\AccountingService;
use App\Services\ContabilidadService;
use App\Services\MedioPago;
use App\Shared\Actions\AvisarAlCliente;
use App\Shared\Attributes\Documentado;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Los pagos del cliente contra una venta a crédito. No se cobra nada que no esté
 * facturado: el cobro siempre cuelga de una venta.
 *
 *  - registrar: la empresa anota un pago con su caja o banco → confirmado al instante.
 *  - subirDelCliente: el cliente sube su comprobante desde el portal → por confirmar,
 *    y la empresa recibe el aviso (campana y Telegram).
 *  - confirmar: la empresa dice a qué caja o banco entró → asiento.
 *  - rechazar: con el motivo, que le llega al cliente.
 *
 * Confirmar = asiento (Dr caja o banco · Cr cuentas por cobrar) + movimiento de caja
 * si fue en efectivo + historial del pedido + correo al cliente. Cuando los cobros
 * cubren el total, el pedido queda pagado.
 */
#[Documentado(
    grupo: 'Cobros',
    descripcion: 'Registra, recibe del portal, confirma o rechaza los pagos de una venta a crédito, con su asiento.',
    tipo: 'action',
)]
final class GestionarCobro
{
    /** @param array{fecha:string, monto:string|float, medio:string, nota?:?string} $datos */
    public function registrar(Sale $venta, array $datos, ?string $comprobante, User $usuario): Cobro
    {
        $this->exigirPorCobrar($venta, $datos['monto']);
        $destino = $this->destino($datos['medio']);

        // Se crea y se confirma junto: si el asiento falla, no queda un pago a medias.
        return DB::transaction(fn () => $this->confirmar(Cobro::create([
            'empresa_id'     => $venta->empresa_id,
            'sale_id'        => $venta->id,
            'customer_id'    => $venta->customer_id,
            'fecha'          => $datos['fecha'],
            'monto'          => $datos['monto'],
            'forma'          => $destino['cash_register_id'] ? 'efectivo' : 'transferencia',
            'comprobante'    => $comprobante,
            'estado'         => Cobro::POR_CONFIRMAR,
            'origen'         => 'empresa',
            'nota'           => $datos['nota'] ?? null,
            'registrado_por' => $usuario->id,
        ]), $datos['medio'], $usuario));
    }

    /** @param array{fecha:string, monto:string|float, forma:string, nota?:?string} $datos */
    public function subirDelCliente(StoreOrder $pedido, Customer $cliente, array $datos, UploadedFile $archivo): Cobro
    {
        $venta = $pedido->sale ?? throw new \RuntimeException('Tu pedido todavía no tiene factura: el pago se registra sobre la factura.');
        $this->exigirPorCobrar($venta, $datos['monto']);

        $cobro = Cobro::create([
            'empresa_id'  => $venta->empresa_id,
            'sale_id'     => $venta->id,
            'customer_id' => $cliente->id,
            'fecha'       => $datos['fecha'],
            'monto'       => $datos['monto'],
            'forma'       => $datos['forma'],
            'comprobante' => $archivo->store("cobros/{$venta->empresa_id}", 'local'),
            'estado'      => Cobro::POR_CONFIRMAR,
            'origen'      => 'cliente',
            'nota'        => $datos['nota'] ?? null,
        ]);

        $pedido->anotar('pago_recibido', "Comprobante por $" . number_format((float) $cobro->monto, 2) . " ({$cobro->formaLegible()}), por confirmar");
        app(NotificarPedido::class)->pagoPorConfirmar($pedido, $cobro);
        $this->avisar($cobro, CobroMail::RECIBIDO);

        return $cobro;
    }

    public function confirmar(Cobro $cobro, string $medio, User $usuario): Cobro
    {
        if ($cobro->estado !== Cobro::POR_CONFIRMAR) {
            throw new \RuntimeException('Ese pago ya fue ' . ($cobro->estado === Cobro::CONFIRMADO ? 'confirmado.' : 'rechazado.'));
        }

        $venta = $cobro->sale;
        app(ContabilidadService::class)->exigirEjercicioAbierto($venta->empresa_id, $cobro->fecha->toDateString());

        DB::transaction(function () use ($cobro, $medio, $usuario, $venta) {
            // Bloquea la venta: dos confirmaciones a la vez no pueden pasarse del total.
            Sale::withoutGlobalScopes()->lockForUpdate()->find($venta->id);
            $this->exigirPorCobrar($venta, $cobro->monto);

            $cobro->update($this->destino($medio) + ['confirmado_por' => $usuario->id, 'confirmado_at' => now()]);
            $asiento = app(AccountingService::class)->generarAsientoCobro($cobro->fresh());
            $cobro->update(['estado' => Cobro::CONFIRMADO, 'journal_entry_id' => $asiento->id]);

            if ($cobro->cash_register_id) {
                CashMovement::ingreso($cobro->empresa_id, $cobro->cash_register_id, 'venta', 'cobro', $cobro->id,
                    $asiento->id, $cobro->monto, "Cobro de la venta {$venta->referencia}", $cobro->fecha);
            }
        });

        $saldo = $venta->saldoPorCobrar();
        if ($pedido = StoreOrder::withoutGlobalScopes()->where('sale_id', $venta->id)->first()) {
            $pedido->anotar('pago_confirmado', "Pago de $" . number_format((float) $cobro->monto, 2) . " ({$cobro->formaLegible()}) · saldo $" . number_format((float) $saldo, 2));
            if (bccomp($saldo, '0', 2) <= 0) {
                $pedido->update(['estado_pago' => 'aprobado']);
                $pedido->anotar('factura_pagada', 'Factura pagada por completo');
            }
        }

        $this->avisar($cobro->fresh(), CobroMail::CONFIRMADO);

        return $cobro;
    }

    public function rechazar(Cobro $cobro, string $motivo, User $usuario): Cobro
    {
        if ($cobro->estado !== Cobro::POR_CONFIRMAR) {
            throw new \RuntimeException('Solo se rechaza un pago que está por confirmar.');
        }

        $cobro->update(['estado' => Cobro::RECHAZADO, 'motivo_rechazo' => $motivo, 'confirmado_por' => $usuario->id, 'confirmado_at' => now()]);

        if ($pedido = StoreOrder::withoutGlobalScopes()->where('sale_id', $cobro->sale_id)->first()) {
            $pedido->anotar('pago_rechazado', "Pago de $" . number_format((float) $cobro->monto, 2) . " no confirmado: {$motivo}");
        }

        $this->avisar($cobro, CobroMail::RECHAZADO);

        return $cobro;
    }

    /** La venta tiene que estar confirmada, a crédito y con saldo para ese monto. */
    private function exigirPorCobrar(Sale $venta, $monto): void
    {
        if ($venta->estado !== 'confirmado' || $venta->forma_pago !== 'credito') {
            throw new \RuntimeException("La venta {$venta->referencia} no tiene nada por cobrar: se registró como pagada.");
        }

        $monto = number_format((float) $monto, 2, '.', '');
        if (bccomp($monto, '0', 2) <= 0) {
            throw new \RuntimeException('El monto del pago tiene que ser mayor que cero.');
        }

        $saldo = $venta->saldoPorCobrar();
        if (bccomp($monto, $saldo, 2) > 0) {
            throw new \RuntimeException('El pago ($' . number_format((float) $monto, 2) . ') es mayor que lo que falta cobrar ($' . number_format((float) $saldo, 2) . ').');
        }
    }

    /** La caja o el banco donde entró el dinero (MedioPago: efectivo:<caja> o transferencia:<banco>). */
    private function destino(string $medio): array
    {
        $a = MedioPago::atributos($medio);
        if (! $a['cash_register_id'] && ! $a['bank_account_id']) {
            throw new \RuntimeException('Elige la caja o la cuenta bancaria donde entró el pago.');
        }

        return ['cash_register_id' => $a['cash_register_id'], 'bank_account_id' => $a['bank_account_id']];
    }

    private function avisar(Cobro $cobro, string $momento): void
    {
        $cobro->loadMissing('sale.empresa', 'customer');
        $correo = $cobro->customer?->email ?? $cobro->sale->customer?->email;

        app(AvisarAlCliente::class)->enviar($correo, new CobroMail($cobro, $momento), "cobro {$cobro->id} · {$momento}");
    }
}
