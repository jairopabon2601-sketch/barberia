<?php

namespace App\Jobs;

use App\Models\NotificationLog;
use App\Notifications\Notifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SendNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $logId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(Notifier $notifier): void
    {
        $log = NotificationLog::find($this->logId);
        if (! $log || $log->status === 'enviado') {
            return;
        }

        $channel = $notifier->channel();
        try {
            $channel->send($log->recipient, $log->message, $log->type, $log->template_params ?? []);
        } catch (Throwable $e) {
            $log->update(['status' => 'fallido', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }

        $log->update(['status' => 'enviado', 'error' => null, 'sent_at' => now()]);
    }
}
