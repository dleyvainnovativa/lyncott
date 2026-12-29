<?php

namespace App\Services;

use App\Models\Comprobacion;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Envío a Smartker con respaldo para re-envío manual.
 *
 * - send(): intenta el envío (si SMARTKER_LIVE), registra SIEMPRE el intento en
 *   smartker_payloads y actualiza el estatus de la comprobación. No lanza: un
 *   fallo de Smartker queda guardado como error_envio, nunca pierde datos.
 * - rebuild(): reconstruye el payload de una comprobación ya guardada a partir
 *   de lo persistido (BD + archivos en disco + PDF principal), sin llamar a
 *   Smartker — así se puede re-enviar aunque Smartker esté caído.
 * - resend(): rebuild() + send().
 */
class SmartkerDispatcher
{
    /** Envía (o simula) y registra el intento. Devuelve [sent, payloadRecord, live, httpStatus]. */
    public static function send(Comprobacion $c, string $flujo, string $endpoint, array $payload, int $fileCount): array
    {
        $sanitized  = SmartkerPayloadBuilder::sanitize($payload);
        $live       = (bool) config('smartker.live');
        $sent       = false;
        $response   = null;
        $httpStatus = null;

        Log::debug("Smartker {$endpoint} (" . ($live ? 'LIVE' : 'STUB') . ')', ['comprobacion' => $c->id, 'payload' => $sanitized]);

        if ($live) {
            try {
                $res        = SmartkerClient::send($payload, $flujo);
                $httpStatus = $res['status'];
                $response   = $res['body'];
                $sent       = $httpStatus >= 200 && $httpStatus < 300;
                Log::info('Smartker response', ['comprobacion' => $c->id, 'url' => $res['url'], 'status' => $httpStatus, 'body' => $response]);
            } catch (\Throwable $e) {
                $response = 'ERROR: ' . $e->getMessage();
                Log::error('Smartker send failed', ['comprobacion' => $c->id, 'error' => $e->getMessage()]);
            }
        }

        $payloadRecord = $c->payloads()->create([
            'endpoint'    => $endpoint,
            'live'        => $live,
            'sent'        => $sent,
            'http_status' => $httpStatus,
            'file_count'  => $fileCount,
            'attributes'  => $sanitized,
            'response'    => $response,
        ]);

        $c->update(['estatus' => $sent ? 'enviada' : ($live ? 'error_envio' : 'capturada')]);

        return compact('sent', 'payloadRecord', 'live', 'httpStatus');
    }

    /** Reconstruye el payload de una comprobación guardada (sin tocar Smartker). */
    public static function rebuild(Comprobacion $c): array
    {
        $flujo = $c->flujo ?: 'comprobacion';
        if ($flujo !== 'comprobacion') {
            // El anticipo requiere reconstruir los archivos del desglose "otros";
            // pendiente hasta que se necesite.
            throw new \RuntimeException('El re-envío solo está implementado para comprobaciones (anticipos: pendiente).');
        }

        $c->loadMissing('gastos');

        $filesByGastoId = [];
        foreach ($c->gastos as $g) {
            $filesByGastoId[$g->id] = [
                'xml' => self::fileDataUri($g->xml_path, 'application/xml'),
                'pdf' => self::fileDataUri($g->pdf_path, 'application/pdf'),
            ];
        }

        $principalB64 = self::fileDataUri($c->principal_path, 'application/pdf');
        if (! $principalB64) {
            throw new \RuntimeException("No se encontró el PDF principal en disco (comprobación {$c->id}); no se puede re-enviar.");
        }
        $principal = [
            'fileName'  => 'comprobacion-' . $c->folio() . '.pdf',
            'extension' => '.pdf',
            'base64'    => $principalB64,
        ];

        $built = SmartkerPayloadBuilder::build(
            $c, 'comprobacion', $c->gastos, $filesByGastoId, $principal, [],
            $c->autorizador_smartker, [], self::productosJson($c->gastos),
        );

        return ['payload' => $built['payload'], 'file_count' => $built['file_count'], 'flujo' => 'comprobacion', 'endpoint' => 'complemento'];
    }

    /** Reconstruye y re-envía. Devuelve lo mismo que send(). */
    public static function resend(Comprobacion $c): array
    {
        $built = self::rebuild($c);
        return self::send($c, $built['flujo'], $built['endpoint'], $built['payload'], $built['file_count']);
    }

    /* ----------------------------------------------------------------- helpers */

    /** Lee un archivo del disco local y lo devuelve como data-URI, o null si no existe. */
    private static function fileDataUri(?string $path, string $mime): ?string
    {
        if (! $path) {
            return null;
        }
        $disk = Storage::disk('local');
        return $disk->exists($path)
            ? 'data:' . $mime . ';base64,' . base64_encode($disk->get($path))
            : null;
    }

    /** JSON plano de productos (campo 89) a partir de lo persistido en los gastos. */
    private static function productosJson(iterable $gastos): string
    {
        $seen = [];
        $out  = [];
        foreach ($gastos as $g) {
            foreach ((array) ($g->productos ?? []) as $p) {
                $raw = preg_replace('/\D/', '', (string) ($p['code'] ?? '')) ?? '';
                if ($raw === '') {
                    continue;
                }
                $code = str_pad(substr($raw, 0, 8), 8, '0', STR_PAD_LEFT);
                if (isset($seen[$code])) {
                    continue;
                }
                $seen[$code] = true;
                $out[] = [
                    'code'        => $code,
                    'concepto'    => trim((string) ($p['concepto'] ?? '')),
                    'division'    => (string) ($p['division'] ?? substr($code, 0, 2)),
                    'grupo'       => (string) ($p['grupo'] ?? substr($code, 2, 2)),
                    'clase'       => (string) ($p['clase'] ?? substr($code, 4, 2)),
                    'clave'       => (string) ($p['clave'] ?? substr($code, 6, 2)),
                    'descripcion' => trim((string) ($p['descripcion'] ?? '')),
                ];
            }
        }

        $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 30000) {
            while ($out && strlen(json_encode($out, JSON_UNESCAPED_UNICODE)) > 30000) {
                array_pop($out);
            }
            $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        }
        return $json;
    }
}
