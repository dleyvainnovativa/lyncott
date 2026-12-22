<?php

/*
|--------------------------------------------------------------------------
| Receptores autorizados de la empresa (identidad del receptor)
|--------------------------------------------------------------------------
| 1ª validación (nuestra), ANTES de Venvers: el CFDI debe estar dirigido a
| una de estas empresas. Se valida por RFC y, cuando están definidos, también
| por CP (DomicilioFiscalReceptor) y régimen fiscal del receptor. Cualquiera
| que falle rechaza la factura (BLOQUEA) sin llamar a Venvers.
|
| Cada empresa se define por su RFC. Los campos en null NO se validan para esa
| empresa (p. ej. SCO890622BT5 queda validando solo por RFC hasta tener su CP,
| régimen y razón social). `razon` hoy no bloquea (la razón social del receptor
| es advertencia, Fase 2); se deja aquí para centralizar la identidad.
|
| Mapa vacío = se omite esta validación y se delega todo a Venvers.
|
| .env (opcional): RECEPTORES_PERMITIDOS=RFC1,RFC2 agrega RFCs extra permitidos
| (solo por RFC, sin CP/régimen).
*/

return [

    'empresas' => [

        'ICO82051786A' => [
            'cp'      => '76246',
            'regimen' => '601',
            'razon'   => 'LYNCOTT ALIMENTARIA',
        ],

        // Pendiente: CP, régimen y razón social de SCO. Mientras sean null,
        // SCO se valida solo por RFC (no se bloquea por CP/régimen).
        'SCO890622BT5' => [
            'cp'      => null,
            'regimen' => null,
            'razon'   => null,
        ],
    ],

    // RFCs extra permitidos vía env (solo por RFC, sin CP/régimen).
    'permitidos_extra' => array_values(array_filter(array_map(
        fn ($rfc) => strtoupper(trim((string) $rfc)),
        explode(',', (string) env('RECEPTORES_PERMITIDOS', '')),
    ))),
];
