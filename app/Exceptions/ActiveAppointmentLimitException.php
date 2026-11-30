<?php

namespace App\Exceptions;

class ActiveAppointmentLimitException extends BookingRuleException
{
    public function __construct(int $limit)
    {
        parent::__construct($limit === 1
            ? 'Ya tienes una cita activa con este teléfono. Cámbiala o cancélala desde tu enlace antes de reservar otra.'
            : "Ya tienes {$limit} citas activas con este teléfono, que es el máximo permitido.");
    }
}
