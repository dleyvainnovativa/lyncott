<?php

namespace App\Services;

use App\Models\Comprobacion;

/**
 * Builds the Smartker payload as a single JSON object { attributes, files }.
 *
 * Field ids come from config('smartker.fields.<flujo>'), one map per flow:
 *   - comprobación: numero/nombre/desde/hasta/folio/tipo/observaciones/depto/
 *     centro/clabe/sucursal/banco + the gastos table (fieldId 13) + monto (14).
 *   - anticipo: same identity fields (ids 18-29) + monto, NO table.
 *
 * The map's key order is the emission order. 'tabla' (comprobación only)
 * expands to the fieldId-13 attribute built from the gastos rows.
 */
class SmartkerPayloadBuilder
{
    /**
     * @param  iterable   $gastos          Gasto models (comprobación only).
     * @param  array      $filesByGastoId  [gastoId => ['xml'=>dataUri|null, 'pdf'=>dataUri|null]]
     * @param  array|null $principalFile   ['fileName'=>, 'extension'=>, 'base64'=>dataUri]
     * @return array{payload: array, file_count: int}
     */
    public static function build(Comprobacion $c, string $flujo, iterable $gastos = [], array $filesByGastoId = [], ?array $principalFile = null, array $extraFiles = [], ?string $autorizador = null, array $desgloseRows = [], ?string $productosJson = null): array
    {
        $map    = config("smartker.fields.{$flujo}", []);
        $values = self::values($c, $flujo, $autorizador);

        $attributes = [];
        $fileCount  = 0;

        $cardLabel = trim((string) ($c->tarjeta_nombre ?? '')
            . (($c->tarjeta_numero ?? '') ? ' · ' . $c->tarjeta_numero : ''));

        foreach ($map as $name => $fieldId) {
            if ($name === 'tabla') {
                // comprobación -> gastos table (field 28); anticipo -> desglose table (field 79).
                [$tableAttr, $cnt] = $flujo === 'anticipo'
                    ? self::desgloseTableAttribute($desgloseRows)
                    : self::tableAttribute($gastos, $filesByGastoId, $cardLabel);
                $attributes[] = $tableAttr;
                $fileCount += $cnt;
                continue;
            }
            // Skip optional fields whose Smartker fieldId isn't configured yet (e.g. correo_empleado).
            if ($fieldId === null || $fieldId === '' || $fieldId === false) {
                continue;
            }
            $attributes[] = self::attr($fieldId, $values[$name] ?? '');
        }

        $files = [];
        if ($principalFile) {
            $files[] = self::principal($principalFile);
            $fileCount++;
        }
        foreach ($extraFiles as $f) {
            if (! empty($f['base64'])) {
                $files[] = self::attach($f);
                $fileCount++;
            }
        }

        return [
            'payload'    => ['attributes' => $attributes, 'files' => $files],
            'file_count' => $fileCount,
        ];
    }

    /** Deep copy of the payload with every base64 data-URI replaced (storage + logs). */
    public static function sanitize(array $payload): array
    {
        array_walk_recursive($payload, function (&$v) {
            if (is_string($v) && str_starts_with($v, 'data:')) {
                $v = '[BASE64_FILE_OMITTED]';
            }
        });
        return $payload;
    }

    /* ----------------------------------------------------------------- helpers */

