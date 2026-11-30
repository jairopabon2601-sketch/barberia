<?php

namespace App\Enums;

enum WaitlistStatus: string
{
    case Waiting = 'esperando';
    case Notified = 'avisado';
    case Fulfilled = 'atendido';
    case Expired = 'vencido';
}
