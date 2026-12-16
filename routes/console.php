<?php

use App\Services\ContingencyService;
use App\Services\GapService;
use App\Services\QueueService;
use App\Services\WaitlistService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('waitlist:expire')->dailyAt('00:05');
Schedule::call(fn () => app(ContingencyService::class)->closeStalePauses())->name('contingencias:cerrar-pausas-abiertas')->dailyAt('00:01')->withoutOverlapping();
Schedule::call(fn () => app(QueueService::class)->closePastDays())->name('fila:cerrar-dias-anteriores')->dailyAt('00:01')->withoutOverlapping();
Schedule::call(fn () => app(QueueService::class)->notifyUpcoming())->name('fila:avisar-turno-cercano')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(GapService::class)->autoOpen())->name('huecos:apertura-automatica')->everyMinute()->withoutOverlapping();
Schedule::command('citas:recordatorios')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(WaitlistService::class)->expireOffers())->name('espera:vencer-ofertas')->everyFiveMinutes()->withoutOverlapping();
