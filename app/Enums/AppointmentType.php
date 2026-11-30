<?php

namespace App\Enums;

enum AppointmentType: string
{
    case Booking = 'cita';
    case Queue = 'fila';
}
