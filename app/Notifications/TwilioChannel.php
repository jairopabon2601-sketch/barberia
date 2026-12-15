<?php

namespace App\Notifications;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** SMS (texto libre) o WhatsApp (plantilla aprobada) por la API REST de Twilio. */
class TwilioChannel implements NotificationChannel
{
    public function __construct(private readonly bool $whatsapp = false) {}

    public function name(): string
    {
        return $this->whatsapp ? 'twilio_whatsapp' : 'twilio_sms';
    }

    /** @param list<string> $params */
    public function send(string $to, string $message, string $type = '', array $params = []): void
    {
        $sid = config('notifications.twilio.sid');
        $token = config('notifications.twilio.token');
        $from = config($this->whatsapp ? 'notifications.twilio.whatsapp_from' : 'notifications.twilio.sms_from');
        if (! $sid || ! $token || ! $from) {
            throw new RuntimeException('Twilio no está configurado: revisa TWILIO_SID, TWILIO_TOKEN y '.($this->whatsapp ? 'TWILIO_WHATSAPP_FROM' : 'TWILIO_SMS_FROM').' en .env.');
        }

        $number = PhoneFormatter::e164($to);
        $prefix = $this->whatsapp ? 'whatsapp:' : '';

        $payload = [
            'To' => $prefix.$number,
            'From' => str_starts_with($from, $prefix) ? $from : $prefix.$from,
        ];
        if ($this->whatsapp) {
            // WhatsApp: plantilla aprobada (Content API) con variables {{1}}, {{2}}...
            $payload['ContentSid'] = WhatsAppTemplates::twilioSid($type);
            if ($params !== []) {
                $variables = [];
                foreach (array_values($params) as $i => $p) {
                    $variables[(string) ($i + 1)] = $p;
                }
                $payload['ContentVariables'] = (string) json_encode($variables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        } else {
            $payload['Body'] = $message;
        }

        $response = Http::asForm()->withBasicAuth($sid, $token)->timeout(15)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", $payload);

        if ($response->failed()) {
            throw new RuntimeException('Twilio rechazó el mensaje ('.$response->status().'): '.($response->json('message') ?? $response->body()));
        }
    }
}
