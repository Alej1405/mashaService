<?php

namespace App\Mail;

use App\Models\StoreOrder;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Al cliente: agregamos la factura de su pedido, con el PDF adjunto. */
class PedidoFacturadoMail extends Mailable
{
    public function __construct(public readonly StoreOrder $pedido) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '[' . $this->pedido->empresa->name . '] Factura de tu pedido ' . $this->pedido->numero
        );
    }

    public function content(): Content
    {
        $p = $this->pedido;
        $venta = $p->sale;

        return new Content(
            view: 'emails.pedido-facturado',
            with: [
                'empresa' => $p->empresa,
                'titulo'  => 'Agregamos tu factura',
                'nombre'  => $p->customer?->nombre_completo ?: $p->customer?->nombre,
                'numero'  => $p->numero,
                'factura' => $venta?->referencia,
                'total'   => '$' . number_format((float) $venta?->total, 2),
                'saldo'   => $venta ? (float) $venta->saldoPorCobrar() : 0.0,
                'url'     => route('portal.orders.show', [$p->empresa->slug, $p->id]),
            ],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        if (! $this->pedido->factura_pdf) {
            return [];
        }

        return [
            Attachment::fromStorageDisk('local', $this->pedido->factura_pdf)
                ->as('Factura ' . ($this->pedido->sale?->referencia ?? $this->pedido->numero) . '.pdf')
                ->withMime('application/pdf'),
        ];
    }
}
