<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token auth for the external (Smartker) write-API.
 * Usage: ->middleware('api.client:empleados.write')
 * The ability argument is optional; omit it to only require a valid token.
 */
class AuthenticateApiClient
{
    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        $token = $request->bearerToken();
        if (! $token) {
            return response()->json(['message' => 'Falta el token de acceso.'], 401);
        }

        $client = ApiClient::query()
            ->where('token', ApiClient::hashToken($token))
            ->where('active', true)
            ->first();

        if (! $client) {
            return response()->json(['message' => 'Token inválido o inactivo.'], 401);
        }

        if ($ability && ! $client->hasAbility($ability)) {
            return response()->json(['message' => 'El token no tiene permiso para esta operación.'], 403);
        }

        $client->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('api_client', $client);

        return $next($request);
    }
}
