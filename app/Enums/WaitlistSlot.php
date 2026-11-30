<?php

namespace App\Enums;

use Carbon\CarbonInterface;

enum WaitlistSlot: string
{
    case Morning = 'manana';
    case Afternoon = 'tarde';
    case Any = 'cualquiera';

    public function label(): string
    {
        return match ($this) {
            self::Morning => 'Mañana',
            self::Afternoon => 'Tarde',
            self::Any => 'Cualquiera',
        };
    }

    /** ¿La hora cae en esta franja? La tarde empieza a las 12:00. */
    public function matches(CarbonInterface $time): bool
    {
        return match ($this) {
            self::Morning => $time->hour < 12,
            self::Afternoon => $time->hour >= 12,
            self::Any => true,
        };
    }
}
