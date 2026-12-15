<?php

use App\Enums\WaitlistSlot;
use App\Enums\WaitlistStatus;
use App\Exceptions\BookingRuleException;
use App\Models\Barber;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Models\WaitlistEntry;
use App\Notifications\NotificationChannel;
use App\Notifications\Notifier;
use App\Services\WaitlistService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\ScheduleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

afterEach(fn () => Carbon::setTestNow());

describe('notificaciones', function () {
    it('el driver log registra el mensaje y lo marca enviado', function () {
        Log::spy();
        $log = app(Notifier::class)->send('prueba', '3001234567', 'Hola');
        expect($log->fresh()->status)->toBe('enviado')->and($log->fresh()->sent_at)->not->toBeNull();
        Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains($m, '3001234567') && str_contains($m, 'Hola'));
    });

    it('no envía nada si el cliente no dejó teléfono', function () {
        expect(app(Notifier::class)->send('prueba', null, 'Hola'))->toBeNull()
            ->and(NotificationLog::count())->toBe(0);
    });

    it('falla con un driver desconocido', function () {
        config(['notifications.driver' => 'inexistente']);
        app(Notifier::class)->send('prueba', '3001234567', 'Hola');
    })->throws(InvalidArgumentException::class);

    it('marca como fallido y guarda el error si el canal falla', function () {
        config(['notifications.drivers.roto' => get_class(new class implements NotificationChannel
        {
            public function name(): string
            {
                return 'roto';
            }

            public function send(string $to, string $message, string $type = '', array $params = []): void
            {
                throw new RuntimeException('proveedor caído');
            }
        }), 'notifications.driver' => 'roto']);

        try {
            app(Notifier::class)->send('prueba', '3001234567', 'Hola');
        } catch (RuntimeException) {
        }

        $log = NotificationLog::firstOrFail();
        expect($log->status)->toBe('fallido')->and($log->error)->toBe('proveedor caído');
    });
});

describe('lista de espera', function () {
    beforeEach(function () {
        Carbon::setTestNow('2026-12-01 08:00');
        $this->seed(ScheduleSeeder::class);
        Barber::factory()->create();
        $this->corte = Service::factory()->create(['duration_minutes' => 20]);
        $this->svc = app(WaitlistService::class);
        $this->now = CarbonImmutable::parse('2026-12-01 08:00');
    });

    it('rechaza días cerrados y fuera de la ventana', function (string $date) {
        $this->svc->join(['name' => 'A', 'phone' => '3001234567'], [$this->corte->id], CarbonImmutable::parse($date), WaitlistSlot::Any, $this->now);
    })->with(['domingo' => '2026-12-06', 'muy lejano' => '2027-03-01', 'pasado' => '2026-11-20'])
        ->throws(BookingRuleException::class);

    it('rechaza servicios inválidos', function () {
        $this->svc->join(['name' => 'A', 'phone' => '3001234567'], [9999], CarbonImmutable::parse('2026-12-02'), WaitlistSlot::Any, $this->now);
    })->throws(BookingRuleException::class);

    it('las franjas filtran por hora', function () {
        expect(WaitlistSlot::Morning->matches(CarbonImmutable::parse('2026-12-02 11:50')))->toBeTrue()
            ->and(WaitlistSlot::Morning->matches(CarbonImmutable::parse('2026-12-02 12:00')))->toBeFalse()
            ->and(WaitlistSlot::Afternoon->matches(CarbonImmutable::parse('2026-12-02 12:00')))->toBeTrue()
            ->and(WaitlistSlot::Any->matches(CarbonImmutable::parse('2026-12-02 07:00')))->toBeTrue();
    });

    it('vence las inscripciones al terminar su día', function () {
        $mk = fn (string $date) => WaitlistEntry::create(['name' => 'A', 'phone' => '3001234567', 'date' => $date, 'slot' => 'cualquiera', 'service_ids' => [1], 'duration_minutes' => 20, 'status' => WaitlistStatus::Waiting]);
        $today = $mk('2026-12-01');
        $past = $mk('2026-11-30');

        expect($this->svc->expire($this->now))->toBe(1)
            ->and($past->fresh()->status)->toBe(WaitlistStatus::Expired)
            ->and($today->fresh()->status)->toBe(WaitlistStatus::Waiting);

        Carbon::setTestNow('2026-12-02 00:06');
        expect($this->svc->expire())->toBe(1)->and($today->fresh()->status)->toBe(WaitlistStatus::Expired);
    });

    it('el scope active ignora las vencidas por fecha aunque no se haya corrido el comando', function () {
        WaitlistEntry::create(['name' => 'A', 'phone' => '3001234567', 'date' => '2026-11-30', 'slot' => 'cualquiera', 'service_ids' => [1], 'duration_minutes' => 20, 'status' => WaitlistStatus::Waiting]);
        expect(WaitlistEntry::active()->count())->toBe(0);
    });

    it('el comando waitlist:expire está programado y funciona', function () {
        $this->artisan('waitlist:expire')->assertSuccessful();
        $scheduled = collect(app(Schedule::class)->events())->contains(fn ($e) => str_contains($e->command, 'waitlist:expire'));
        expect($scheduled)->toBeTrue();
    });
});