    /** Logical name => value, for both flows. */
    private static function values(Comprobacion $c, string $flujo, ?string $autorizador = null): array
    {
        // Anticipo breakdown (desglose). "Otros" is a repeater in the UI but a single
        // Smartker field (46): send the sum, and fold the line descriptions into observaciones.
        $d = (array) ($c->desglose ?? []);
        $otrosSum = 0.0;
        $otrosDesc = [];
        foreach ((array) ($d['otros'] ?? []) as $o) {
            $m = (float) ($o['monto'] ?? 0);
            if ($m <= 0) continue;
            $otrosSum += $m;
            $desc = trim((string) ($o['descripcion'] ?? ''));
            $otrosDesc[] = ($desc !== '' ? $desc : 'Otros') . ': $' . number_format($m, 2);
        }
        $observaciones = $c->observaciones;
        // Autorizador: the Smartker user id matched by email (resolved in the controller),
        // or the configured fallback when the match found nothing.
        $autorizadorVal = ($autorizador !== null && $autorizador !== '')
            ? $autorizador
            : (string) config('smartker.default_autorizador', '');
        if ($flujo === 'anticipo' && $otrosDesc) {
            $observaciones = trim(($observaciones ? $observaciones . ' | ' : '') . 'Otros — ' . implode('; ', $otrosDesc));
        }

        return [
            'numero_empleado' => $c->numero_empleado,
            'nombre_empleado' => $c->nombre_empleado,
            'desde'           => $c->fecha_salida?->toDateString() ?? '',
            'hasta'           => $c->fecha_regreso?->toDateString() ?? '',
            'folio_anticipo'  => $c->folio_anticipo,
            'tipo_gasto'      => $c->tipo_gasto,
            'observaciones'   => $observaciones,
            'departamento'    => $c->departamento,
            'centro_costos'   => $c->centro_costos,
            'clabe'           => $c->clabe ?? 'opcional_test',
            'sucursal'        => $c->sucursal_cedis,
            'banco'           => $c->banco ?? 'opcional_test',
            'monto'           => self::num($flujo === 'anticipo' ? $c->monto_anticipo : $c->monto_comprobacion),
            'moneda'          => $c->moneda ?: 'MXN',
            'referencia'      => $c->nombre_empleado,   // Referencia = nombre del empleado (antes placeholder "opcional_test")
            // Documento = folio interno del PDF resumen (LX-#####); DoctoPrv = documento de proveedor (XA8001-#######).
            'documento'       => $c->folio(),
            'docto_prv'       => $c->doctoPrv(),
            'tarjeta'         => trim((string) ($c->tarjeta_nombre ?? '')
                . (($c->tarjeta_numero ?? '') ? ' · ' . $c->tarjeta_numero : '')),
            // Desglose del anticipo (Smartker 43-47).
            'desglose_alimentos' => self::num($d['alimentos'] ?? 0),
            'desglose_pasajes'   => self::num($d['pasajes'] ?? 0),
            'desglose_peajes'    => self::num($d['peajes'] ?? 0),
            'desglose_otros'     => self::num($otrosSum),
            'autorizador'     => $autorizadorVal,
            // "Propietario" = correo del empleado (columna legacy correo_usuario_carga).
            'correo_empleado' => $c->correo_usuario_carga,
            // "Creado por" = correo Firebase del capturista.
            'correo_creador'  => $c->correo_creador,
            'fecha_dispersacion' => $c->fecha_dispersacion?->toDateString() ?? '',
        ];
    }

    /** Build the gastos-table attribute. Returns [attr, fileCount]. */
    private static function tableAttribute(iterable $gastos, array $filesByGastoId, string $cardLabel = ''): array
    {
        $tabla = config('smartker.tabla');
        $types = config('smartker.field_types');
        $cols  = $tabla['columns'];

        $cells = [];
        $fileCount = 0;
        $row = 0;

        foreach ($gastos as $g) {
            $row++;
            $files = $filesByGastoId[$g->id] ?? [];
            $pdf = $files['pdf'] ?? '';
            $xml = $files['xml'] ?? '';
            if ($pdf) $fileCount++;
            if ($xml) $fileCount++;

            $cells[] = self::cell($cols['categoria'], $row, $g->categoria ?? '', $types);
            $cells[] = self::cell($cols['pdf'], $row, $pdf, $types);
            $cells[] = self::cell($cols['xml'], $row, $xml, $types);
            $cells[] = self::cell($cols['justificacion'], $row, $g->justificacion ?? '', $types);
            $cells[] = self::cell($cols['cantidad'], $row, '1', $types);
            $cells[] = self::cell($cols['importe'], $row, self::num($g->total), $types);
            // ISR retenido + IVA (parsed del CFDI); 0.00 en gastos sin factura.
            if (isset($cols['isr'])) {
                $cells[] = self::cell($cols['isr'], $row, self::num($g->isr_retenido ?? 0), $types);
            }
            if (isset($cols['iva'])) {
                $cells[] = self::cell($cols['iva'], $row, self::num($g->iva ?? 0), $types);
            }
            // Per-row Tarjeta (ID 40): the comprobación's card (one card per document).
            if (isset($cols['tarjeta'])) {
                $cells[] = self::cell($cols['tarjeta'], $row, $cardLabel, $types);
            }
            // Per-row Productos: JSON plano de los productos de ESTA factura.
            // (Antes iba un solo JSON agregado en el campo 89 del formulario.)
            if (isset($cols['productos'])) {
                $cells[] = self::cell($cols['productos'], $row, self::productosCell($g->productos ?? []), $types);
            }
        }

        return [[
            'fieldId'         => $tabla['fieldId'],
            'value'           => '',
            'tableAttributes' => $cells,
        ], $fileCount];
    }

