<?php

use App\Http\Controllers\Api\EmpleadoApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| External API (v1) — Smartker
|--------------------------------------------------------------------------
|
| Stateless, bearer-token auth (api.client middleware). No session / CSRF.
| Loaded under the "/api" prefix + "api" middleware group (bootstrap/app.php).
| Rate-limited to 60 req/min per client.
|
*/

Route::prefix('v1')->middleware('throttle:60,1')->group(function () {

    // Create an employee.
    Route::post('/empleados', [EmpleadoApiController::class, 'store'])
        ->middleware('api.client:empleados.write')
        ->name('api.v1.empleados.store');

    // Update an employee's autorizador.
    Route::match(['put', 'patch'], '/empleados/{numero_empleado}/autorizador', [EmpleadoApiController::class, 'updateAutorizador'])
        ->middleware('api.client:empleados.write')
        ->name('api.v1.empleados.autorizador');

    // Read back one employee (optional; separate ability).
    Route::get('/empleados/{numero_empleado}', [EmpleadoApiController::class, 'show'])
        ->middleware('api.client:empleados.read')
        ->name('api.v1.empleados.show');
});
