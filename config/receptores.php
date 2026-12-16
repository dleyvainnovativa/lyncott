<?php

/*
|--------------------------------------------------------------------------
| Receptores autorizados de la empresa
|--------------------------------------------------------------------------
| Primera validación (nuestra), ANTES de enviar el CFDI a Venvers: el RFC
| receptor del comprobante debe estar en este listado. Si pasa, continúa el
| flujo normal de Venvers; si no, se rechaza con un mensaje claro y NO se
| llama a Venvers.
|
| Lista vacía = se omite esta validación y se delega 100% en Venvers (el
| comportamiento anterior).
|
| .env:
|   RECEPTORES_PERMITIDOS=SCO890622BT5,ICO82051786A
*/

return [

    'permitidos' => array_values(array_filter(array_map(
        fn ($rfc) => strtoupper(trim((string) $rfc)),
        explode(',', (string) env('RECEPTORES_PERMITIDOS', '')),
    ))),
];
