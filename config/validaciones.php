<?php

/*
|--------------------------------------------------------------------------
| Glosario de validaciones fiscales (Venvers)
|--------------------------------------------------------------------------
| Explains each check returned in data.matrizValidaciones and the result
| codes. Refine the wording as needed — this is the user-facing glossary.
*/

return [

    // matrizValidaciones[].resultado
    'codigos' => [
        1  => ['label' => 'Aprobada',    'desc' => 'El comprobante cumple con este criterio de validación.'],
        0  => ['label' => 'No aprobada', 'desc' => 'El comprobante no cumple con el criterio.'],
        -1 => ['label' => 'No aplica',   'desc' => 'La validación no se ejecutó o no aplica para este comprobante.'],
    ],

    // validacion (nombre) => explicación
    'checks' => [
        'Valida licencia'         => 'La licencia del servicio de validación está vigente y activa.',
        'XML válido'              => 'El archivo es un CFDI con estructura XML bien formada (versión 3.3 o 4.0).',
        'Comprobante nuevo'       => 'El UUID no se había procesado antes. Un 0 indica que el comprobante ya existe (duplicado); no necesariamente es un error.',
        'Fecha válida'            => 'La fecha de emisión del comprobante es válida y está dentro del rango permitido.',
        'Receptor válido'         => 'El RFC receptor corresponde a la empresa y está correcto.',
        'Emisor válido'           => 'El RFC emisor existe y está correctamente registrado ante el SAT.',
        'Certificado válido'      => 'El certificado de sello digital (CSD) del emisor es válido y vigente.',
        'Cadena original válida'  => 'La cadena original se generó correctamente a partir del comprobante.',
        'Sello válido'            => 'El sello digital del CFDI es auténtico y coincide con la cadena original.',
        'Web service SAT'         => 'El SAT confirma que el comprobante está vigente (no cancelado).',
        'Listas negras SAT'       => 'El emisor no aparece en las listas 69 / 69-B del SAT (EFOS / EDOS).',
        'Validación comercial'    => 'El comprobante cumple con las reglas comerciales configuradas.',
        'Conciliación'            => 'Conciliación contra el registro esperado. Un -1 indica que no aplica para este comprobante.',
        'Addenda'                 => 'Revisión de addenda. Un -1 indica que el comprobante no contiene addenda.',
    ],

    /*
    |----------------------------------------------------------------------
    | Mensajes cortos por validación (hoja XML_validacion -> ¿valido?=valido).
    | Se muestran en la columna "Validación" cuando esa validación falla
    | (resultado 0). Un comprobante duplicado usa 'Comprobante nuevo'.
    |----------------------------------------------------------------------
    */
    'mensajes' => [
        'Valida licencia'         => 'RFC Receptor no admitido',
        'XML válido'              => 'Factura inválida',
        'Comprobante nuevo'       => 'Factura repetida',
        'Fecha válida'            => 'Fecha inválida',
        'Receptor válido'         => 'Receptor inválido',
        'Emisor válido'           => 'Emisor inválido',
        'Certificado válido'      => 'Certificado inválido',
        'Cadena original válida'  => 'Cadena inválida',
        'Sello válido'            => 'Factura inválida o modificada',
        'Web service SAT'         => 'Servicio inhábil (SAT fuera de línea)',
        'Listas negras SAT'       => 'Listas negras',
    ],

    /*
    |----------------------------------------------------------------------
    | Errores de servicio / licencia (status 400, hoja ¿valido?=error_code).
    | La respuesta trae data.errorCode; se muestra el 'mensaje' corto en la
    | celda y 'valor' (texto completo de Venvers) en el tooltip / detalle.
    | Un código no listado cae al mensaje crudo (data.mensaje) de Venvers.
    |----------------------------------------------------------------------
    */
    'error_codes' => [
        '401-2'  => [
            'valor'   => '401-2 La licencia no existe, favor de verificar los datos. Valida ws licenciamiento',
            'mensaje' => 'RFC Receptor no admitido',
        ],
        '1301-3' => [
            'valor'   => 'El certificado no tiene estructura de Base64 correcta Valores Evaluados: Certificado',
            'mensaje' => 'El certificado no tiene estructura de Base64 correcta',
        ],
        '2201-3' => [
            'valor'   => '2201-3 Sello incorrecto Digestión SHA256',
            'mensaje' => 'Factura inválida o modificada',
        ],
    ],
];
