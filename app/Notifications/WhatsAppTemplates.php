<?php

namespace App\Notifications;

use RuntimeException;

/**
 * Plantillas de WhatsApp por tipo de mensaje. Meta solo deja mandar texto libre
 * si el cliente escribió en las últimas 24 horas; los mensajes que inicia la
 * barbería tienen que ir como plantilla aprobada.
 */
final class WhatsAppTemplates
{
    /** Nombre de la plantilla en Meta (WhatsApp Cloud) para el tipo de mensaje. */
    public static function metaName(string $type): string
    {
        return self::get($type, 'meta', 'WHATSAPP_TPL_');
    }

    /** Content SID (HX...) de la plantilla en Twilio para el tipo de mensaje. */
    public static function twilioSid(string $type): string
    {
        return self::get($type, 'twilio', 'TWILIO_TPL_');
    }

    public static function language(): string
    {
        return (string) config('notifications.template_language', 'es');
    }

    private static function get(string $type, string $provider, string $envPrefix): string
    {
        $value = config("notifications.templates.{$type}.{$provider}");
        if (! is_string($value) || trim($value) === '') {
            $env = $envPrefix.strtoupper($type);

            throw new RuntimeException("Falta la plantilla de WhatsApp para el mensaje \"{$type}\": configura {$env} en .env con una plantilla aprobada.");
        }

        return trim($value);
    }
}
