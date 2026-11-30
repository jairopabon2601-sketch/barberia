<?php

namespace App\Exceptions;

class SlotUnavailableException extends BookingRuleException
{
    public function __construct(string $message = 'Esa hora ya no está disponible. Por favor elige otra.')
    {
        parent::__construct($message);
    }
}
