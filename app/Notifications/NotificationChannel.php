<?php

namespace App\Notifications;

interface NotificationChannel
{
    /** Nombre corto guardado en notifications_log (log, whatsapp, sms...). */
    public function name(): string;

    /** Envía el mensaje o lanza una excepción si falla. */
    public function send(string $to, string $message): void;
}
