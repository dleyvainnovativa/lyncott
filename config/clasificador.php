<?php

/*
|--------------------------------------------------------------------------
| Clasificador de Productos/Servicios (ClaveProdServ del SAT)
|--------------------------------------------------------------------------
| Servicio TEMPORAL que resuelve la descripción oficial del catálogo SAT a
| partir de la ClaveProdServ (8 dígitos) de cada concepto del CFDI.
|
| Hoy apuntamos al servicio público de factura123. Cuando contratemos el
| servicio definitivo, basta cambiar estos valores (y, si el formato de
| respuesta difiere, el parseo en App\Services\ProdClassifier). El resto de
| la app no cambia: siempre consume ProdClassifier.
|
| La estructura división/grupo/clase/clave se deriva de los 8 dígitos de la
| propia ClaveProdServ; de este servicio sólo tomamos la `descripcion`. Por
| eso, si el proveedor falla, el flujo continúa (descripción vacía) sin
| bloquear el envío.
|
| .env:
|   CLASIFICADOR_ENABLED   (true/false — apágalo para no llamar al externo)
|   CLASIFICADOR_URL       (endpoint del catálogo prodclasses)
|   CLASIFICADOR_LIMIT     (limit del query; 20 por omisión)
|   CLASIFICADOR_TIMEOUT   (segundos)
|   CLASIFICADOR_CACHE_TTL (segundos; 0 = por siempre — el catálogo es estático)
*/

return [

    'enabled' => (bool) env('CLASIFICADOR_ENABLED', true),

    'url' => env('CLASIFICADOR_URL', 'https://factura123.mx/api/v2/public/cat/prodclasses'),

    'limit' => (int) env('CLASIFICADOR_LIMIT', 20),

    'timeout' => (int) env('CLASIFICADOR_TIMEOUT', 15),

    // El catálogo SAT es estático; cacheamos agresivamente. 0 => for ever.
    'cache_ttl' => (int) env('CLASIFICADOR_CACHE_TTL', 0),
];
