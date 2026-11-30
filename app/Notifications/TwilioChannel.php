<?php

namespace App\Notifications;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** SMS o WhatsApp por la API REST de Twilio. */
class TwilioChannel implements NotificationChannel
{
    public function __construct(private readonly bool $whatsapp = false) {}

    public function name(): string
    {
        return $this->whatsapp ? 'twilio_whatsapp' : 'twilio_sms';
    }

    public function send(string $to, string $message): void
    {
        $sid = config('notifications.twilio.sid');
        $token = config('notifications.twilio.token');
        $from = config($this->whatsapp ? 'notifications.twilio.whatsapp_from' : 'notifications.twilio.sms_from');
        if (! $sid || ! $token || ! $from) {
            throw new RuntimeException('Twilio no está configurado: revisa TWILIO_SID, TWILIO_TOKEN y '.($this->whatsapp ? 'TWILIO_WHATSAPP_FROM' : 'TWILIO_SMS_FROM').' en .env.');
        }

        $number = PhoneFormatter::e164($to);
        $prefix = $this->whatsapp ? 'whatsapp:' : '';

        $response = Http::asForm()->withBasicAuth($sid, $token)->timeout(15)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", [
                'To' => $prefix.$number,
                'From' => str_starts_with($from, $prefix) ? $from : $prefix.$from,
                'Body' => $message,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Twilio rechazó el mensaje ('.$response->status().'): '.($response->json('message') ?? $response->body()));
        }
    }
}
