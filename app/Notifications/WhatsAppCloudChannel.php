<?php

namespace App\Notifications;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** WhatsApp Business Cloud API de Meta. */
class WhatsAppCloudChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'whatsapp_cloud';
    }

    public function send(string $to, string $message): void
    {
        $token = config('notifications.whatsapp_cloud.token');
        $phoneId = config('notifications.whatsapp_cloud.phone_id');
        $version = config('notifications.whatsapp_cloud.version', 'v20.0');
        if (! $token || ! $phoneId) {
            throw new RuntimeException('WhatsApp Cloud no está configurado: revisa WHATSAPP_CLOUD_TOKEN y WHATSAPP_CLOUD_PHONE_ID en .env.');
        }

        $response = Http::withToken($token)->timeout(15)
            ->post("https://graph.facebook.com/{$version}/{$phoneId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => ltrim(PhoneFormatter::e164($to), '+'),
                'type' => 'text',
                'text' => ['preview_url' => true, 'body' => $message],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('WhatsApp Cloud rechazó el mensaje ('.$response->status().'): '.($response->json('error.message') ?? $response->body()));
        }
    }
}
