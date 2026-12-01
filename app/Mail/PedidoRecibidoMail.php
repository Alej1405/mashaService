<?php

namespace App\Mail;

use App\Models\Empresa;
use App\Models\StoreOrder;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Confirmación al cliente de que su pedido llegó, con el detalle y el enlace al portal. */
class PedidoRecibidoMail extends Mailable
{
    public function __construct(
        public readonly StoreOrder $order,
        public readonly Empresa $empresa,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '[' . $this->empresa->name . '] Recibimos tu pedido ' . $this->order->numero
        );
    }

    public function content(): Content
    {
        $customer = $this->order->customer;

        return new Content(
            view: 'emails.pedido-recibido',
            with: [
                'empresa' => $this->empresa,
                'order'   => $this->order,
                'titulo'  => 'Recibimos tu pedido',
                'nombre'  => $customer?->nombre_completo ?: $customer?->nombre,
                'url'     => route('portal.orders.show', [$this->empresa->slug, $this->order->id]),
            ],
        );
    }
}
