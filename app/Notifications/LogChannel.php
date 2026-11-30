<?php

namespace App\Notifications;

use Illuminate\Support\Facades\Log;

class LogChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'log';
    }

    public function send(string $to, string $message): void
    {
        Log::info("[mensaje a {$to}] {$message}");
    }
}
