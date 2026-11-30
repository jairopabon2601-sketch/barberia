<?php

namespace App\Notifications;

class TwilioSmsChannel extends TwilioChannel
{
    public function __construct()
    {
        parent::__construct(false);
    }
}
