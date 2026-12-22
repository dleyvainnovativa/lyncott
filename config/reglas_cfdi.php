<?php

/*
|--------------------------------------------------------------------------
| Reglas de advertencia del CFDI (Fase 2)
|--------------------------------------------------------------------------
| Validaciones que NO bloquean la carga: marcan el renglón con una advertencia
| para que el Revisor (en Smartker) valide y, si aplica, excluya el CFDI. Se
| evalúan en el navegador al leer el XML (se inyectan como window.LX_REGLAS).
|
| Excepción: TipoComprobante. Solo se aceptan I o E; cualquier otro NO se
| registra (se excluye del envío) y se marca con advertencia.
|
| Las compuertas DURAS (receptor RFC/CP/régimen, status SAT) viven en
| config/receptores.php + Venvers; aquí solo van las advertencias.
*/

return [

    // TipoDeComprobante aceptados; otro => no registrar + advertencia.
    'tipos_comprobante' => ['I', 'E'],

    // MetodoPago esperado (PUE). Fuera de la lista => advertencia.
    'metodo_pago' => ['PUE'],

    // UsoCFDI esperado (G03). Fuera de la lista => advertencia.
    'uso_cfdi' => ['G03'],

    // FormaPago aceptadas. Fuera de la lista => advertencia.
    'forma_pago' => ['01', '04', '06', '28', '29', '31'],

    // Monedas aceptadas; 'moneda_normal' es la esperada. Otra aceptada (USD) =>
    // advertencia de tipo de cambio; una no aceptada => advertencia fuerte.
    'moneda'        => ['MXN', 'USD'],
    'moneda_normal' => 'MXN',

    // Versión CFDI esperada. Otra => advertencia.
    'cfdi_version' => ['4.0'],

    // Régimen del emisor a advertir (605 = Sueldos y salarios).
    'regimen_emisor_excluir' => ['605'],

    // Razón social esperada del receptor por RFC (advertencia si difiere).
    'razon_receptor' => [
        'ICO82051786A' => 'LYNCOTT ALIMENTARIA',
        // 'SCO890622BT5' => 'PENDIENTE',
    ],

    // Fase 3 (RESICO): persona física (RFC 13) + régimen 626 => retención ISR 1.25%.
    'regimen_resico' => '626',
    'isr_resico_tasa' => 0.0125,

    // Transporte interino de advertencias hacia Smartker: mientras no haya un
    // campo dedicado, se anexan a la justificación de cada renglón. Cambia a
    // false (o pon un campo dedicado) cuando Smartker entregue el fieldId.
    'advertencias_a_justificacion' => (bool) env('ADVERTENCIAS_A_JUSTIFICACION', true),
];
