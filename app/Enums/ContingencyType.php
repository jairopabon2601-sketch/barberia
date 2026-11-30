<?php

namespace App\Enums;

enum ContingencyType: string
{
    case Pause = 'pausa';
    case Postpone = 'posponer';
    case CancelDay = 'cancelar_dia';
}
