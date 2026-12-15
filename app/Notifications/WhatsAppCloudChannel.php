<?php

namespace App\Notifications;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** WhatsApp Business Cloud API de Meta, con plantillas aprobadas. */
class WhatsAppCloudChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'whatsapp_cloud';
    }

    /** @param list<string> $params */
    public function send(string $to, string $message, string $type = '', array $params = []): void
    {
        $token = config('notifications.whatsapp_cloud.token');
        $phoneId = config('notifications.whatsapp_cloud.phone_id');
        $version = config('notifications.whatsapp_cloud.version', 'v20.0');
        if (! $token || ! $phoneId) {
            throw new RuntimeException('WhatsApp Cloud no está configurado: revisa WHATSAPP_CLOUD_TOKEN y WHATSAPP_CLOUD_PHONE_ID en .env.');
        }

        $template = [
            'name' => WhatsAppTemplates::metaName($type),
            'language' => ['code' => WhatsAppTemplates::language()],
        ];
        if ($params !== []) {
            $template['components'] = [[
                'type' => 'body',
                'parameters' => array_map(fn (string $p) => ['type' => 'text', 'text' => $p], array_values($params)),
            ]];
        }

        $response = Http::withToken($token)->timeout(15)
            ->post("https://graph.facebook.com/{$version}/{$phoneId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => ltrim(PhoneFormatter::e164($to), '+'),
                'type' => 'template',
                'template' => $template,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('WhatsApp Cloud rechazó el mensaje ('.$response->status().'): '.($response->json('error.message') ?? $response->body()));
        }
    }
}
