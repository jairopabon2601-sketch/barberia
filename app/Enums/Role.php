<?php

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case Barber = 'barbero';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrador',
            self::Barber => 'Barbero',
        };
    }
}
