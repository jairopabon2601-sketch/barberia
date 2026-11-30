<?php

use App\Notifications\LogChannel;
use App\Notifications\TwilioSmsChannel;
use App\Notifications\TwilioWhatsAppChannel;
use App\Notifications\WhatsAppCloudChannel;

return [
    /*
     | Canal de mensajes al cliente. Valores: log (desarrollo: escribe en el log),
     | twilio_sms, twilio_whatsapp, whatsapp_cloud.
     |
     | Ojo con WhatsApp: los mensajes que inicia el negocio fuera de las 24 horas
     | posteriores a la última respuesta del cliente exigen plantillas aprobadas
     | por el proveedor. Estos drivers envían texto libre.
     */
    'driver' => env('NOTIFICATIONS_DRIVER', 'log'),

    /** Indicativo de país para números guardados con 10 dígitos (Colombia = 57). */
    'country_code' => env('NOTIFICATIONS_COUNTRY_CODE', '57'),

    'drivers' => [
        'log' => LogChannel::class,
        'twilio_sms' => TwilioSmsChannel::class,
        'twilio_whatsapp' => TwilioWhatsAppChannel::class,
        'whatsapp_cloud' => WhatsAppCloudChannel::class,
    ],

    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_TOKEN'),
        'sms_from' => env('TWILIO_SMS_FROM'),
        'whatsapp_from' => env('TWILIO_WHATSAPP_FROM'),
    ],

    'whatsapp_cloud' => [
        'token' => env('WHATSAPP_CLOUD_TOKEN'),
        'phone_id' => env('WHATSAPP_CLOUD_PHONE_ID'),
        'version' => env('WHATSAPP_CLOUD_VERSION', 'v20.0'),
    ],
];
