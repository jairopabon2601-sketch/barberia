<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    /**
     * Uso: ->middleware('role:admin') o 'role:admin,barbero'.
     * Los usuarios inactivos nunca pasan.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        abort_unless(
            $user && $user->is_active && in_array($user->role->value, $roles, true),
            403,
            'No tienes permiso para acceder a esta sección.'
        );

        return $next($request);
    }
}
