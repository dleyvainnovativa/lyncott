<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Empleado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * External write-API for Smartker: create employees and update their autorizador.
 * Stateless, bearer-token auth (see AuthenticateApiClient). No session / CSRF.
 */
class EmpleadoApiController extends Controller
{
    /** POST /api/v1/empleados — create an employee. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'numero_empleado'    => ['required', 'string', 'max:30'],
            'nombre_completo'    => ['required', 'string', 'max:255'],
            'rfc'                => ['nullable', 'string', 'max:13'],
            'correo'             => ['nullable', 'email', 'max:255'],
            'puesto'             => ['nullable', 'string', 'max:255'],
            'gerencia'           => ['nullable', 'string', 'max:255'],
            'departamento'       => ['nullable', 'string', 'max:255'],
            'direccion'          => ['nullable', 'string', 'max:255'],
            'dias_disponibles'   => ['nullable', 'integer', 'min:0'],
            'centro_costos'      => ['nullable', 'string', 'max:100'],
            'banco'              => ['nullable', 'string', 'max:100'],
            'sucursal_cedis'     => ['nullable', 'string', 'max:100'],
            'clabe'              => ['nullable', 'string', 'max:18'],
            'autorizador_nombre' => ['nullable', 'string', 'max:255'],
            'autorizador_correo' => ['nullable', 'email', 'max:255'],
            'autorizador_numero' => ['nullable', 'string', 'max:30'],
            'autorizador_rfc'    => ['nullable', 'string', 'max:13'],
        ]);

        if (Empleado::where('numero_empleado', $data['numero_empleado'])->exists()) {
            return response()->json([
                'message' => 'Ya existe un empleado con ese número de empleado.',
            ], 409);
        }

        $empleado = Empleado::create($data);

        Log::info('API: empleado creado', [
            'client' => $request->attributes->get('api_client')?->name,
            'numero' => $empleado->numero_empleado,
        ]);

        return response()->json(['data' => $empleado->only(Empleado::PUBLIC_FIELDS)], 201);
    }

    /** PUT|PATCH /api/v1/empleados/{numero_empleado}/autorizador — update the autorizador. */
    public function updateAutorizador(Request $request, string $numero_empleado): JsonResponse
    {
        $empleado = Empleado::where('numero_empleado', $numero_empleado)->first();
        if (! $empleado) {
            return response()->json(['message' => 'Empleado no encontrado.'], 404);
        }

        $data = $request->validate([
            'autorizador_nombre' => ['required', 'string', 'max:255'],
            'autorizador_correo' => ['nullable', 'email', 'max:255'],
            'autorizador_numero' => ['nullable', 'string', 'max:30'],
            'autorizador_rfc'    => ['nullable', 'string', 'max:13'],
        ]);

        $empleado->update($data);

        Log::info('API: autorizador actualizado', [
            'client' => $request->attributes->get('api_client')?->name,
            'numero' => $numero_empleado,
        ]);

        return response()->json(['data' => $empleado->only(Empleado::PUBLIC_FIELDS)]);
    }

    /** GET /api/v1/empleados/{numero_empleado} — read back one employee (optional). */
    public function show(string $numero_empleado): JsonResponse
    {
        $empleado = Empleado::where('numero_empleado', $numero_empleado)->first();
        if (! $empleado) {
            return response()->json(['message' => 'Empleado no encontrado.'], 404);
        }

        return response()->json(['data' => $empleado->only(Empleado::PUBLIC_FIELDS)]);
    }
}
