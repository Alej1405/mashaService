<?php

namespace App\Http\Controllers;

use App\Models\Cobro;
use App\Models\Empresa;
use App\Models\StoreOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * La factura de un pedido y el comprobante de un pago, para los usuarios de la
 * empresa. Son archivos privados: solo los abre quien tiene acceso a esa empresa.
 */
class ArchivosDeCobroController extends Controller
{
    public function factura(Request $request, int $pedido): StreamedResponse
    {
        $p = StoreOrder::withoutGlobalScopes()->findOrFail($pedido);

        return $this->abrir($request, $p->empresa_id, $p->factura_pdf);
    }

    public function comprobante(Request $request, int $cobro): StreamedResponse
    {
        $c = Cobro::withoutGlobalScopes()->findOrFail($cobro);

        return $this->abrir($request, $c->empresa_id, $c->comprobante);
    }

    private function abrir(Request $request, int $empresaId, ?string $ruta): StreamedResponse
    {
        abort_unless($request->user()?->canAccessTenant(Empresa::findOrFail($empresaId)), 403);
        abort_unless($ruta && Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta);
    }
}
