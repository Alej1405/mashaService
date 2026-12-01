<?php

namespace App\Modules\Ecommerce\Actions;

use App\Mail\PedidoFacturadoMail;
use App\Models\ComprobanteSri;
use App\Models\Sale;
use App\Models\StoreOrder;
use App\Models\User;
use App\Services\ClasificadorComprobantesService;
use App\Services\ServicioSri;
use App\Shared\Actions\AvisarAlCliente;
use App\Shared\Attributes\Documentado;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Storage;

/**
 * La factura de un pedido terminado. Se emite en el facturador y aquí se sube su
 * PDF (el RIDE que recibe el cliente):
 *
 *  1. El microservicio del SRI saca la clave de acceso del PDF, y con ella trae
 *     el XML autorizado.
 *  2. La venta se registra por el mismo camino que «Clasificar comprobantes»
 *     (a crédito: queda por cobrar), y el comprobante queda conciliado: el
 *     listado del portal que se suba después no la cuenta dos veces. Si ya se
 *     había registrado desde ahí, se liga esa misma venta.
 *  3. El pedido guarda la venta y el PDF, lo anota en su historial y el cliente
 *     recibe la factura por correo.
 */
#[Documentado(
    grupo: 'Tienda',
    descripcion: 'Liga la factura (PDF del facturador) a un pedido terminado: registra la venta por cobrar y se la envía al cliente.',
    tipo: 'action',
)]
final class FacturarPedido
{
    /** Un pedido se factura cuando ya está terminado. */
    public const ESTADOS = ['producido', 'enviado', 'entregado'];

    /** Código del SRI para factura (tabla 3 de la ficha técnica). */
    private const FACTURA = '01';

    public function __construct(
        private readonly ServicioSri $sri,
        private readonly ClasificadorComprobantesService $clasificador,
    ) {}

    public function handle(StoreOrder $pedido, string $rutaPdf, User $usuario): Sale
    {
        $pedido->loadMissing('empresa', 'customer');

        if (! in_array($pedido->estado, self::ESTADOS, true)) {
            throw new \RuntimeException('Solo se factura un pedido terminado.');
        }
        if ($pedido->sale_id) {
            throw new \RuntimeException('Este pedido ya tiene su factura.');
        }

        $leida = $this->sri->claveDesdePdf((string) file_get_contents($rutaPdf));
        if (! ($leida['ok'] ?? false)) {
            throw new \RuntimeException($leida['error'] ?? 'No pude leer la clave de acceso del PDF.');
        }
        $clave = (string) $leida['clave'];
        if (($leida['cod_doc'] ?? '') !== self::FACTURA) {
            throw new \RuntimeException('Ese comprobante no es una factura.');
        }
        if (($leida['ruc_emisor'] ?? '') !== (string) $pedido->empresa->numero_identificacion) {
            throw new \RuntimeException("Esa factura la emitió otro RUC ({$leida['ruc_emisor']}), no {$pedido->empresa->name}.");
        }

        $lectura = $this->sri->autorizacionComprobante($clave);
        if (! ($lectura['ok'] ?? false)) {
            throw new \RuntimeException('No pude consultar la factura en el SRI (' . ($lectura['error'] ?? 'sin respuesta') . '). Prueba de nuevo en unos minutos.');
        }
        if (($lectura['estado'] ?? '') !== 'AUTORIZADO') {
            $dice = implode(' · ', $lectura['mensajes'] ?? []) ?: ($lectura['mensaje'] ?? '');
            throw new \RuntimeException('El SRI no da esa factura como autorizada (' . ($lectura['estado'] ?? 'sin estado')
                . ($dice ? ": {$dice}" : '') . '). Si se acaba de emitir, prueba en unos minutos.');
        }

        $xml = $lectura['comprobante'];
        $comprador = (string) ($xml['comprador']['identificacion'] ?? '');
        $cliente = (string) $pedido->customer?->numero_identificacion;
        if ($cliente !== '' && $comprador !== $cliente) {
            throw new \RuntimeException("La factura está a nombre de {$xml['comprador']['razon_social']} ({$comprador}), no del cliente del pedido.");
        }

        $venta = $this->venta($pedido->empresa_id, $clave, $xml, $usuario);

        $ruta = Storage::disk('local')->putFileAs("facturas/{$pedido->empresa_id}", new File($rutaPdf), "{$pedido->numero}.pdf");
        $pedido->update(['sale_id' => $venta->id, 'factura_pdf' => $ruta, 'facturado_at' => now()]);
        $pedido->anotar('facturado', "Factura {$venta->referencia} por $" . number_format((float) $venta->total, 2));

        $pedido = $pedido->fresh(['empresa', 'customer', 'sale']);
        app(AvisarAlCliente::class)->enviar($pedido->customer?->email, new PedidoFacturadoMail($pedido), "factura del pedido {$pedido->numero}");

        return $venta;
    }

    /** La venta de esa factura: la que ya estaba registrada, o una nueva a crédito. */
    private function venta(int $empresaId, string $clave, array $xml, User $usuario): Sale
    {
        $c = ComprobanteSri::firstOrCreate(
            ['empresa_id' => $empresaId, 'clave_acceso' => $clave],
            ComprobanteSri::datosDesdeXml($xml, 'emitido'),
        );

        if ($c->conciliado_con === 'sale') {
            if (StoreOrder::withoutGlobalScopes()->where('sale_id', $c->conciliado_id)->exists()) {
                throw new \RuntimeException("La factura {$c->numero} ya está ligada a otro pedido.");
            }

            return Sale::withoutGlobalScopes()->findOrFail($c->conciliado_id);
        }
        if ($c->conciliado_con) {
            throw new \RuntimeException("La factura {$c->numero} ya está registrada en el ERP como otra cosa ({$c->conciliado_con}).");
        }

        $r = $this->clasificador->registrarConDetalle($c, 'credito', $usuario->id);
        if (! ($r['ok'] ?? false)) {
            throw new \RuntimeException($r['error'] ?? 'No se pudo registrar la venta de esa factura.');
        }

        return Sale::withoutGlobalScopes()->findOrFail($r['id']);
    }
}
