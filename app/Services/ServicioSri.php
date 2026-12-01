<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente del microservicio de declaraciones.
 *
 * El servicio vive aparte, en el VPS de microservicios. Si no responde, la
 * contabilidad del ERP sigue funcionando: solo no se puede generar el archivo,
 * y eso se dice en pantalla en vez de romper.
 */
class ServicioSri
{
    public function __construct(
        private readonly ?string $base = null,
        private readonly ?string $token = null,
    ) {}

    private function url(): string
    {
        return rtrim((string) ($this->base ?? config('services.sri.url')), '/');
    }

    public function configurado(): bool
    {
        return $this->url() !== '';
    }

    private function peticion()
    {
        $http = Http::timeout(20)->acceptJson();
        $token = $this->token ?? config('services.sri.token');

        return $token ? $http->withToken($token) : $http;
    }

    /** ¿Está arriba? Para pintarlo en la pantalla de declaraciones. */
    public function salud(): array
    {
        if (! $this->configurado()) {
            return ['arriba' => false, 'detalle' => 'El servicio no está configurado todavía.'];
        }

        try {
            $r = $this->peticion()->get($this->url() . '/salud');

            return $r->successful()
                ? ['arriba' => true, 'detalle' => 'versión ' . ($r->json('version') ?? '?')]
                : ['arriba' => false, 'detalle' => 'respondió ' . $r->status()];
        } catch (\Throwable $e) {
            return ['arriba' => false, 'detalle' => 'sin respuesta: ' . str($e->getMessage())->limit(80)];
        }
    }

    /**
     * @param  array<int, array{concepto: string, valor: string}>  $conceptos
     * @return array{ok: bool, xml?: string, error?: string}
     */
    public function formulario101(string $ruc, int $ejercicio, array $conceptos): array
    {
        if (! $this->configurado()) {
            return ['ok' => false, 'error' => 'El servicio de declaraciones no está configurado.'];
        }

        try {
            $r = $this->peticion()->post($this->url() . '/formulario-101/xml', [
                'ruc' => $ruc, 'ejercicio' => $ejercicio, 'conceptos' => $conceptos,
            ]);

            return $r->successful()
                ? ['ok' => true, 'xml' => $r->body()]
                : ['ok' => false, 'error' => 'El servicio respondió ' . $r->status()];
        } catch (\Throwable $e) {
            Log::warning('Servicio SRI sin respuesta', ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'El servicio no respondió. La contabilidad no se ve afectada.'];
        }
    }

    /** @param array<int, array{concepto: string, valor: string}> $conceptos */
    public function auditar101(string $ruc, int $ejercicio, array $conceptos): array
    {
        if (! $this->configurado()) {
            return ['ok' => false, 'error' => 'El servicio de declaraciones no está configurado.'];
        }

        try {
            $r = $this->peticion()->post($this->url() . '/formulario-101/auditar', [
                'ruc' => $ruc, 'ejercicio' => $ejercicio, 'conceptos' => $conceptos,
            ]);

            return $r->successful()
                ? ['ok' => true] + $r->json()
                : ['ok' => false, 'error' => 'El servicio respondió ' . $r->status()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'El servicio no respondió.'];
        }
    }

    /**
     * Manda los casilleros ya calculados y recibe el XML del 104.
     *
     * El microservicio no consulta la base del ERP: recibe el dato hecho. Así
     * no hay dos sitios calculando el mismo impuesto.
     *
     * @param  array<string, float>  $casilleros
     * @return array{ok: bool, xml?: string, error?: string}
     */
    public function formulario104(string $ruc, int $anio, int $mes, array $casilleros): array
    {
        return $this->generar('/formulario-104/xml', [
            'ruc' => $ruc, 'anio' => $anio, 'mes' => $mes, 'casilleros' => $casilleros,
        ]);
    }

    /**
     * Manda el detalle del mes y recibe el XML del anexo transaccional.
     *
     * @return array{ok: bool, xml?: string, error?: string}
     */
    public function ats(array $datos): array
    {
        return $this->generar('/ats/xml', $datos);
    }

    /** Manda socios, administradores y beneficiarios; recibe el XML del REBEFICS. */
    public function rebefics(array $datos): array
    {
        return $this->generar('/rebefics/xml', $datos);
    }

    /** Manda las utilidades del ejercicio; recibe el XML del anexo de dividendos. */
    public function adi(array $datos): array
    {
        return $this->generar('/adi/xml', $datos);
    }

