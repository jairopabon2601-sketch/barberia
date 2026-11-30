<?php

namespace App\Notifications;

use InvalidArgumentException;

class PhoneFormatter
{
    /** Celular guardado como 10 dígitos → E.164 con el indicativo del país (por defecto 57). */
    public static function e164(string $phone, ?string $countryCode = null): string
    {
        $cc = $countryCode ?? config('notifications.country_code', '57');
        $digits = preg_replace('/\D+/', '', $phone);

        if (strlen($digits) === 10) {
            $digits = $cc.$digits;
        }
        if (strlen($digits) < 11 || strlen($digits) > 15) {
            throw new InvalidArgumentException("Número de teléfono no válido: {$phone}");
        }

        return '+'.$digits;
    }
}
