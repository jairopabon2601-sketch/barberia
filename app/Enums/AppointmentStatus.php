<?php

namespace App\Enums;

enum AppointmentStatus: string
{
    case Scheduled = 'agendado';
    case Queued = 'en_fila';
    case InService = 'en_atencion';
    case Completed = 'completado';
    case NoShow = 'no_llego';
    case Postponed = 'pospuesto';
    case Canceled = 'cancelado';

    /** Estados que ocupan tiempo en la agenda del barbero. */
    /** @return list<self> */
    public static function occupying(): array
    {
        return [self::Scheduled, self::Queued, self::InService, self::Postponed, self::Completed];
    }

    public function label(): string
    {
        return match ($this) {
            self::Scheduled => 'Agendado',
            self::Queued => 'En fila',
            self::InService => 'En atención',
            self::Completed => 'Completado',
            self::NoShow => 'No llegó',
            self::Postponed => 'Pospuesto',
            self::Canceled => 'Cancelado',
        };
    }
}
