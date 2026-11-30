<?php

namespace App\Enums;

enum AppointmentOrigin: string
{
    case Web = 'web';
    case Phone = 'telefono';
    case Local = 'local';
}
