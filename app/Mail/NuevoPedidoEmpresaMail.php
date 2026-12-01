<?php

namespace App\Mail;

use App\Models\Empresa;
use App\Models\StoreOrder;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A los administradores de la empresa: entró un pedido nuevo desde el portal. */
class NuevoPedidoEmpresaMail extends Mailable
{
    /** @param list<string> $ordenes referencias de las órdenes de producción */
    public function __construct(
        public readonly StoreOrder $order,
        public readonly Empresa $empresa,
        public readonly array $ordenes = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '[' . $this->empresa->name . '] Nuevo pedido ' . $this->order->numero
                . ' · ' . ($this->order->customer?->nombre_completo ?? 'Cliente')
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.nuevo-pedido-empresa',
            with: [
                'empresa' => $this->empresa,
                'order'   => $this->order,
                'cliente' => $this->order->customer?->nombre_completo ?? 'Cliente',
                'ordenes' => $this->ordenes,
                'url'     => \App\Filament\Operaciones\Pages\ProduccionPage::getUrl(panel: 'operaciones', tenant: $this->empresa),
            ],
        );
    }
}
