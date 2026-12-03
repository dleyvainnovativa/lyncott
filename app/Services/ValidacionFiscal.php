<?php

namespace App\Services;

/**
 * Normalizes the Venvers ValidacionFiscal response into a compact shape the
 * front end can render. Two scenarios:
 *
 *   A) Normal response (HTTP 200): overall status (valido/invalido), the
 *      duplicate flag, a short display message derived from the failed checks,
 *      and the per-check matrix joined with the glossary.
 *   B) Service/license error (HTTP 400 with data.errorCode): the whole matriz
 *      comes back -1 — the invoice wasn't actually validated, so the status is
 *      'no_validado' and the message comes from config('validaciones.error_codes').
 */
class ValidacionFiscal
{
    public static function normalize(array $json): array
    {
        $data  = $json['data'] ?? [];
        $glos  = (array) config('validaciones.checks', []);
        $codes = (array) config('validaciones.codigos', []);
        $msgs  = (array) config('validaciones.mensajes', []);
        $errs  = (array) config('validaciones.error_codes', []);

        // ---- Scenario B: service / license error (data.errorCode present). ----
        $errorCode = trim((string) ($data['errorCode'] ?? ''));
        if ($errorCode !== '') {
            $map     = $errs[$errorCode] ?? null;
            $raw     = self::cleanMensaje((string) ($data['mensaje'] ?? ''));
            $mensaje = $map['mensaje'] ?? $raw;   // corto, para la celda
            $valor   = $map['valor'] ?? $raw;     // completo, para tooltip/detalle

            $checks = [];
            foreach ((array) ($data['matrizValidaciones'] ?? []) as $m) {
                $name = (string) ($m['validacion'] ?? '');
                $checks[] = [
                    'validacion'  => $name,
                    'resultado'   => (int) ($m['resultado'] ?? -1),
                    'estado'      => 'na',
                    'codigo'      => $codes[-1]['label'] ?? '',
                    'explicacion' => $glos[$name] ?? '',
                    'mensaje'     => '',
                ];
            }

            return [
                'ok'           => true,
                'esValido'     => false,
                'status'       => 'no_validado',
                'duplicado'    => false,
                'errorCode'    => $errorCode,
                'mensaje'      => $mensaje,
                'mensaje_full' => $valor,
                'receptor'     => $data['receptor'] ?? '',
                'version'      => $data['version'] ?? '',
                'fallidas'     => [],
                'checks'       => $checks,
            ];
        }

        // ---- Scenario A: normal response. ----
        $matriz    = $data['matrizValidaciones'] ?? [];
        $checks    = [];
        $fallidas  = [];
        $duplicado = false;

        foreach ($matriz as $m) {
            $name = (string) ($m['validacion'] ?? '');
            $res  = (int) ($m['resultado'] ?? -1);

            if ($name === 'Comprobante nuevo' && $res === 0) {
                $duplicado = true;
            }
            if ($res === 0 && $name !== 'Comprobante nuevo') {
                $fallidas[] = $name;
            }

            $checks[] = [
                'validacion'  => $name,
                'resultado'   => $res,
                'estado'      => $res === 1 ? 'ok' : ($res === 0 ? 'fail' : 'na'),
                'codigo'      => $codes[$res]['label'] ?? '',
                'explicacion' => $glos[$name] ?? '',
                'mensaje'     => $res === 0 ? ($msgs[$name] ?? '') : '',
            ];
        }

        // A Venvers duplicate ("Comprobante nuevo" = 0) counts as valid: the CFDI
        // is fiscally fine, it was simply registered before. Force the valid status
        // so it clears the "validate before continuing" gate; the UI still flags it.
        $esValido = $duplicado ? true : (bool) ($data['esValido'] ?? false);
        $raw      = self::cleanMensaje((string) ($data['mensaje'] ?? ''));

        // Short display message for the cell: duplicate -> "Factura repetida";
        // otherwise the failed checks' short messages; valid & clean -> "".
        if ($duplicado) {
            $display = $msgs['Comprobante nuevo'] ?? 'Factura repetida';
        } else {
            $display = implode(' · ', array_values(array_filter(array_map(
                fn ($n) => $msgs[$n] ?? $n,
                $fallidas,
            ))));
        }
        if ($display === '' && ! $esValido) {
            $display = $raw;   // fallback to Venvers' own message
        }

        return [
            'ok'           => true,
            'esValido'     => $esValido,
            'status'       => $esValido ? 'valido' : 'invalido',
            'duplicado'    => $duplicado,
            'mensaje'      => $display,
            'mensaje_full' => $raw,
            'receptor'     => $data['receptor'] ?? '',
            'version'      => $data['version'] ?? '',
            'fallidas'     => $fallidas,
            'checks'       => $checks,
        ];
    }

    /** Strip Venvers' <br> markup to a single-line plain string. */
    private static function cleanMensaje(string $m): string
    {
        $m = str_ireplace(['<br>', '<br/>', '<br />'], ' · ', $m);
        return trim(strip_tags($m));
    }
}
