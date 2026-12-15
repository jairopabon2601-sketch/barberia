<?php

namespace App\Notifications;

use App\Jobs\SendNotification;
use App\Models\Appointment;
use App\Models\NotificationLog;
use InvalidArgumentException;

/**
 * Punto único para mandar mensajes al cliente: registra en notifications_log y
 * encola el envío por el canal configurado.
 */
class Notifier
{
    public function channel(): NotificationChannel
    {
        $driver = config('notifications.driver');
        $factory = config("notifications.drivers.$driver");
        if (! $factory) {
            throw new InvalidArgumentException("Driver de notificaciones desconocido: {$driver}");
        }

        return app($factory);
    }

    /**
     * @param  list<string>  $params  variables de la plantilla de WhatsApp, en el orden {{1}}, {{2}}...
     */
    public function send(string $type, ?string $phone, string $message, ?Appointment $appointment = null, array $params = []): ?NotificationLog
    {
        if (! $phone) {
            return null; // el cliente no dejó teléfono/WhatsApp
        }

        $log = NotificationLog::create([
            'type' => $type,
            'channel' => $this->channel()->name(),
            'recipient' => $phone,
            'message' => $message,
            'template_params' => array_values(array_map('strval', $params)),
            'status' => 'pendiente',
            'appointment_id' => $appointment?->id,
        ]);

        SendNotification::dispatch($log->id)->afterCommit();

        return $log;
    }
}
