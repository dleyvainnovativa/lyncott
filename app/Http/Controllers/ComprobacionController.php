<?php

namespace App\Http\Controllers;

use App\Models\Banco;
use App\Models\Comprobacion;
use App\Models\Empleado;
use App\Models\Gasto;
use App\Models\SmartkerPayload;
use App\Services\SmartkerClient;
use App\Services\SmartkerPayloadBuilder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ComprobacionController extends Controller
{
    /** Landing page with the two flow options (anticipo / comprobación) + Microsoft login. */
    public function welcome(Request $request): View
    {
        return view('bienvenida', [
            'user'      => $request->session()->get('firebase_user'),
            'firebase'  => config('firebase.web'),
            'authError' => $request->session()->get('auth_error'),
        ]);
    }

    /** Flow shell (sidebar + paginated steps). $flujo comes from the route. */
    public function flujo(string $flujo): View
    {
        abort_unless(in_array($flujo, ['anticipo', 'comprobacion'], true), 404);

        return view('comprobacion.flujo', [
            'flujo'       => $flujo,
            'categorias'  => config('smartker.categorias', []),
            'centros'     => $this->centrosCosto(),
            'tiposGasto'  => $this->tiposGasto($flujo),
            'bancos'      => Banco::where('activo', true)->orderBy('nombre')->get(['clave', 'nombre']),
        ]);
    }

    public function index(): View
    {
        return view('comprobacion.index', [
            'categorias'  => config('smartker.categorias', []),
            'centros'     => $this->centrosCosto(),
            'tiposGasto'  => $this->tiposGasto(),
            'bancos'      => Banco::where('activo', true)->orderBy('nombre')->get(['clave', 'nombre']),
        ]);
    }

    /** Phase 2 — lookup employee by número de empleado + RFC. */
    public function buscarEmpleado(Request $request): JsonResponse
    {
        $data = $request->validate([
            'numero_empleado' => ['required', 'string', 'max:30'],
        ], [], [
            'numero_empleado' => 'número de empleado',
        ]);

        $empleado = Empleado::query()
            ->where('numero_empleado', $data['numero_empleado'])
            ->first();

        if (! $empleado) {
            return response()->json([
                'message' => 'No encontramos un empleado con ese número. Verifica el dato.',
            ], 404);
        }

        // Solo tarjetas con número asignado: una tarjeta sin número no sirve para
        // la comprobación. Si el empleado no tiene ninguna, no se permite continuar.
        $tarjetas = $empleado->tarjetasActivas()
            ->orderBy('nombre')
            ->get(\App\Models\Tarjeta::PUBLIC_FIELDS)
            ->filter(fn ($t) => trim((string) ($t->numero ?? '')) !== '')
            ->values();

        if ($tarjetas->isEmpty()) {
            return response()->json([
                'message' => 'El empleado no tiene una tarjeta con número asignado. No es posible continuar con la comprobación.',
            ], 422);
        }

        return response()->json([
            'empleado' => $empleado->only(Empleado::PUBLIC_FIELDS),
            'tarjetas' => $tarjetas->toArray(),
        ]);
    }

    /** Phase 4 — (optional) parse a CFDI 4.0 XML server-side. Front parses client-side. */
    public function parseCfdi(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'El parseo de CFDI se realiza en el navegador en esta versión.',
        ], 501);
    }

    /** Server-side proxy to the Venvers fiscal-validation service (keeps the api-key secret). */
    public function validarCfdi(Request $request): JsonResponse
    {
        $xml = $this->decodeXml((string) $request->input('xmlB64', ''));
        Log::debug('Validar CFDI request', ['xml_length' => strlen($xml), 'xml_preview' => substr($xml, 0, 200)]);
        if ($xml === '') {
            return response()->json(['ok' => false, 'message' => 'No se recibió el XML del comprobante.'], 422);
        }

        // 1ª validación (nuestra): identidad del receptor (RFC + CP + régimen),
        // ANTES de Venvers. Si pasa, sigue el flujo normal; si no, se rechaza
        // aquí (BLOQUEA) con mensaje claro y sin llamar a Venvers. Mapa vacío
        // => se omite y se delega todo a Venvers.
        if ($rechazo = $this->validarReceptor($xml)) {
            return response()->json($rechazo);
        }

        $key = (string) config('venvers.key');
        if ($key === '') {
            return response()->json([
                'ok'      => false,
                'message' => 'La validación fiscal no está configurada (falta VENVERS_API_KEY).',
            ], 503);
        }

        // Send the raw CFDI as the request body (Content-Type: application/xml),
        // like the working portal call: consultarSat goes on the query string and
        // the receiving company (for group keys) in X-Empresa-Rfc. (This endpoint
        // rejects a multipart body with "El cuerpo debe contener el XML del CFDI".)
        $headers = [
            'X-Api-Key' => $key,
            'Accept'    => 'application/json',
        ];
        if ($rfc = (string) config('venvers.empresa_rfc')) {
            $headers['X-Empresa-Rfc'] = $rfc;   // multi-company group keys
        }

        $url = (string) config('venvers.url');
        $url .= (str_contains($url, '?') ? '&' : '?')
            . 'consultarSat=' . (config('venvers.consultar_sat', true) ? 'true' : 'false');

        try {
            $resp = \Illuminate\Support\Facades\Http::withHeaders($headers)
                ->timeout((int) config('venvers.timeout', 40))
                ->withBody($xml, 'application/xml')
                ->post($url);
        } catch (\Throwable $e) {
            Log::warning('Venvers request failed', ['error' => $e->getMessage()]);
            return response()->json(['ok' => false, 'message' => 'No se pudo contactar el servicio de recepción fiscal.'], 502);
        }

        // Some responses capitalize the top-level keys (Success/Message/Data).
        $json   = array_change_key_case((array) $resp->json(), CASE_LOWER);
        $status = $resp->status();

        // 200 covers recibida / duplicada / rechazada — all carry a usable body.
        if ($status === 200 && ! empty($json['data'])) {
            Log::info('Venvers RecepcionFiscal ok', ['estatus' => $json['data']['recepcion']['estatus'] ?? null, 'json' => $json]);
            return response()->json(\App\Services\ValidacionFiscal::normalize($json));
        }

        Log::warning('Venvers RecepcionFiscal failed', ['status' => $status, 'body' => $json]);

        // Backward-compat: legacy ValidacionFiscal 400-with-body (errorCode/matriz).
        if ($status === 400 && ! empty($json['data'])) {
            return response()->json(\App\Services\ValidacionFiscal::normalize($json));
        }

        // Venvers rechazó con un mensaje legible (p. ej. 422: el RFC receptor no
        // está en SU listado de empresa). Se muestra como "Factura inválida" con
        // el motivo, en lugar de un error crudo / reintentable.
        $venversMsg = trim((string) ($json['message'] ?? ''));
        if ($status === 422 && $venversMsg !== '') {
            return response()->json($this->noValidado($venversMsg, 'RFC_RECEPTOR_VENVERS', 'Receptor (Venvers)'));
        }

        // Codes that won't fix on retry -> "No validado" with a specific message.
        $noValidado = [
            400 => 'Solicitud mal formada (revisa el XML/PDF).',
            401 => 'API key inválida o sin acceso a esta empresa.',
            413 => 'El archivo supera 10 MB.',
        ];
        if (isset($noValidado[$status])) {
            return response()->json([
                'ok'        => true,
                'esValido'  => false,
                'status'    => 'no_validado',
                'duplicado' => false,
                'mensaje'      => $noValidado[$status],
                'mensaje_full' => $noValidado[$status],
                'checks'    => [],
                'fallidas'  => [],
            ]);
        }

        // 429 / 503 / other -> retryable "Error" chip.
        $retry = match ($status) {
            503     => 'El SAT no respondió a tiempo. Reintenta en un momento.',
            429     => 'Demasiadas solicitudes. Reintenta en un momento.',
            default => 'El servicio de recepción respondió con un error (' . $status . ').',
        };
        return response()->json(['ok' => false, 'message' => $retry], 502);
    }

    /**
     * Extract the CFDI's UUID (folio fiscal) from the PDF's text layer, so the
     * PDF can be paired with its XML row by content rather than by filename.
     * Returns { ok, uuid } on success, or { ok:false, reason } when the PDF has
     * no usable text (scanned/flattened) or carries no UUID — the front end then
     * falls back to filename pairing and flags the row as "no verificado".
     */
    public function pdfUuid(Request $request): JsonResponse
    {
        $bytes = $this->decodeDataUri((string) $request->input('pdfB64', ''));
        if ($bytes === '') {
            return response()->json(['ok' => false, 'reason' => 'sin_pdf'], 422);
        }

        try {
            $text = (new \Smalot\PdfParser\Parser())->parseContent($bytes)->getText();
        } catch (\Throwable $e) {
            Log::warning('PDF UUID parse failed', ['error' => $e->getMessage()]);
            return response()->json(['ok' => false, 'reason' => 'ilegible']);
        }

        if (trim($text) === '') {
            return response()->json(['ok' => false, 'reason' => 'sin_texto']);
        }

        if (preg_match('/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/', $text, $m)) {
            return response()->json(['ok' => true, 'uuid' => strtoupper($m[0])]);
        }

        // Fallback por folio: si no hay UUID, ver si algún folio candidato (del XML)
        // aparece en el texto del PDF. Solo folios de 3+ caracteres (evita falsos
        // positivos con números cortos).
        foreach (array_map(fn ($f) => trim((string) $f), (array) $request->input('folios', [])) as $folio) {
            if (strlen($folio) < 3) {
                continue;
            }
            if (preg_match('/(^|[^0-9A-Za-z])' . preg_quote($folio, '/') . '([^0-9A-Za-z]|$)/i', $text)) {
                return response()->json(['ok' => false, 'reason' => 'uuid_no_encontrado', 'folio' => $folio]);
            }
        }

        return response()->json(['ok' => false, 'reason' => 'sin_uuid']);
    }

    /**
     * Classify a batch of SAT ClaveProdServ codes (one network call per unique,
     * uncached code; division/grupo/clase/clave are derived locally). Returns a
     * map { code => { code, division, grupo, clase, clave, descripcion } }.
     */
    public function clasificar(Request $request): JsonResponse
    {
        $claves = array_filter(array_map(
            fn ($c) => (string) $c,
            (array) $request->input('claves', []),
        ));

        return response()->json([
            'map' => \App\Services\ProdClassifier::classifyMany($claves),
        ]);
    }

    /**
     * Transporte interino de advertencias (Fase 2): hasta que Smartker entregue
     * un campo dedicado, se anexan a la justificación del renglón para que el
     * Revisor las vea en Smartker. Controlado por config/reglas_cfdi.php.
     */
    private function justificacionConAdvertencias(array $g): ?string
    {
        $just = trim((string) ($g['justificacion'] ?? ''));

        if (! config('reglas_cfdi.advertencias_a_justificacion', true)) {
            return $just !== '' ? $just : null;
        }

        $textos = [];
        foreach ((array) ($g['advertencias'] ?? []) as $a) {
            $t = trim((string) ($a['texto'] ?? ''));
            if ($t !== '') {
                $textos[] = $t;
            }
        }
        if (! $textos) {
            return $just !== '' ? $just : null;
        }

        $aviso = '⚠ Advertencias: ' . implode(' | ', $textos);
        return $just !== '' ? $just . ' — ' . $aviso : $aviso;
    }

    /**
     * RESICO (Fase 3): para un emisor Persona Física (RFC de 13 caracteres) en
     * régimen 626, la retención de ISR debe ser 1.25% del subtotal. Se calcula y
     * se registra (override) de forma autoritativa en el servidor, sin confiar en
     * el valor del cliente. No aplica a los demás emisores.
     */
    private function aplicarIsrResico(array $gastos): array
    {
        $reg  = (string) config('reglas_cfdi.regimen_resico', '626');
        $tasa = (float) config('reglas_cfdi.isr_resico_tasa', 0.0125);

        foreach ($gastos as &$g) {
            $rfc     = strtoupper(trim((string) ($g['rfc'] ?? '')));
            $regimen = trim((string) ($g['regimenEmisor'] ?? ''));
            if (strlen($rfc) === 13 && $regimen === $reg) {
                $g['isr_retenido'] = round((float) ($g['subtotal'] ?? 0) * $tasa, 2);
            }
        }
        unset($g);

        return $gastos;
    }

    /** Keep only the fields we store per gasto for the products record. */
    private function sanitizeProductos(array $productos): array
    {
        $out = [];
        foreach ($productos as $p) {
            $code = (string) ($p['code'] ?? '');
            if (trim($code) === '') {
                continue;
            }
            $out[] = [
                'code'        => $code,
                'concepto'    => trim((string) ($p['concepto'] ?? '')),
                'division'    => (string) ($p['division'] ?? ''),
                'grupo'       => (string) ($p['grupo'] ?? ''),
                'clase'       => (string) ($p['clase'] ?? ''),
                'clave'       => (string) ($p['clave'] ?? ''),
                'descripcion' => trim((string) ($p['descripcion'] ?? '')),
            ];
        }
        return $out;
    }

    /**
     * Flat, deduped (by code) JSON of the card's products for Smartker field 89.
     * The structural fields + the official description are resolved server-side
     * (cached) so the payload never trusts client-computed classification; the
     * XML concepto text is the only client-supplied field. Capped at 30 000 chars
     * (the field's limit) — trimmed with a warning if a card ever exceeds it.
     */
    private function productosPayload(array $gastos): string
    {
        $seen = [];
        $out  = [];

        foreach ($gastos as $g) {
            foreach ((array) ($g['productos'] ?? []) as $p) {
                $raw  = preg_replace('/\D/', '', (string) ($p['code'] ?? '')) ?? '';
                if ($raw === '') {
                    continue;
                }
                $code = str_pad(substr($raw, 0, 8), 8, '0', STR_PAD_LEFT);
                if (isset($seen[$code])) {
                    continue;
                }
                $seen[$code] = true;

                $cl = \App\Services\ProdClassifier::classify($code);
                $out[] = [
                    'code'        => $cl['code'],
                    'concepto'    => trim((string) ($p['concepto'] ?? '')),
                    'division'    => $cl['division'],
                    'grupo'       => $cl['grupo'],
                    'clase'       => $cl['clase'],
                    'clave'       => $cl['clave'],
                    'descripcion' => $cl['descripcion'],
                ];
            }
        }

        $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 30000) {
            Log::warning('Productos JSON supera 30000 chars; se trunca.', ['count' => count($out), 'len' => strlen($json)]);
            while ($out && strlen(json_encode($out, JSON_UNESCAPED_UNICODE)) > 30000) {
                array_pop($out);
            }
            $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        }

        return $json;
    }

    /**
     * 1ª validación de identidad del receptor (RFC + CP + régimen), por empresa.
     * Devuelve un payload no_validado (BLOQUEA) si algo falla, o null si pasa /
     * si no hay empresas configuradas (entonces se delega a Venvers).
     */
    private function validarReceptor(string $xml): ?array
    {
        $empresas = $this->reglasReceptor();
        if (! $empresas) {
            return null;   // sin configuración => delega todo a Venvers
        }

        $rfc = $this->receptorRfc($xml);
        if ($rfc === '' || ! isset($empresas[$rfc])) {
            $msg = $rfc === ''
                ? 'El CFDI no tiene RFC receptor.'
                : "El RFC receptor {$rfc} no está autorizado para esta empresa.";
            return $this->noValidado($msg, 'RFC_RECEPTOR', 'RFC receptor autorizado');
        }

        $reglas = $empresas[$rfc];

        // CP (DomicilioFiscalReceptor) — solo si la empresa lo tiene definido.
        if (! empty($reglas['cp'])) {
            $cp = $this->receptorAttr($xml, 'DomicilioFiscalReceptor');
            if ($cp !== (string) $reglas['cp']) {
                $msg = $cp === ''
                    ? 'El CFDI no trae domicilio fiscal del receptor.'
                    : "El domicilio fiscal del receptor (CP {$cp}) no corresponde a la empresa (esperado {$reglas['cp']}).";
                return $this->noValidado($msg, 'CP_RECEPTOR', 'Domicilio fiscal del receptor');
            }
        }

        // Régimen fiscal del receptor — solo si la empresa lo tiene definido.
        if (! empty($reglas['regimen'])) {
            $reg = $this->receptorAttr($xml, 'RegimenFiscalReceptor');
            if ($reg !== (string) $reglas['regimen']) {
                $msg = $reg === ''
                    ? 'El CFDI no trae régimen fiscal del receptor.'
                    : "El régimen fiscal del receptor ({$reg}) no corresponde a la empresa (esperado {$reglas['regimen']}).";
                return $this->noValidado($msg, 'REGIMEN_RECEPTOR', 'Régimen fiscal del receptor');
            }
        }

        return null;
    }

    /** Receptor rules keyed by uppercased RFC: [RFC => ['cp','regimen','razon']]. */
    private function reglasReceptor(): array
    {
        $out = [];
        foreach ((array) config('receptores.empresas', []) as $rfc => $r) {
            $key = strtoupper(trim((string) $rfc));
            if ($key === '') {
                continue;
            }
            $out[$key] = [
                'cp'      => $r['cp'] ?? null,
                'regimen' => $r['regimen'] ?? null,
                'razon'   => $r['razon'] ?? null,
            ];
        }
        // RFCs extra (env) — solo por RFC, sin CP/régimen.
        foreach ((array) config('receptores.permitidos_extra', []) as $rfc) {
            $key = strtoupper(trim((string) $rfc));
            if ($key !== '' && ! isset($out[$key])) {
                $out[$key] = ['cp' => null, 'regimen' => null, 'razon' => null];
            }
        }
        return $out;
    }

    /** Extract the Receptor RFC from a CFDI (uppercased), or '' if absent. */
    private function receptorRfc(string $xml): string
    {
        return strtoupper($this->receptorAttr($xml, 'Rfc'));
    }

    /** Extract an attribute from the CFDI <Receptor> node (trimmed), or '' if absent. */
    private function receptorAttr(string $xml, string $attr): string
    {
        // Namespace-agnostic, any attribute order; [^>]*? stays inside the Receptor tag.
        $re = '/<\w*:?Receptor\b[^>]*?\b' . preg_quote($attr, '/') . '\s*=\s*"([^"]+)"/i';
        return preg_match($re, $xml, $m) ? trim($m[1]) : '';
    }

    /**
     * Normalized "Factura inválida" (no_validado) result the front end already
     * renders cleanly: a red chip + the reason in the detail modal, with a
     * failed-check row. Used for a definitive rejection that won't fix on retry.
     */
    private function noValidado(string $msg, string $codigo = 'VALIDACION', string $validacion = 'Validación'): array
    {
        return [
            'ok'        => true,
            'esValido'  => false,
            'status'    => 'no_validado',
            'duplicado' => false,
            'mensaje'      => $msg,
            'mensaje_full' => $msg,
            'checks'    => [[
                'validacion'  => $validacion,
                'codigo'      => $codigo,
                'estado'      => 'fail',
                'explicacion' => $msg,
            ]],
            'fallidas'  => [$codigo],
        ];
    }

    /** Decode a (possibly data-URI) base64 string to raw bytes. */
    private function decodeDataUri(string $b64): string
    {
        if ($b64 === '') {
            return '';
        }
        if (str_contains($b64, ',')) {
            $b64 = substr($b64, strpos($b64, ',') + 1);
        }
        return (string) base64_decode($b64, true);
    }

    /** Decode a (possibly data-URI) base64 string to raw XML text. */
    private function decodeXml(string $b64): string
    {
        if ($b64 === '') {
            return '';
        }
        if (str_contains($b64, ',')) {
            $b64 = substr($b64, strpos($b64, ',') + 1);
        }
        // return (string) base64_decode($b64, true);
        return preg_replace('/^\xEF\xBB\xBF/', '', (string) base64_decode($b64, true));
    }

    /** Phase 5 — render the review-preview PDF (detalle for comprobación, summary for anticipo). */
    public function previewPdf(Request $request)
    {
        // Read full input (NOT validate(), which returns only ruled keys).
        $sol   = (array) $request->input('solicitante', []);
        $viaje = (array) $request->input('viaje', []);
        $flujo = $request->input('flujo', 'comprobacion');

        if ($flujo === 'anticipo') {
            $desglose = (array) $request->input('desglose', []);
            // Preview reflects what will be sent: compute the monto from the desglose.
            $viaje['monto_anticipo'] = self::sumaDesglose($desglose) ?: (float) ($viaje['monto_anticipo'] ?? 0);
            return Pdf::loadView('pdf.anticipo', $this->buildAnticipoPdfData($sol, $viaje, $desglose))
                ->setPaper('letter')->stream('anticipo.pdf');
        }

        $data = $this->buildPdfData($sol, $viaje, $this->aplicarIsrResico((array) $request->input('gastos', [])));
        return Pdf::loadView('pdf.detalle', $data)->setPaper('letter')->stream('detalle-gastos.pdf');
    }

    /** Phase 5 — persist the comprobación/anticipo, build the Smartker payload, stub the send. */
    public function enviar(Request $request): JsonResponse
    {
        $request->validate([
            'terminos' => ['accepted'],
            'flujo'    => ['required', 'in:comprobacion,anticipo'],
            'solicitante.numero_empleado' => ['required', 'string'],
        ], [], ['terminos' => 'aceptación de términos']);

        $flujo    = $request->input('flujo');
        $sol      = (array) $request->input('solicitante', []);
        $viaje    = (array) $request->input('viaje', []);
        $gastos   = (array) $request->input('gastos', []);
        $desglose = (array) $request->input('desglose', []);

        if ($flujo === 'comprobacion' && count($gastos) < 1) {
            return response()->json(['message' => 'Agrega al menos un gasto para comprobar.'], 422);
        }

        // Anticipo: the amount is the sum of the desglose (alimentos + pasajes +
        // peajes + each "otros" line). Computed server-side; never trust the client total.
        if ($flujo === 'anticipo') {
            $montoAnticipo = self::sumaDesglose($desglose);
            if (! ($montoAnticipo > 0)) {
                return response()->json(['message' => 'Captura al menos un monto en el desglose del anticipo.'], 422);
            }
            $viaje['monto_anticipo'] = $montoAnticipo;
            // Folio generated when the anticipo is registered; the comprobación later references it.
            $viaje['folio_anticipo'] = 'ANT-' . strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 10));
        }

        $resultados = DB::transaction(function () use ($flujo, $sol, $viaje, $gastos, $desglose) {
            if ($flujo === 'anticipo') {
                return [$this->procesarComprobacion('anticipo', $sol, $viaje, [], $desglose)];
            }

            // Comprobación: one document (PDF + póliza + submission) per selected card.
            $grupos = [];
            foreach ($gastos as $g) {
                $key = trim((string) ($g['tarjeta_numero'] ?? '')) ?: 'sin-tarjeta';
                $grupos[$key][] = $g;
            }

            $out = [];
            foreach ($grupos as $grupo) {
                $out[] = $this->procesarComprobacion('comprobacion', $sol, $viaje, $grupo);
            }

            return $out;
        });

        // Aggregate across the one-or-more comprobaciones created.
        $comps     = array_map(fn($r) => $r['comprobacion'], $resultados);
        $first     = $resultados[0];
        $allSent   = count(array_filter($resultados, fn($r) => $r['sent'])) === count($resultados);
        $anyLive   = (bool) array_filter($resultados, fn($r) => $r['live']);
        $fileCount = array_sum(array_map(fn($r) => (int) $r['payloadRecord']->file_count, $resultados));

        $lista = array_map(fn($r) => [
            'folio'      => $r['comprobacion']->folio(),
            'tarjeta'    => trim((string) ($r['comprobacion']->tarjeta_nombre ?? '')
                . (($r['comprobacion']->tarjeta_numero ?? '') ? ' · ' . $r['comprobacion']->tarjeta_numero : '')) ?: 'Sin tarjeta',
            'total'      => (float) $r['comprobacion']->monto_comprobacion,
            'sent'       => $r['sent'],
            'file_count' => (int) $r['payloadRecord']->file_count,
            'payload_id' => $r['payloadRecord']->id,
        ], $resultados);

        return response()->json([
            'ok'              => true,
            'multiple'        => count($resultados) > 1,
            'count'           => count($resultados),
            'live'            => $anyLive,
            'sent'            => $allSent,
            'http_status'     => $first['httpStatus'],
            'comprobacion_id' => $first['comprobacion']->id,
            'folio'           => count($resultados) > 1
                ? count($resultados) . ' comprobaciones'
                : $first['comprobacion']->folio(),
            'payload_id'      => $first['payloadRecord']->id,
            'file_count'      => $fileCount,
            'tipo_solicitud'  => $flujo,
            'folio_anticipo'  => $flujo === 'anticipo' ? $first['comprobacion']->folio_anticipo : null,
            'resumen'         => [
                'con_factura' => array_sum(array_map(fn($c) => (float) $c->total_con_factura, $comps)),
                'sin_factura' => array_sum(array_map(fn($c) => (float) $c->total_sin_factura, $comps)),
                'iva'         => array_sum(array_map(fn($c) => (float) $c->iva_total, $comps)),
                'total'       => array_sum(array_map(fn($c) => (float) $c->monto_comprobacion, $comps)),
                'anticipo'    => (float) $first['comprobacion']->monto_anticipo,
            ],
            'comprobaciones'  => $lista,
            'message'         => (count($resultados) > 1 ? count($resultados) . ' comprobaciones generadas (una por tarjeta). ' : '')
                . ($anyLive
                    ? ($allSent ? 'Enviadas a Smartker.' : 'Guardadas; algún envío a Smartker no fue exitoso. Revisa el log del payload.')
                    : 'Guardadas. Payload construido (envío deshabilitado: SMARTKER_LIVE=false).'),
        ]);
    }

    /** Sum of the anticipo desglose: alimentos + pasajes + peajes + each "otros" line. */
    private static function sumaDesglose(array $d): float
    {
        $total = (float) ($d['alimentos'] ?? 0) + (float) ($d['pasajes'] ?? 0) + (float) ($d['peajes'] ?? 0);
        foreach ((array) ($d['otros'] ?? []) as $o) {
            $total += (float) ($o['monto'] ?? 0);
        }
        return round($total, 2);
    }

    /**
     * Persist a base64 data-URI (e.g. "data:text/xml;base64,...") to local storage.
     * Returns the stored relative path, or null when there's nothing to save.
     */
    private function saveDataUri(?string $dataUri, string $dir, string $name): ?string
    {
        if (! $dataUri || ! str_starts_with($dataUri, 'data:')) {
            return null;
        }

        $comma = strpos($dataUri, ',');
        if ($comma === false) {
            return null;
        }

        $meta    = substr($dataUri, 5, $comma - 5);        // e.g. "text/xml;base64"
        $payload = substr($dataUri, $comma + 1);
        $bytes   = str_contains($meta, 'base64')
            ? base64_decode($payload, true)
            : rawurldecode($payload);

        if ($bytes === false || $bytes === '') {
            return null;
        }

        // Safe filename; keep its extension or infer one from the mime type.
        $base = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($name, PATHINFO_BASENAME) ?: 'archivo');
        if (! pathinfo($base, PATHINFO_EXTENSION)) {
            $base .= '.' . (str_contains($meta, 'pdf') ? 'pdf' : (str_contains($meta, 'xml') ? 'xml' : 'bin'));
        }

        $path = trim($dir, '/') . '/' . substr(md5(uniqid('', true)), 0, 8) . '_' . $base;
        Storage::disk('local')->put($path, $bytes);

        return $path;
    }

    /** Creates one Comprobación from a set of gastos (one card): persists, builds its PDF + Smartker submission. */
    private function procesarComprobacion(string $flujo, array $sol, array $viaje, array $gastos, array $desglose = []): array
    {
        // RESICO: registrar la retención ISR 1.25% antes de persistir y de armar
        // la póliza/PDF, para que todo (modelo, totales y Smartker) quede igual.
        $gastos = $this->aplicarIsrResico($gastos);

        // Resolve the employee (by número) for the email + autorizador, from our DB
        // (trusted) rather than the client-submitted solicitante payload.
        $empleado = Empleado::where('numero_empleado', $sol['numero_empleado'] ?? '')->first();
        $correoEmpleado    = $empleado?->correo ?: ($sol['correo'] ?? null);
        $autorizadorCorreo = $empleado?->autorizador_correo ?: ($sol['autorizador_correo'] ?? null);

        // "Creado por": correo de la cuenta Firebase que captura (la sesión ya pasó
        // por EnsureFirebaseSession, así que siempre está disponible).
        $correoCreador = session('firebase_user.email');

        // Match the autorizador against Smartker's user directory -> Smartker user id.
        $autorizadorId = \App\Services\SmartkerUsers::idByEmail($autorizadorCorreo);
        if ($autorizadorCorreo && $autorizadorId === null) {
            Log::warning('Autorizador sin coincidencia en Smartker; se usa el valor por defecto', [
                'autorizador_correo' => $autorizadorCorreo,
                'numero_empleado'    => $sol['numero_empleado'] ?? null,
            ]);
        }
        $autorizadorArg = $autorizadorId !== null ? (string) $autorizadorId : null;

        // Anticipo desglose table (Smartker 79): one row per line — the three fixed
        // buckets (no file) + each "otros" line (concepto, monto, and its attached
        // file in the Archivo column). The "otros" file travels inside the table cell
        // now, not as a top-level attachment. We still persist each file to storage
        // (DB keeps the path, not the bytes).
        $desgloseRows = [];
        if ($flujo === 'anticipo') {
            foreach (['alimentos' => 'Alimentos', 'pasajes' => 'Pasajes', 'peajes' => 'Peajes'] as $k => $lbl) {
                $m = (float) ($desglose[$k] ?? 0);
                if ($m > 0) {
                    $desgloseRows[] = ['concepto' => $lbl, 'total' => $m, 'file' => null, 'fileName' => null];
                }
            }
            foreach (array_keys($desglose['otros'] ?? []) as $i) {
                $o = $desglose['otros'][$i];
                $m = (float) ($o['monto'] ?? 0);
                if ($m <= 0) continue;

                $uri    = $o['archivo'] ?? null;
                $isData = is_string($uri) && str_starts_with($uri, 'data:');
                $name   = $o['archivo_nombre'] ?? ('otros-' . ($i + 1));

                $desgloseRows[] = [
                    'concepto' => trim((string) ($o['descripcion'] ?? '')) ?: 'Otros',
                    'total'    => $m,
                    'file'     => $isData ? $uri : null,          // base64 for the Archivo cell
                    'fileName' => $isData ? $name : null,
                ];

                // Strip the base64 out of the stored desglose: keep only the saved path.
                // Mutate by index (not a by-ref loop over a "?? []" temporary, which would
                // silently fail to write back) so the comprobaciones.desglose JSON never
                // carries the file bytes — otherwise the INSERT exceeds MySQL's
                // max_allowed_packet and the connection drops ("server has gone away").
                if ($isData) {
                    $desglose['otros'][$i]['archivo'] = $this->saveDataUri($uri, 'anticipos/otros', $name);
                }
            }
        }

        // Server-side totals (comprobación only; never trust the client).
        $totCf = $totSf = $iva = 0.0;
        if ($flujo === 'comprobacion') {
            foreach ($gastos as $g) {
                $total = (float) ($g['total'] ?? 0);
                if (($g['tipo'] ?? 'sf') === 'cf') {
                    $totCf += $total;
                    // Parsed CFDI IVA (iva_trasladado) when present; else 16%-derived.
                    $iva   += (float) ($g['iva_trasladado'] ?? round($total - $total / 1.16, 2));
                } else {
                    $totSf += $total;
                }
            }
        }

        // Card for this document: the group's card (comprobación) or the viaje form (anticipo).
        $cardNombre = $flujo === 'comprobacion' ? ($gastos[0]['tarjeta_nombre'] ?? null) : ($viaje['tarjeta_nombre'] ?? null);
        $cardNumero = $flujo === 'comprobacion' ? ($gastos[0]['tarjeta_numero'] ?? null) : ($viaje['tarjeta_numero'] ?? null);

        $comprobacion = Comprobacion::create([
            'tipo_solicitud'     => $flujo,
            'numero_empleado'    => $sol['numero_empleado'] ?? '',
            'nombre_empleado'    => $sol['nombre_completo'] ?? '',
            'correo_usuario_carga' => $correoEmpleado,   // legacy name: guarda el correo del EMPLEADO ("Propietario")
            'correo_creador'     => $correoCreador,       // correo Firebase del capturista ("Creado por")
            'rfc'                => $sol['rfc'] ?? null,
            'departamento'       => $sol['departamento'] ?? null,
            'gerencia'           => $sol['gerencia'] ?? null,
            'direccion'          => $sol['direccion'] ?? null,
            'centro_costos'      => ($viaje['centro_costos'] ?? '') ?: ($sol['centro_costos'] ?? null),
            'clabe'              => null,   // CLABE removed from the UI; sent empty to Smartker.
            'banco'              => ($viaje['banco'] ?? '') ?: ($sol['banco'] ?? null),
            'sucursal_cedis'     => ($viaje['sucursal'] ?? '') ?: ($sol['sucursal_cedis'] ?? null),
            'fecha_salida'       => $viaje['fecha_gasto_1'] ?? null,
            'fecha_regreso'      => $viaje['fecha_gasto_2'] ?? null,
            'dias'               => (int) ($viaje['dias'] ?? 0),
            'noches'             => (int) ($viaje['noches'] ?? 0),
            'folio_anticipo'     => $viaje['folio_anticipo'] ?? null,
            'monto_anticipo'     => (float) ($viaje['monto_anticipo'] ?? 0),
            'observaciones'      => $viaje['observaciones'] ?? null,
            'tipo_gasto'         => ($viaje['tipo_gasto'] ?? '') ?: 'Viaje',
            'justificacion'      => $viaje['observaciones'] ?? null,
            'tarjeta_nombre'     => $cardNombre,
            'tarjeta_numero'     => $cardNumero,
            // Anticipo hides moneda/referencia (defaults); comprobación captures them.
            'moneda'             => $flujo === 'anticipo' ? 'MXN' : (($viaje['moneda'] ?? '') ?: 'MXN'),
            'referencia'         => $flujo === 'anticipo' ? null : ($viaje['referencia'] ?? null),
            'fecha_dispersacion' => $viaje['fecha_dispersacion'] ?? null,
            'desglose'           => $flujo === 'anticipo' ? $desglose : null,
            'total_con_factura'  => $totCf,
            'total_sin_factura'  => $totSf,
            'iva_total'          => $iva,
            'monto_comprobacion' => $totCf + $totSf,
            'estatus'            => 'capturada',
        ]);

        $endpointName = $flujo === 'comprobacion' ? 'complemento' : 'anticipo';

        if ($flujo === 'comprobacion') {
            $filesByGastoId = [];
            $dir = 'comprobaciones/' . $comprobacion->id;

            foreach ($gastos as $g) {
                // Fase 2: los no registrables (TipoComprobante ≠ I/E) se excluyen del
                // envío ya en el front; aquí se omiten por si llegaran de todos modos.
                if (! empty($g['noRegistrable'])) {
                    continue;
                }
                $tipo  = ($g['tipo'] ?? 'sf') === 'cf' ? 'cf' : 'sf';
                $total = (float) ($g['total'] ?? 0);
                $gImporte = $tipo === 'cf' ? round($total / 1.16, 2) : $total;
                // Parsed CFDI IVA (iva_trasladado) when present; else 16%-derived. Matches the UI.
                $gIva     = $tipo === 'cf' ? (float) ($g['iva_trasladado'] ?? round($total - $gImporte, 2)) : 0.0;

                $xmlPath = $this->saveDataUri($g['xmlB64'] ?? null, $dir, ($g['xmlName'] ?? 'factura') . '');
                $pdfPath = $this->saveDataUri($g['pdfB64'] ?? null, $dir, ($g['pdfName'] ?? 'factura') . '');

                $gasto = $comprobacion->gastos()->create([
                    'tipo'          => $tipo,
                    'fecha'         => $g['fecha'] ?? null,
                    'categoria'     => $g['cat'] ?? null,
                    'centro_costos' => $g['centro_costos'] ?? null,
                    'compania'      => $g['co'] ?? null,
                    'rfc'           => $g['rfc'] ?? null,
                    'uuid'          => $g['uuid'] ?? null,
                    'importe'       => $gImporte,
                    'iva'           => $gIva,
                    'isr_retenido'  => (float) ($g['isr_retenido'] ?? 0),
                    'total'         => $total,
                    'justificacion' => $this->justificacionConAdvertencias($g),
                    'xml_filename'  => $g['xmlName'] ?? null,
                    'xml_path'      => $xmlPath,
                    'pdf_filename'  => $g['pdfName'] ?? null,
                    'pdf_path'      => $pdfPath,
                    'productos'     => $this->sanitizeProductos($g['productos'] ?? []),
                ]);

                $filesByGastoId[$gasto->id] = [
                    'xml' => $g['xmlB64'] ?? null,
                    'pdf' => $g['pdfB64'] ?? null,
                ];
            }

            // Principal file = the generated Lyncott "COMPROBACION GASTOS" PDF (this card only).
            $pdfData  = $this->buildPdfData($sol, $viaje, $gastos, [
                'folio'      => $comprobacion->folio(),
                'poliza_num' => 'D ' . str_pad((string) $comprobacion->id, 4, '0', STR_PAD_LEFT),
            ]);
            $pdfBytes = Pdf::loadView('pdf.detalle', $pdfData)->setPaper('letter')->output();
            $principal = [
                'fileName'  => 'comprobacion-' . $comprobacion->folio() . '.pdf',
                'extension' => '.pdf',
                'base64'    => 'data:application/pdf;base64,' . base64_encode($pdfBytes),
            ];

            $productosJson = $this->productosPayload($gastos);

            $built = SmartkerPayloadBuilder::build($comprobacion, 'comprobacion', $comprobacion->gastos, $filesByGastoId, $principal, [], $autorizadorArg, [], $productosJson);
        } else {
            $pdfData  = $this->buildAnticipoPdfData($sol, $viaje, $desglose);
            $pdfBytes = Pdf::loadView('pdf.anticipo', $pdfData)->setPaper('letter')->output();
            $principal = [
                'fileName'  => 'anticipo-' . $comprobacion->folio() . '.pdf',
                'extension' => '.pdf',
                'base64'    => 'data:application/pdf;base64,' . base64_encode($pdfBytes),
            ];

            $built = SmartkerPayloadBuilder::build($comprobacion, 'anticipo', [], [], $principal, [], $autorizadorArg, $desgloseRows);
        }

        $sanitized  = SmartkerPayloadBuilder::sanitize($built['payload']);
        $live       = (bool) config('smartker.live');
        $sent       = false;
        $response   = null;
        $httpStatus = null;

        Log::debug("Smartker {$endpointName} (" . ($live ? 'LIVE' : 'STUB') . ')', ['payload' => $sanitized]);

        if ($live) {
            try {
                $res        = SmartkerClient::send($built['payload'], $flujo);
                $httpStatus = $res['status'];
                $response   = $res['body'];
                $sent       = $httpStatus >= 200 && $httpStatus < 300;
                Log::info('Smartker response', [
                    'comprobacion' => $comprobacion->id,
                    'url'          => $res['url'],
                    'status'       => $httpStatus,
                    'body'         => $response,
                ]);
            } catch (\Throwable $e) {
                $response = 'ERROR: ' . $e->getMessage();
                Log::error('Smartker send failed', ['comprobacion' => $comprobacion->id, 'error' => $e->getMessage()]);
            }
        }

        $payloadRecord = $comprobacion->payloads()->create([
            'endpoint'    => $endpointName,
            'live'        => $live,
            'sent'        => $sent,
            'http_status' => $httpStatus,
            'file_count'  => $built['file_count'],
            'attributes'  => $sanitized,
            'response'    => $response,
        ]);

        $comprobacion->update(['estatus' => $sent ? 'enviada' : ($live ? 'error_envio' : 'capturada')]);

        return compact('comprobacion', 'payloadRecord', 'live', 'sent', 'httpStatus');
    }

    /**
     * Build the ERP-style comprobación document: Relación de Facturas + Póliza Contable.
     * $opts: ['folio' => ..., 'poliza_num' => ...] (optional).
     */
    private function buildPdfData(array $sol, array $viaje, array $gastos, array $opts = []): array
    {
        // Embed the Lyncott logo (red, original) as base64 so DomPDF can render it.
        $logoPath = public_path('img/logo.png');
        $logo = file_exists($logoPath)
            ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath))
            : null;

        $p = \App\Services\PolizaBuilder::build($gastos);

        // "Comprobado por" / Referencia: the card when there's a single one, else the employee.
        $cards = array_values(array_unique(array_filter(array_map(
            fn($g) => trim((string) ($g['tarjeta_nombre'] ?? '')),
            $gastos,
        ))));
        $comprobadoPor = count($cards) === 1 ? $cards[0] : ($sol['nombre_completo'] ?? '—');

        $moneda = match (strtoupper((string) ($viaje['moneda'] ?? 'MXN'))) {
            'USD' => 'DOLARES',
            'EUR' => 'EUROS',
            default => 'PESOS',
        };

        return [
            'logo'  => $logo,
            'money' => fn($n) => number_format((float) $n, 2),
            'meta'  => [
                'empresa'        => 'LYNCOTT ALIMENTARIA S.A.P.I. DE C.V.',
                'titulo'         => 'COMPROBACION GASTOS',
                'sucursal'       => ($viaje['sucursal'] ?? '') ?: 'Planta - Corporativo',
                'documento'      => $opts['folio'] ?? 'BORRADOR',
                'fecha'          => Carbon::now('America/Mexico_City')->format('d-m-Y'),
                'moneda'         => $moneda,
                'referencia'     => $comprobadoPor,
                'fecha_pago'     => '',
                'comprobado_por' => $comprobadoPor,
                'poliza_num'     => $opts['poliza_num'] ?? '—',
                'empleado'       => $sol['nombre_completo'] ?? '—',
                'numero'         => $sol['numero_empleado'] ?? '—',
                'tipo_gasto'     => $viaje['tipo_gasto'] ?? '',
            ],
            'relacion'       => $p['relacion'],
            'importe_total'  => $p['importe_total'],
            'iva_tras_total' => $p['iva_tras_total'],
            'iva_ret_total'  => $p['iva_ret_total'],
            'isr_ret_total'  => $p['isr_ret_total'],
            'poliza'         => $p['poliza'],
            'sumas'          => $p['sumas'],
        ];
    }

    /** Data for the anticipo summary PDF (incl. the desglose breakdown). */
    private function buildAnticipoPdfData(array $sol, array $viaje, array $desglose = []): array
    {
        $logoPath = public_path('img/logo.png');
        $logo = file_exists($logoPath)
            ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath))
            : null;

        // Desglose lines for the PDF table: the 3 fixed buckets + each "otros" line.
        $lineas = [];
        foreach (['alimentos' => 'Alimentos', 'pasajes' => 'Pasajes', 'peajes' => 'Peajes'] as $k => $lbl) {
            $monto = (float) ($desglose[$k] ?? 0);
            if ($monto > 0) $lineas[] = ['concepto' => $lbl, 'monto' => $monto];
        }
        foreach ((array) ($desglose['otros'] ?? []) as $o) {
            $monto = (float) ($o['monto'] ?? 0);
            if ($monto > 0) {
                $desc = trim((string) ($o['descripcion'] ?? ''));
                $lineas[] = ['concepto' => 'Otros' . ($desc !== '' ? ' — ' . $desc : ''), 'monto' => $monto];
            }
        }

        return [
            'logo' => $logo,
            'money' => fn($n) => number_format((float) $n, 2),
            'lineas' => $lineas,
            'm' => [
                'nombre'        => $sol['nombre_completo'] ?? '—',
                'numero'        => $sol['numero_empleado'] ?? '—',
                'departamento'  => $sol['departamento'] ?? '',
                'periodo'       => $this->periodo($viaje),
                'tipo_gasto'    => $viaje['tipo_gasto'] ?? '',
                'centro_costos' => $viaje['centro_costos'] ?? '',
                'destino'       => $viaje['sucursal'] ?? '',
                'fecha_disp'    => $viaje['fecha_dispersacion'] ?? '',
                'tarjeta'       => trim((string) ($viaje['tarjeta_nombre'] ?? '') . (($viaje['tarjeta_numero'] ?? '') ? ' · ' . $viaje['tarjeta_numero'] : '')),
                'observaciones' => $viaje['observaciones'] ?? '',
                'monto'         => '$' . number_format((float) ($viaje['monto_anticipo'] ?? 0), 2),
                'fecha'         => Carbon::now('America/Mexico_City')->translatedFormat('d/M/Y'),
            ],
        ];
    }

    /** "fecha1 → fecha2 (N días, M noches)" from the viaje range. */
    private function periodo(array $viaje): string
    {
        $p = ($viaje['fecha_gasto_1'] ?? '—') . ' → ' . ($viaje['fecha_gasto_2'] ?? '—');
        if (! empty($viaje['dias'])) {
            $p .= '  (' . $viaje['dias'] . ' días, ' . ($viaje['noches'] ?? 0) . ' noches)';
        }
        return $p;
    }

    private function centrosCosto(): array
    {
        return [
            'TI-001'  => 'TI-001 — Tecnologías de la Información',
            'COM-014' => 'COM-014 — Comercial',
            'OPS-007' => 'OPS-007 — Operaciones',
            'ABA-022' => 'ABA-022 — Abastecimiento',
            'LOG-003' => 'LOG-003 — Logística',
            'GEN-000' => 'GEN-000 — General',
        ];
    }

    /** Catálogo "Tipo de Gasto" (lista). */
    private function tiposGasto(string $flujo = 'comprobacion'): array
    {
        // Anticipo (solicitud) only offers Gastos de viaje; comprobación adds AMEX + Fondo Fijo.
        if ($flujo === 'anticipo') {
            return ['Gastos de viaje'];
        }

        return ['Gastos de viaje (Comprobación)', 'AMEX (Comprobación)', 'Fondo Fijo (Reembolso)'];
    }
}
