<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Resolves a SAT ClaveProdServ (8-digit product/service code) to the "basic
 * data" we show + send to Smartker (field 89):
 *
 *   code, division, grupo, clase, clave, descripcion
 *
 * The structural fields (division/grupo/clase/clave) are the 8 digits sliced
 * 2-2-2-2 — derived locally, never trusted to the external service. Only the
 * official `descripcion` comes from the provider (today factura123's public
 * prodclasses catalog), so a provider outage degrades to an empty description
 * and NEVER blocks the flow.
 *
 * Results are cached (the SAT catalog is static) so we barely touch the
 * external service and repeated codes across invoices cost one lookup.
 *
 * Swapping to the definitive provider = change config/clasificador.php (and,
 * if the JSON shape differs, descripcionFromRows()); callers don't change.
 */
class ProdClassifier
{
    /**
     * Classify a list of ClaveProdServ codes.
     *
     * @param  iterable<string> $codes
     * @return array<string,array{code:string,division:string,grupo:string,clase:string,clave:string,descripcion:string}>
     *         keyed by the normalized 8-digit code.
     */
    public static function classifyMany(iterable $codes): array
    {
        $out = [];
        foreach ($codes as $raw) {
            $code = self::normalize($raw);
            if ($code === '' || isset($out[$code])) {
                continue;
            }
            $out[$code] = self::classify($code);
        }
        return $out;
    }

    /**
     * Classify a single code. Structural fields are always present (sliced
     * from the code); `descripcion` is '' when the provider has nothing / is
     * disabled / fails.
     *
     * @return array{code:string,division:string,grupo:string,clase:string,clave:string,descripcion:string}
     */
    public static function classify(string $code): array
    {
        $code = self::normalize($code);

        $base = [
            'code'        => $code,
            'division'    => substr($code, 0, 2),
            'grupo'       => substr($code, 2, 2),
            'clase'       => substr($code, 4, 2),
            'clave'       => substr($code, 6, 2),
            'descripcion' => '',
        ];

        if ($code === '') {
            return $base;
        }

        $base['descripcion'] = self::descripcion($code);

        return $base;
    }

    /** Official SAT catalog description for a code (cached), or '' on any miss. */
    public static function descripcion(string $code): string
    {
        $code = self::normalize($code);
        if ($code === '' || ! config('clasificador.enabled', true)) {
            return '';
        }

        $ttl = (int) config('clasificador.cache_ttl', 0);
        $key = "clasif:prodserv:{$code}";

        $resolver = fn () => self::fetchDescripcion($code);

        return $ttl > 0
            ? (string) Cache::remember($key, $ttl, $resolver)
            : (string) Cache::rememberForever($key, $resolver);
    }

    /* ----------------------------------------------------------------- internals */

    /** Hit the provider and pull the description of the exact matching row. */
    private static function fetchDescripcion(string $code): string
    {
        $url = (string) config('clasificador.url');
        if ($url === '') {
            return '';
        }

        try {
            $resp = Http::timeout((int) config('clasificador.timeout', 15))
                ->acceptJson()
                ->get($url, [
                    'offset' => 0,
                    'limit'  => (int) config('clasificador.limit', 20),
                    'search' => $code,
                ]);
        } catch (\Throwable $e) {
            Log::warning('ProdClassifier request failed', ['code' => $code, 'error' => $e->getMessage()]);
            return '';
        }

        if (! $resp->successful()) {
            Log::warning('ProdClassifier non-200', ['code' => $code, 'status' => $resp->status()]);
            return '';
        }

        return self::descripcionFromRows((array) $resp->json(), $code);
    }

    /**
     * Pick the description from the provider's rows. factura123 shape:
     *   { "rows": [ { division, grupo, clase, clave, descripcion, clavesat }, ... ], "total": n }
     * We take the row whose `clavesat` equals the searched code exactly; a
     * fuzzy/partial provider match that returns other codes is ignored (empty
     * description) rather than risking a mislabel.
     */
    private static function descripcionFromRows(array $json, string $code): string
    {
        foreach ((array) ($json['rows'] ?? []) as $r) {
            if (self::normalize((string) ($r['clavesat'] ?? '')) === $code) {
                return trim((string) ($r['descripcion'] ?? ''));
            }
        }

        return '';
    }

    /** Keep digits only, pad/trim to 8 (SAT ClaveProdServ is always 8). */
    private static function normalize(string $code): string
    {
        $d = preg_replace('/\D/', '', $code) ?? '';
        if ($d === '') {
            return '';
        }
        return str_pad(substr($d, 0, 8), 8, '0', STR_PAD_LEFT);
    }
}
