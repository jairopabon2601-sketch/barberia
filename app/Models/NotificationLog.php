<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['type', 'channel', 'recipient', 'message', 'status', 'error', 'appointment_id', 'sent_at'])]
class NotificationLog extends Model
{
    protected $table = 'notifications_log';

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
