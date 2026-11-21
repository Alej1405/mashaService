<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Solo quien tiene sesión en un panel puede subir archivos temporales de Livewire.
 * Sin esto, cualquier componente público (el login de Filament) entregaba URL de
 * subida a un anónimo (incidente 2026-11-20). Responde 401 sin redirigir.
 */
class SubidaSoloConSesion
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(auth()->check(), 401);

        return $next($request);
    }
}
