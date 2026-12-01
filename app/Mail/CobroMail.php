<?php

namespace App\Mail;

use App\Models\Cobro;
use App\Models\StoreOrder;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Al cliente, por cada pago de una factura: recibimos su comprobante (lo
 * revisamos), registramos o confirmamos el pago, o no pudimos confirmarlo.
 */
class CobroMail extends Mailable
{
    public const RECIBIDO   = 'recibido';
    public const CONFIRMADO = 'confirmado';
    public const RECHAZADO  = 'rechazado';

    public function __construct(
        public readonly Cobro $cobro,
        public readonly string $momento,
    ) {}

    public function envelope(): Envelope
    {
        $asunto = match ($this->momento) {
            self::RECIBIDO  => 'Recibimos tu comprobante de pago',
            self::RECHAZADO => 'No pudimos confirmar tu pago',
            default         => 'Registramos tu pago',
        };

        return new Envelope(subject: '[' . $this->cobro->sale->empresa->name . '] ' . $asunto);
    }

    public function content(): Content
    {
        $c = $this->cobro;
        $venta = $c->sale;
        $pedido = StoreOrder::withoutGlobalScopes()->where('sale_id', $venta->id)->first();
        $monto = '$' . number_format((float) $c->monto, 2);
        $saldo = (float) $venta->saldoPorCobrar();

        return new Content(
            view: 'emails.cobro',
            with: [
                'empresa' => $venta->empresa,
                'titulo'  => match ($this->momento) {
                    self::RECIBIDO  => 'Recibimos tu comprobante',
                    self::RECHAZADO => 'No pudimos confirmar tu pago',
                    default         => 'Registramos tu pago',
                },
                'nombre'  => $c->customer?->nombre_completo ?: $c->customer?->nombre,
                'mensaje' => match ($this->momento) {
                    self::RECIBIDO  => "Recibimos tu comprobante por {$monto} ({$c->formaLegible()}) de la factura {$venta->referencia}. Lo revisamos y te avisamos cuando quede confirmado.",
                    self::RECHAZADO => "No pudimos confirmar el pago de {$monto} de la factura {$venta->referencia}.",
                    default         => "Registramos tu pago de {$monto} ({$c->formaLegible()}) a la factura {$venta->referencia}.",
                },
                'motivo'  => $this->momento === self::RECHAZADO ? $c->motivo_rechazo : null,
                'saldo'   => $this->momento === self::CONFIRMADO ? $saldo : null,
                'url'     => $pedido
                    ? route('portal.orders.show', [$venta->empresa->slug, $pedido->id])
                    : route('portal.dashboard', $venta->empresa->slug),
                'boton'   => $pedido ? 'Ver mi pedido' : 'Ir al portal',
            ],
        );
    }
}
