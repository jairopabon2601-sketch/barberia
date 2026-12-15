<?php

namespace App\Notifications;

interface NotificationChannel
{
    /** Nombre corto guardado en notifications_log (log, whatsapp, sms...). */
    public function name(): string;

    /**
     * Envía el mensaje o lanza una excepción si falla.
     *
     * Los canales de WhatsApp no mandan $message: mandan la plantilla aprobada
     * que corresponde a $type (ver config/notifications.php) con $params como
     * variables {{1}}, {{2}}... en ese orden. SMS y log mandan $message.
     *
     * @param  list<string>  $params
     */
    public function send(string $to, string $message, string $type = '', array $params = []): void;
}
