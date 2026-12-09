<?php

/*
|--------------------------------------------------------------------------
| Venvers — Recepción Fiscal de Comprobantes (CFDI)
|--------------------------------------------------------------------------
| RecepcionFiscal valida el CFDI y, si pasa, lo recibe en la bóveda de la
| empresa. Se envía multipart con `xml` (y `pdf` si se tiene).
|
| Set VENVERS_API_KEY in .env. In production point VENVERS_URL to your portal
| (…/api/Validacion/RecepcionFiscal). The key must never be exposed to the
| front end — recepción always goes through the server-side proxy.
|
| consultar_sat=false deja que el monitor consulte el SAT después (útil si el
| SAT tarda); por omisión true, se consulta en el momento.
*/

return [
    'url'          => env('VENVERS_URL', 'https://cloud.venvers.com/api/Validacion/RecepcionFiscal'),
    'key'          => env('VENVERS_API_KEY'),
    'empresa_rfc'  => env('VENVERS_EMPRESA_RFC'),           // optional: multi-company groups
    'consultar_sat' => (bool) env('VENVERS_CONSULTAR_SAT', true),
    'timeout'      => (int) env('VENVERS_TIMEOUT', 40),
];