    /**
     * Build the anticipo desglose-table attribute (field 79). One row per line:
     * the fixed buckets (no file) + each "otros" line (concepto, total, archivo).
     * $rows: [['concepto'=>, 'total'=>, 'file'=>dataUri|null, 'fileName'=>], ...].
     * Returns [attr, fileCount].
     */
    private static function desgloseTableAttribute(array $rows): array
    {
        $tabla = config('smartker.tabla_anticipo');
        $types = config('smartker.field_types');
        $cols  = $tabla['columns'];

        $cells = [];
        $fileCount = 0;
        $row = 0;

        foreach ($rows as $r) {
            $row++;
            $file = $r['file'] ?? '';
            if ($file) $fileCount++;

            $cells[] = self::cell($cols['concepto'], $row, $r['concepto'] ?? '', $types);
            $cells[] = self::cell($cols['total'], $row, self::num($r['total'] ?? 0), $types);
            $cells[] = self::cell($cols['archivo'], $row, $file, $types);
        }

        return [[
            'fieldId'         => $tabla['fieldId'],
            'value'           => '',
            'tableAttributes' => $cells,
        ], $fileCount];
    }

    /**
     * JSON plano de los productos de una sola factura (renglón de la tabla 28).
     * Dedupe por `code` dentro de la factura; estructura resuelta desde lo
     * persistido en el gasto (con fallback al troceo del código de 8 dígitos).
     * Tope de 30 000 chars por celda (se recorta si llegara a excederlo).
     */
    private static function productosCell(mixed $productos): string
    {
        $seen = [];
        $out  = [];
        foreach ((array) $productos as $p) {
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
        $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 30000) {
            while ($out && strlen(json_encode($out, JSON_UNESCAPED_UNICODE)) > 30000) {
                array_pop($out);
            }
            $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        }
        return $json;
    }

    private static function attr(int $fieldId, mixed $value): array
    {
        return ['fieldId' => $fieldId, 'value' => (string) ($value ?? ''), 'tableAttributes' => []];
    }

    private static function cell(array $col, int $row, mixed $value, array $types): array
    {
        $str = (string) ($value ?? '');
        // File cells carry a base64 data-URI; make sure the prefix matches the real
        // type (pdf / jpg / jpeg / png) so Smartker stores it correctly.
        if (($col['type'] ?? '') === 'file' && $str !== '') {
            $str = self::normalizeDataUri($str);
        }

        return [
            'fieldColumnId'   => $col['id'],
            'fieldId'         => $col['id'],
            'row'             => $row,
            'fieldTypeId'     => $types[$col['type']] ?? 1,
            'value'           => $str,
            'tableAttributes' => null,
        ];
    }

    /**
     * Validate/normalize a file's base64 data-URI prefix. Browsers sometimes emit
     * a missing or wrong MIME (e.g. application/octet-stream) for PDFs and images,
     * so we sniff the decoded magic bytes and rebuild the prefix. XML and anything
     * unrecognized keep their existing prefix (image/jpg is normalized to jpeg).
     */
    private static function normalizeDataUri(string $value): string
    {
        if (! str_starts_with($value, 'data:')) {
            return $value;   // bare base64 or path — leave as-is
        }
        $comma = strpos($value, ',');
        if ($comma === false) {
            return $value;
        }
        $payload = substr($value, $comma + 1);

        // Sniff the first bytes (32 base64 chars -> aligned 4-byte groups).
        $head = (string) base64_decode(substr($payload, 0, 32), false);
        $mime = match (true) {
            str_starts_with($head, '%PDF')                  => 'application/pdf',
            str_starts_with($head, "\xFF\xD8\xFF")          => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1a\n")     => 'image/png',
            default                                         => null,
        };

        if ($mime === null) {
            // Unrecognized (e.g. XML): keep prefix, but normalize image/jpg -> jpeg.
            $meta = substr($value, 5, $comma - 5);
            return stripos($meta, 'image/jpg') !== false
                ? 'data:image/jpeg;base64,' . $payload
                : $value;
        }

        return "data:{$mime};base64,{$payload}";
    }

    private static function principal(array $f): array
    {
        return [
            'fileName'    => $f['fileName'] ?? 'documento.pdf',
            'extension'   => $f['extension'] ?? '.pdf',
            'isPrincipal' => true,
            'base64'      => $f['base64'] ?? '',
        ];
    }

    /** A supporting (non-principal) attachment, e.g. an "otros" receipt. */
    private static function attach(array $f): array
    {
        return [
            'fileName'    => $f['fileName'] ?? 'anexo',
            'extension'   => $f['extension'] ?? '',
            'isPrincipal' => false,
            'base64'      => $f['base64'] ?? '',
        ];
    }

    private static function num(mixed $n): string
    {
        return number_format((float) $n, 2, '.', '');
    }
}
