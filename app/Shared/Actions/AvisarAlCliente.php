<?php

namespace App\Shared\Actions;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Manda un correo al cliente después de responder: si el correo tarda o falla,
 * lo que se estaba registrando (pedido, factura, pago) se guarda igual y el
 * error queda en el log. Sin correo del cliente no se manda nada.
 */
final class AvisarAlCliente
{
    public function enviar(?string $correo, Mailable $correoAlCliente, string $sobre): void
    {
        if (! $correo) {
            return;
        }

        dispatch(function () use ($correo, $correoAlCliente, $sobre) {
            try {
                Mail::to($correo)->send($correoAlCliente);
            } catch (\Throwable $e) {
                Log::warning('No se pudo enviar el correo al cliente', ['sobre' => $sobre, 'error' => $e->getMessage()]);
            }
        })->afterResponse();
    }
}
