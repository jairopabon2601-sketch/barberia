<?php

namespace App\Notifications;

use Illuminate\Support\Facades\Log;

class LogChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'log';
    }

    /** @param list<string> $params */
    public function send(string $to, string $message, string $type = '', array $params = []): void
    {
        Log::info("[mensaje a {$to}] {$message}");
    }
}
