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
     | WhatsApp (twilio_whatsapp y whatsapp_cloud) no manda texto libre: manda la
     | plantilla aprobada de cada tipo de mensaje (ver 'templates' abajo). SMS y
     | log mandan el texto completo.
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

    /*
     | Plantillas de WhatsApp por tipo de mensaje. 'meta' es el nombre de la
     | plantilla aprobada en WhatsApp Manager (whatsapp_cloud) y 'twilio' su
     | Content SID HX... (twilio_whatsapp). Las variables van en el orden
     | indicado, como {{1}}, {{2}}... Sin plantilla, el mensaje queda Fallido
     | con el motivo en Mensajes.
     */
    'template_language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'es'),

    'templates' => [
        // {{1}} nombre, {{2}} fecha y hora, {{3}} servicios, {{4}} enlace
        'cita_confirmada' => ['meta' => env('WHATSAPP_TPL_CITA_CONFIRMADA', 'cita_confirmada'), 'twilio' => env('TWILIO_TPL_CITA_CONFIRMADA')],
        'cita_cambiada' => ['meta' => env('WHATSAPP_TPL_CITA_CAMBIADA', 'cita_cambiada'), 'twilio' => env('TWILIO_TPL_CITA_CAMBIADA')],
        'cita_recordatorio' => ['meta' => env('WHATSAPP_TPL_CITA_RECORDATORIO', 'cita_recordatorio'), 'twilio' => env('TWILIO_TPL_CITA_RECORDATORIO')],
        // {{1}} nombre, {{2}} fecha y hora nueva, {{3}} hora anterior, {{4}} enlace
        'cita_corrida' => ['meta' => env('WHATSAPP_TPL_CITA_CORRIDA', 'cita_corrida'), 'twilio' => env('TWILIO_TPL_CITA_CORRIDA')],
        // {{1}} nombre, {{2}} hora anterior, {{3}} fecha y hora nueva, {{4}} enlace
        'cita_pospuesta' => ['meta' => env('WHATSAPP_TPL_CITA_POSPUESTA', 'cita_pospuesta'), 'twilio' => env('TWILIO_TPL_CITA_POSPUESTA')],
        // {{1}} nombre, {{2}} fecha y hora, {{3}} enlace
        'cita_cancelada_contingencia' => ['meta' => env('WHATSAPP_TPL_CITA_CANCELADA_CONTINGENCIA', 'cita_cancelada_contingencia'), 'twilio' => env('TWILIO_TPL_CITA_CANCELADA_CONTINGENCIA')],
        'cita_cancelada' => ['meta' => env('WHATSAPP_TPL_CITA_CANCELADA', 'cita_cancelada'), 'twilio' => env('TWILIO_TPL_CITA_CANCELADA')],
        // {{1}} nombre, {{2}} puesto, {{3}} hora estimada
        'fila_anotado' => ['meta' => env('WHATSAPP_TPL_FILA_ANOTADO', 'fila_anotado'), 'twilio' => env('TWILIO_TPL_FILA_ANOTADO')],
        // {{1}} nombre, {{2}} minutos, {{3}} hora estimada
        'fila_turno_cerca' => ['meta' => env('WHATSAPP_TPL_FILA_TURNO_CERCA', 'fila_turno_cerca'), 'twilio' => env('TWILIO_TPL_FILA_TURNO_CERCA')],
        // {{1}} nombre, {{2}} fecha y hora del cupo, {{3}} enlace
        'espera_oferta' => ['meta' => env('WHATSAPP_TPL_ESPERA_OFERTA', 'espera_oferta'), 'twilio' => env('TWILIO_TPL_ESPERA_OFERTA')],
        // {{1}} nombre, {{2}} fecha y hora del cupo
        'espera_tomado' => ['meta' => env('WHATSAPP_TPL_ESPERA_TOMADO', 'espera_tomado'), 'twilio' => env('TWILIO_TPL_ESPERA_TOMADO')],
    ],
];
