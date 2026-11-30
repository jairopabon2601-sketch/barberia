<?php

namespace App\Services;

use App\Models\Barber;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** Qué agenda de barbero puede ver y operar cada usuario del personal. */
class BarberAccess
{
    /** El administrador accede a cualquiera; un barbero solo a la suya. */
    public function canAccess(User $user, Barber $barber): bool
    {
        return $user->is_active && ($user->isAdmin() || $barber->user_id === $user->id);
    }

    /**
     * Barbero sobre el que opera el usuario. Sin $barberId usa el propio (el
     * administrador, si no tiene perfil, el primer barbero activo).
     *
     * @throws AuthorizationException
     */
    public function resolve(User $user, ?int $barberId = null): Barber
    {
        $barber = $barberId
            ? Barber::find($barberId)
            : ($user->barber ?? ($user->isAdmin() ? Barber::active()->orderBy('id')->first() : null));

        if (! $barber || ! $this->canAccess($user, $barber)) {
            throw new AuthorizationException('No tienes acceso a esa agenda.');
        }

        return $barber;
    }
}
