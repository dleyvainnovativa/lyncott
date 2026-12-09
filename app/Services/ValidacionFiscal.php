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

        // ---- RecepcionFiscal: the response carries a `recepcion` block. ----
        if (isset($data['recepcion']) && is_array($data['recepcion'])) {
            return self::normalizeRecepcion($data);
        }

        // ---- ValidacionFiscal (boolean-field shape, no matrizValidaciones). ----
        if ((isset($data['estructuraValida']) || isset($data['selloValido'])) && empty($data['matrizValidaciones'])) {
            return self::normalizeValidacion($data);
        }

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

    /**
     * ValidacionFiscal response (boolean-field shape): no matrizValidaciones and
     * no esValido flag — validity is derived from estructuraValida / selloValido /
     * satEnLinea.rechazaria / listasNegrasEnLinea.bloquea. A missing field is not a
     * failure (e.g. SAT "no_consultado" leaves vigencia pending, not rejected).
     */
    private static function normalizeValidacion(array $data): array
    {
        $sat      = (array) ($data['satEnLinea'] ?? []);
        $negra    = (array) ($data['listasNegrasEnLinea'] ?? []);
        $vigencia = strtolower((string) ($sat['vigencia'] ?? ''));

        $satRechaza   = ($sat['rechazaria'] ?? false) === true
            || in_array($vigencia, ['cancelado', 'no_vigente', 'no vigente'], true);
        $negraBloquea = ($negra['bloquea'] ?? false) === true;

        // Fail only on explicit negatives.
        $fallidas = [];
        if (($data['estructuraValida'] ?? null) === false) $fallidas[] = 'Estructura inválida';
        if (($data['selloValido'] ?? null) === false)      $fallidas[] = 'Sello inválido';
        if ($satRechaza)   $fallidas[] = 'Cancelado o no vigente en el SAT';
        if ($negraBloquea) $fallidas[] = 'Emisor en listas 69 / 69-B';

        $esValido = count($fallidas) === 0;

        return [
            'ok'           => true,
            'esValido'     => $esValido,
            'status'       => $esValido ? 'valido' : 'invalido',
            'duplicado'    => false,
            'mensaje'      => $esValido ? '' : implode(' · ', $fallidas),
            'mensaje_full' => self::cleanMensaje((string) ($data['autenticidad'] ?? '')) ?: implode(' · ', $fallidas),
            'receptor'     => $data['rfcReceptor'] ?? '',
            'version'      => $data['version'] ?? '',
            'fallidas'     => $fallidas,
            'checks'       => self::validacionChecks($data, $sat, $negra),
        ];
    }

    /** Detail-modal rows for the ValidacionFiscal boolean shape. */
    private static function validacionChecks(array $data, array $sat, array $negra): array
    {
        $vigencia = strtolower((string) ($sat['vigencia'] ?? ''));

        $rows = [
            ['Estructura XML',      $data['estructuraValida'] ?? null],
            ['Sello presente',      $data['selloPresente'] ?? null],
            ['Sello / certificado', $data['selloValido'] ?? null],
            ['Vigencia SAT', ($vigencia === '' || $vigencia === 'no_consultado')
                ? null
                : ($vigencia === 'vigente' && ($sat['rechazaria'] ?? false) !== true)],
            ['Listas negras SAT', isset($negra['bloquea']) ? ! $negra['bloquea'] : null],
        ];

        $checks = [];
        foreach ($rows as [$name, $val]) {
            $checks[] = [
                'validacion'  => $name,
                'resultado'   => $val === true ? 1 : ($val === false ? 0 : -1),
                'estado'      => $val === true ? 'ok' : ($val === false ? 'fail' : 'na'),
                'codigo'      => '',
                'explicacion' => '',
                'mensaje'     => '',
            ];
        }

        // Autenticidad breakdown (Sello OK · Timbre OK · XSD OK …) as an info row.
        if (! empty($data['autenticidad'])) {
            $checks[] = [
                'validacion'  => 'Autenticidad',
                'resultado'   => 1,
                'estado'      => 'ok',
                'codigo'      => '',
                'explicacion' => self::cleanMensaje((string) $data['autenticidad']),
                'mensaje'     => '',
            ];
        }

        return $checks;
    }

    /**
     * RecepcionFiscal response: the CFDI is validated AND filed into the bóveda.
     * `data.recepcion.estatus` is recibida | duplicada | rechazada, with a `codigo`
     * + `motivo` when it doesn't pass. Mapped to the same UI contract:
     *   recibida / duplicada -> 'valido' (duplicada flags duplicado=true)
     *   rechazada            -> 'invalido' (message from codigo/motivo)
     */
    private static function normalizeRecepcion(array $data): array
    {
        $rec     = $data['recepcion'] ?? [];
        $estatus = strtolower(trim((string) ($rec['estatus'] ?? '')));
        $codigo  = trim((string) ($rec['codigo'] ?? ''));
        $motivo  = self::cleanMensaje((string) ($rec['motivo'] ?? ''));
        $recMap  = (array) config('validaciones.recepcion_codigos', []);

        $duplicado = $estatus === 'duplicada';
        $esValido  = in_array($estatus, ['recibida', 'duplicada'], true);
        $status    = $esValido ? 'valido' : 'invalido';

        // Short display message for the cell.
        if ($duplicado) {
            $display = 'Factura repetida';
        } elseif (! $esValido) {
            $display = ($recMap[$codigo] ?? null) ?: ($motivo ?: 'Factura rechazada');
        } else {
            $display = '';   // recibida y limpia
        }

        $full = trim($motivo . ($codigo !== '' ? " ({$codigo})" : ''));

        return [
            'ok'           => true,
            'esValido'     => $esValido,
            'status'       => $status,
            'duplicado'    => $duplicado,
            'estatus'      => $estatus,
            'codigo'       => $codigo,
            'mensaje'      => $display,
            'mensaje_full' => $full !== '' ? $full : $display,
            'receptor'     => $data['rfcReceptor'] ?? ($data['receptor'] ?? ''),
            'version'      => $data['version'] ?? '',
            'fallidas'     => [],
            'checks'       => self::recepcionChecks($data, $rec),
        ];
    }

    /** Build the detail-modal rows from RecepcionFiscal's validation booleans. */
    private static function recepcionChecks(array $data, array $rec): array
    {
        $vigencia = strtolower((string) ($data['satEnLinea']['vigencia'] ?? ''));
        $auten    = strtolower((string) ($data['autenticidad'] ?? ''));

        $rows = [
            ['Estructura XML',        $data['estructuraValida'] ?? null],
            ['Sello / certificado',   $data['selloValido'] ?? null],
            ['Autenticidad (SAT)',    $auten !== '' ? str_contains($auten, 'ok') : null],
            ['Vigencia SAT',          $vigencia !== '' ? ($vigencia === 'vigente') : null],
            ['Listas negras SAT',     isset($data['listasNegrasEnLinea']['bloquea']) ? ! $data['listasNegrasEnLinea']['bloquea'] : null],
            ['Recibida en bóveda',    $rec['recibida'] ?? null],
            ['PDF recibido',          $rec['pdfRecibido'] ?? null],
        ];

        $checks = [];
        foreach ($rows as [$name, $val]) {
            $checks[] = [
                'validacion'  => $name,
                'resultado'   => $val === true ? 1 : ($val === false ? 0 : -1),
                'estado'      => $val === true ? 'ok' : ($val === false ? 'fail' : 'na'),
                'codigo'      => '',
                'explicacion' => '',
                'mensaje'     => '',
            ];
        }

        // Conciliación is informational (conciliado / pendiente / discrepancia).
        if (! empty($rec['conciliacion'])) {
            $checks[] = [
                'validacion'  => 'Conciliación',
                'resultado'   => -1,
                'estado'      => 'na',
                'codigo'      => (string) $rec['conciliacion'],
                'explicacion' => '',
                'mensaje'     => '',
            ];
        }

        return $checks;
    }

    /** Strip Venvers' <br> markup to a single-line plain string. */
    private static function cleanMensaje(string $m): string
    {
        $m = str_ireplace(['<br>', '<br/>', '<br />'], ' · ', $m);
        return trim(strip_tags($m));
    }
}
