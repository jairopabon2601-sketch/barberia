<?php

namespace App\Exceptions;

use RuntimeException;

class SlotUnavailableException extends RuntimeException
{
    public function __construct(string $message = 'Esa hora ya no está disponible. Por favor elige otra.')
    {
        parent::__construct($message);
    }
}
