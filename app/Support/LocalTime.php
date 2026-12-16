<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Horas que llegan por la API. Si traen zona horaria (Z, -05:00, +02:00...)
 * se convierten a la zona de la app antes de usarlas, porque la base guarda la
 * hora sin zona. Sin zona, se toman como hora local de la app.
 *
 * Ejemplo: "2026-12-16T15:00:00Z" es las 10:00 en Bogotá, no las 15:00.
 */
final class LocalTime
{
    public static function parse(string $value): CarbonImmutable
    {
        $tz = (string) config('app.timezone');

        return CarbonImmutable::parse($value, $tz)->setTimezone($tz);
    }
}
