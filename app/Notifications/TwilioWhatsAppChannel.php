<?php

namespace App\Notifications;

class TwilioWhatsAppChannel extends TwilioChannel
{
    public function __construct()
    {
        parent::__construct(true);
    }
}