    /** Lo común de las dos: pedir el XML y no romper el ERP si no hay servicio. */
    private function generar(string $ruta, array $cuerpo): array
    {
        if (! $this->configurado()) {
            return ['ok' => false, 'error' => 'El microservicio de declaraciones no está configurado.'];
        }

        try {
            // Un anexo de un mes cargado tarda más que una consulta normal.
            $r = Http::timeout(120)->acceptJson()
                ->withToken($this->token ?? config('services.sri.token'))
                ->post($this->url() . $ruta, $cuerpo);

            // 422: el archivo no cumple la ficha técnica; el detalle dice qué falta.
            if ($r->status() === 422) {
                return ['ok' => false, 'error' => (string) ($r->json('detail') ?? 'El archivo no cumple la ficha técnica.')];
            }

            if (! $r->successful()) {
                Log::warning('microservicio SRI respondió ' . $r->status(), ['ruta' => $ruta]);

                return ['ok' => false, 'error' => 'El servicio respondió ' . $r->status() . '.'];
            }

            return ['ok' => true, 'xml' => $r->json('xml') ?? $r->body()];
        } catch (\Throwable $e) {
            Log::error('microservicio SRI sin respuesta', ['ruta' => $ruta, 'error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'Sin respuesta del servicio: ' . str($e->getMessage())->limit(120)];
        }
    }

    /**
     * Pide al servicio que lea un listado del portal del SRI.
     *
     * El lector vive allá, no aquí, porque el mismo parseo lo usará la web
     * cuando alguien sin ERP suba su archivo para sacar su formulario.
     *
     * @return array{ok: bool, tipo?: string, comprobantes?: array, periodos?: array, avisos?: array, error?: string}
     */
    public function leerComprobantes(string $contenido, ?string $tipo = null): array
    {
        if (! $this->configurado()) {
            return ['ok' => false, 'error' => 'El microservicio de declaraciones no está configurado.'];
        }

        // El portal entrega el listado de emitidos en ISO-8859-1 (USHIÑA sale como
        // USHI\xD1A): sin pasarlo a UTF-8, json_encode rechaza el archivo entero.
        if (! mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido);

        try {
            $r = Http::timeout(120)->acceptJson()
                ->withToken($this->token ?? config('services.sri.token'))
                ->post($this->url() . '/comprobantes/leer', array_filter([
                    'contenido' => $contenido,
                    'tipo'      => $tipo,
                ]));

            if ($r->status() === 422) {
                return ['ok' => false, 'error' => $r->json('detail') ?? 'El archivo no tiene el formato del SRI.'];
            }

            if (! $r->successful()) {
                return ['ok' => false, 'error' => 'El servicio respondió ' . $r->status() . '.'];
            }

            return ['ok' => true] + $r->json();
        } catch (\Throwable $e) {
            Log::error('microservicio SRI: no se pudo leer el archivo', ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'Sin respuesta del servicio: ' . str($e->getMessage())->limit(120)];
        }
    }

    /**
     * Lee el comprobante en PDF de una declaración ya presentada.
     *
     * De aquí sale el historial de una empresa que llega con años de
     * declaraciones hechas: los 152 casilleros de cada mes, y con ellos el
     * rastro del crédito tributario.
     *
     * @return array{ok: bool, cabecera?: array, casilleros?: array, resumen?: array, avisos?: array, error?: string}
     */
    public function leerDeclaracionPdf(string $contenido, string $nombre = ''): array
    {
        return $this->leerPdf('/declaracion/leer', $contenido, $nombre);
    }

    /** La confirmación de presentación del ATS que da el portal: RUC, período y fecha y hora. */
    public function leerConfirmacionAts(string $contenido, string $nombre = ''): array
    {
        return $this->leerPdf('/ats/confirmacion/leer', $contenido, $nombre);
    }

    /** Lo común de los lectores de PDF del SRI. */
    private function leerPdf(string $ruta, string $contenido, string $nombre): array
    {
        if (! $this->configurado()) {
            return ['ok' => false, 'error' => 'El microservicio de declaraciones no está configurado.'];
        }

        try {
            $r = Http::timeout(120)->acceptJson()
                ->withToken($this->token ?? config('services.sri.token'))
                ->post($this->url() . $ruta, [
                    'archivo_base64' => base64_encode($contenido),
                    'nombre'         => $nombre,
                ]);

            if ($r->status() === 422) {
                return ['ok' => false, 'error' => $r->json('detail') ?? 'No se pudo leer el PDF.'];
            }

            if (! $r->successful()) {
                return ['ok' => false, 'error' => 'El servicio respondió ' . $r->status() . '.'];
            }

            return ['ok' => true] + $r->json();
        } catch (\Throwable $e) {
            Log::error('microservicio SRI: no se pudo leer el PDF', ['ruta' => $ruta, 'error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'Sin respuesta del servicio: ' . str($e->getMessage())->limit(120)];
        }
    }

    /**
     * Comprueba que el crédito tributario encadene de un mes al siguiente.
     *
     * @param  array<int, array{anio: int, mes: int, casilleros: array}>  $periodos
     */
    public function verificarCadena(array $periodos): array
    {
        if (! $this->configurado() || $periodos === []) {
            return ['verificado' => false, 'saltos' => [], 'faltantes' => [], 'periodos' => count($periodos)];
        }

        try {
            $r = Http::timeout(60)->acceptJson()
                ->withToken($this->token ?? config('services.sri.token'))
                ->post($this->url() . '/declaracion/verificar-cadena', ['periodos' => $periodos]);

            // Si el microservicio no responde, la cadena queda sin verificar.
            // Decir que cuadra sería afirmar algo que nadie comprobó.
            return $r->successful()
                ? $r->json() + ['verificado' => true]
                : ['verificado' => false, 'saltos' => [], 'faltantes' => []];
        } catch (\Throwable $e) {
            return ['verificado' => false, 'saltos' => [], 'faltantes' => []];
        }
    }

    /**
     * Lee el XML de un comprobante electrónico (el adjunto de un correo).
     * Va en base64 porque el SRI y los proveedores lo emiten en ISO-8859-1.
     *
     * @return array{ok: bool, estado?: string, comprobante?: array, error?: string}
     */
    public function leerXmlComprobante(string $xml): array
    {
        return $this->comprobante('post', '/comprobantes/xml', ['xml' => base64_encode($xml), 'base64' => true]);
    }

    /**
     * Pide al SRI el comprobante autorizado por su clave de acceso (foto del RIDE,
     * o un correo que trae solo el PDF).
     *
     * @return array{ok: bool, estado?: string, comprobante?: array, error?: string}
     */
    public function autorizacionComprobante(string $clave): array
    {
        return $this->comprobante('get', '/comprobantes/autorizacion/' . $clave);
    }

    /**
     * Saca la clave de acceso de la foto de un RIDE (código de barras, o los dígitos
     * impresos si el código no se lee). Lo hace el microservicio; aquí solo se pide.
     *
     * @return array{ok: bool, clave?: string, metodo?: string, error?: string}
     */
    public function claveDesdeFoto(string $imagen): array
    {
        return $this->claveDesde('/comprobantes/foto', ['imagen' => base64_encode($imagen)], 'la foto');
    }

    /**
     * Saca la clave de acceso del PDF de un RIDE (el que el facturador le envía al
     * cliente): del texto del PDF, o de sus imágenes si es escaneado.
     *
     * @return array{ok: bool, clave?: string, cod_doc?: string, ruc_emisor?: string, numero?: string, metodo?: string, error?: string}
     */
    public function claveDesdePdf(string $pdf): array
    {
        return $this->claveDesde('/comprobantes/pdf', ['pdf' => base64_encode($pdf)], 'el PDF');
    }

    /** Lo común de leer la clave de un archivo: el servicio responde ok=false si lo abrió y no la encontró. */
    private function claveDesde(string $ruta, array $datos, string $queEs): array
    {
        if (! $this->configurado()) {
            return ['ok' => false, 'error' => 'El microservicio del SRI no está configurado.'];
        }

        try {
            $r = $this->peticion()->timeout(90)->post($this->url() . $ruta, $datos);
            if (in_array($r->status(), [413, 422], true)) {
                return ['ok' => false, 'error' => (string) ($r->json('detail') ?? "No se pudo leer {$queEs}.")];
            }
            if (! $r->successful()) {
                return ['ok' => false, 'error' => 'El servicio respondió ' . $r->status() . '.'];
            }

            return (array) $r->json();
        } catch (\Throwable $e) {
            Log::error("microservicio SRI: clave desde {$queEs}", ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'No se pudo hablar con el microservicio del SRI.'];
        }
    }

    private function comprobante(string $metodo, string $ruta, array $datos = []): array
    {
        if (! $this->configurado()) {
            return ['ok' => false, 'error' => 'El microservicio del SRI no está configurado.'];
        }

        try {
            $r = $this->peticion()->timeout(40)->{$metodo}($this->url() . $ruta, $datos);

            if (in_array($r->status(), [422, 502], true)) {
                return ['ok' => false, 'error' => (string) ($r->json('detail') ?? 'El comprobante no se pudo leer.')];
            }
            if (! $r->successful()) {
                return ['ok' => false, 'error' => 'El servicio respondió ' . $r->status() . '.'];
            }

            return ['ok' => true] + $r->json();
        } catch (\Throwable $e) {
            Log::error('microservicio SRI: comprobante electrónico', ['ruta' => $ruta, 'error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'Sin respuesta del servicio: ' . str($e->getMessage())->limit(120)];
        }
    }
}
