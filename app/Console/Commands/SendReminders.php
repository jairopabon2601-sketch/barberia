<?php

namespace App\Console\Commands;

use App\Services\ReminderService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('citas:recordatorios')]
#[Description('Envía los recordatorios previos a las citas')]
class SendReminders extends Command
{
    public function handle(ReminderService $reminders): int
    {
        $this->info('Recordatorios enviados: '.$reminders->sendDue());

        return self::SUCCESS;
    }
}
