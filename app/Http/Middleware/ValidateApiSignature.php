<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enlaces firmados de la API pública. Ignora ciertos parámetros de consulta
 * (p. ej. "date") para que la app pueda agregarlos a un enlace ya firmado.
 * Uso: ->middleware('api.signed:date').
 */
class ValidateApiSignature
{
    public function handle(Request $request, Closure $next, string ...$ignore): Response
    {
        abort_unless($request->hasValidSignatureWhileIgnoring($ignore), 403, 'Enlace inválido o vencido.');

        return $next($request);
    }
}
