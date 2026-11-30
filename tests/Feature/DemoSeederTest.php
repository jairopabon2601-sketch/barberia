<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\Availability\AvailabilityService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Http;

function runDemo(): void
{
    app(DemoSeeder::class)->run();
}

it('crea barberos, clientes, historial y reservas futuras', function () {
    Carbon::setTestNow('2026-12-02 10:00'); // miércoles, abierto
    runDemo();

    expect(Barber::count())->toBe(3)->and(User::where('email', 'carlos@barberia.test')->exists())->toBeTrue()
        ->and(Customer::count())->toBeGreaterThanOrEqual(15)
        ->and(Appointment::where('status', AppointmentStatus::Completed->value)->count())->toBeGreaterThan(20)
        ->and(Appointment::where('status', AppointmentStatus::Scheduled->value)->where('starts_at', '>', now())->count())->toBeGreaterThan(5);
    Carbon::setTestNow();
});

it('cada reserva de demostración es una hora válida según el motor (sin cruces ni citas pegadas)', function () {
    Carbon::setTestNow('2026-12-02 10:00');
    runDemo();
    $engine = app(AvailabilityService::class);
    $earlier = CarbonImmutable::parse('2026-12-01 08:00'); // evita la anticipación mínima al revalidar

    $bookings = Appointment::with('barber')->where('status', AppointmentStatus::Scheduled->value)->where('type', 'cita')->where('starts_at', '>', now())->get();
    expect($bookings)->not->toBeEmpty();

    foreach ($bookings as $a) {
        $valid = $engine->isSlotValid($a->barber, $a->starts_at, $a->durationMinutes(), $earlier, false, $a->id);
        expect($valid)->toBeTrue("la cita {$a->id} ({$a->starts_at}) rompe las reglas de disponibilidad");
    }
    Carbon::setTestNow();
});

it('no manda mensajes reales: usa el canal log aunque haya otro configurado', function () {
    Carbon::setTestNow('2026-12-02 10:00');
    config(['notifications.driver' => 'twilio_sms']);
    Http::fake();
    runDemo();

    Http::assertNothingSent();
    expect(NotificationLog::where('channel', 'log')->count())->toBeGreaterThan(0)->and(NotificationLog::where('channel', '!=', 'log')->count())->toBe(0);
    Carbon::setTestNow();
});

it('si el negocio está abierto, deja gente en la fila', function () {
    Carbon::setTestNow('2026-12-02 10:00');
    runDemo();
    expect(Appointment::where('type', 'fila')->where('status', AppointmentStatus::Queued->value)->count())->toBeGreaterThan(0);
    Carbon::setTestNow();
});

it('es seguro correrlo dos veces y no corre en producción', function () {
    Carbon::setTestNow('2026-12-02 10:00');
    runDemo();
    $count = Appointment::count();
    runDemo();
    expect(Appointment::count())->toBe($count);

    $this->app['env'] = 'production';
    expect(fn () => runDemo())->toThrow(RuntimeException::class, 'producción');
    Carbon::setTestNow();
});

it('los barberos de demostración pueden entrar al panel', function () {
    Carbon::setTestNow('2026-12-02 10:00');
    runDemo();
    $this->post('/login', ['email' => 'carlos@barberia.test', 'password' => DemoSeeder::PASSWORD])->assertRedirect(route('dashboard'));
    Carbon::setTestNow();
});
