<?php

namespace App\Console\Commands;

use App\Services\WaitlistService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('waitlist:expire')]
#[Description('Vence las inscripciones de lista de espera de días ya terminados')]
class ExpireWaitlist extends Command
{
    public function handle(WaitlistService $waitlist): int
    {
        $this->info('Inscripciones vencidas: '.$waitlist->expire());

        return self::SUCCESS;
    }
}
