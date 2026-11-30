<?php

use App\Notifications\LogChannel;

return [
    /*
     | Driver del canal de mensajes al cliente: "log" (desarrollo, escribe en el
     | log y en notifications_log). Los proveedores reales de WhatsApp/SMS se
     | agregan en la Fase 6 y se activan con NOTIFICATIONS_DRIVER.
     */
    'driver' => env('NOTIFICATIONS_DRIVER', 'log'),

    'drivers' => [
        'log' => LogChannel::class,
    ],
];
