<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $type
 * @property string $channel
 * @property string $recipient
 * @property string $message
 * @property list<string>|null $template_params
 * @property string $status
 * @property string|null $error
 * @property int|null $appointment_id
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 */
#[Fillable(['type', 'channel', 'recipient', 'message', 'template_params', 'status', 'error', 'appointment_id', 'sent_at'])]
class NotificationLog extends Model
{
    protected $table = 'notifications_log';

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'template_params' => 'array'];
    }
}
