<?php

use App\Enums\AppointmentStatus;
use App\Exceptions\BookingRuleException;
use App\Exceptions\SlotUnavailableException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Models\WaitlistOffer;
use App\Services\AppointmentManager;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

// Hoy miércoles 2026-12-02 10:00. Se atiende lunes a viernes 09-13 y 14-19. Limpieza 5, hueco 20.
beforeEach(function () {
    Carbon::setTestNow('2026-12-02 10:00');
    $day = [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']];
    app(ScheduleService::class)->saveWeek(null, [1 => $day, 2 => $day, 3 => $day, 4 => $day, 5 => $day]);
    $this->user = User::factory()->create();
    $this->barber = Barber::factory()->create(['user_id' => $this->user->id, 'name' => 'Carlos']);
    $this->other = Barber::factory()->create(['name' => 'Miguel']);
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->svc = app(AppointmentManager::class);
    $this->now = CarbonImmutable::parse('2026-12-02 10:00');
    $this->at = fn (string $t, string $day = '2026-12-04') => CarbonImmutable::parse("$day $t");
    $this->cita = function (string $datetime, ?Barber $b = null, AppointmentStatus $status = AppointmentStatus::Scheduled, ?string $phone = null) {
        $a = Appointment::factory()->at($datetime)->status($status)->create(['barber_id' => ($b ?? $this->barber)->id, 'customer_id' => Customer::factory()->create(['name' => 'Ana', 'phone' => $phone ?? '3'.fake()->unique()->numerify('#########')])->id]);
        $a->services()->create(['service_id' => $this->corte->id, 'name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);

        return $a;
    };
    $this->starts = fn (Appointment $a) => $a->fresh()->starts_at->format('Y-m-d H:i');
});

afterEach(fn () => Carbon::setTestNow());

describe('servicio', function () {
    it('mueve la reserva a una hora libre, conservando duración y barbero', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        $this->svc->moveByBarber($a, ($this->at)('15:00'), true, $this->now);

        $f = $a->fresh();
        expect($f->starts_at->format('Y-m-d H:i'))->toBe('2026-12-04 15:00')->and($f->ends_at->format('H:i'))->toBe('15:20')
            ->and($f->barber_id)->toBe($this->barber->id)->and($f->status)->toBe(AppointmentStatus::Scheduled);
    });

    it('avisa al cliente con el aviso de cambio, y solo si se pide', function () {
        $a = ($this->cita)('2026-12-04 10:00', phone: '3001234567');
        $this->svc->moveByBarber($a, ($this->at)('15:00'), false, $this->now);
        expect(NotificationLog::count())->toBe(0);

        $this->svc->moveByBarber($a->fresh(), ($this->at)('16:00'), true, $this->now);
        $m = NotificationLog::where('type', 'cita_cambiada')->firstOrFail();
        expect($m->recipient)->toBe('3001234567')->and($m->message)->toContain('Ana')->toContain('4:00 p. m.');
    });

    it('una reserva pospuesta que se mueve queda agendada', function () {
        $a = ($this->cita)('2026-12-04 10:00', status: AppointmentStatus::Postponed);
        $this->svc->moveByBarber($a, ($this->at)('15:00'), false, $this->now);
        expect($a->fresh()->status)->toBe(AppointmentStatus::Scheduled);
    });

    it('rechaza una hora que se cruza con otra reserva y deja todo como estaba', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        ($this->cita)('2026-12-04 15:00');
        expect(fn () => $this->svc->moveByBarber($a, ($this->at)('15:00'), false, $this->now))->toThrow(SlotUnavailableException::class);
        expect(($this->starts)($a))->toBe('2026-12-04 10:00');
    });

    it('respeta el hueco libre mínimo con la reserva anterior y la siguiente', function () {
        $a = ($this->cita)('2026-12-04 09:00');
        ($this->cita)('2026-12-04 11:00'); // bloque hasta 11:25
        expect(fn () => $this->svc->moveByBarber($a, ($this->at)('11:30'), false, $this->now))->toThrow(SlotUnavailableException::class); // 5 min libres < 20
        $this->svc->moveByBarber($a, ($this->at)('11:45'), false, $this->now);                                                             // 20 libres: exacto
        expect(($this->starts)($a))->toBe('2026-12-04 11:45');
    });

    it('respeta el horario: nada fuera de hora, sábado ni cruzando el almuerzo', function (string $t, string $day) {
        $a = ($this->cita)('2026-12-04 10:00');
        $this->svc->moveByBarber($a, ($this->at)($t, $day), false, $this->now);
    })->with([['08:50', '2026-12-04'], ['12:45', '2026-12-04'], ['10:00', '2026-12-05'], ['18:40', '2026-12-04']])->throws(SlotUnavailableException::class);

    it('respeta las contingencias del barbero', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        Contingency::create(['barber_id' => $this->barber->id, 'type' => 'pausa', 'starts_at' => '2026-12-04 15:00', 'ends_at' => '2026-12-04 16:00']);
        expect(fn () => $this->svc->moveByBarber($a, ($this->at)('15:30'), false, $this->now))->toThrow(SlotUnavailableException::class);
    });

    it('no exige la anticipación mínima del cliente: se puede mover a dentro de poco', function () {
        $a = ($this->cita)('2026-12-02 15:00');
        $this->svc->moveByBarber($a, ($this->at)('10:30', '2026-12-02'), false, $this->now); // en 30 min (el cliente necesita 60)
        expect(($this->starts)($a))->toBe('2026-12-02 10:30');
    });

    it('no permite mover al pasado', function () {
        $a = ($this->cita)('2026-12-02 15:00');
        expect(fn () => $this->svc->moveByBarber($a, ($this->at)('09:30', '2026-12-02'), false, $this->now))->toThrow(SlotUnavailableException::class);
    });

    it('permite elegir una hora que solapa con la propia reserva', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        $this->svc->moveByBarber($a, ($this->at)('10:10'), false, $this->now);
        expect(($this->starts)($a))->toBe('2026-12-04 10:10');
    });

    it('solo mueve reservas agendadas o pospuestas', function (AppointmentStatus $status) {
        $a = ($this->cita)('2026-12-04 10:00', status: $status);
        $this->svc->moveByBarber($a, ($this->at)('15:00'), false, $this->now);
    })->with([AppointmentStatus::Completed, AppointmentStatus::Canceled, AppointmentStatus::NoShow, AppointmentStatus::InService])->throws(BookingRuleException::class);

    it('no mueve a alguien de la fila', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        $a->update(['type' => 'fila', 'status' => AppointmentStatus::Queued]);
        expect(fn () => $this->svc->moveByBarber($a, ($this->at)('15:00'), false, $this->now))->toThrow(BookingRuleException::class);
    });

    it('la hora que queda libre se ofrece a la lista de espera', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        WaitlistEntry::create(['name' => 'Espera', 'phone' => '3120000000', 'date' => '2026-12-04', 'slot' => 'cualquiera', 'service_ids' => [$this->corte->id], 'duration_minutes' => 20, 'status' => 'esperando']);
        $this->svc->moveByBarber($a, ($this->at)('15:00'), false, $this->now);
        expect(WaitlistOffer::firstOrFail()->slot_starts_at->format('Y-m-d H:i'))->toBe('2026-12-04 10:00');
    });

    it('las horas ofrecidas incluyen las cercanas y la propia, y excluyen lo ocupado', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        ($this->cita)('2026-12-04 15:00');
        $times = $this->svc->moveOptions($a->load('barber'), ($this->at)('00:00'), $this->now)->map->format('H:i')->all();

        expect($times)->toContain('09:00', '10:00', '10:10')->not->toContain('15:00', '15:20', '12:40', '13:00');
    });

    it('las horas ofrecidas de hoy son solo futuras y sin la anticipación del cliente', function () {
        $a = ($this->cita)('2026-12-02 16:00');
        $times = $this->svc->moveOptions($a->load('barber'), ($this->at)('00:00', '2026-12-02'), $this->now)->map->format('H:i')->all();
        expect($times)->toContain('10:10', '10:30')->not->toContain('09:50', '09:00');
    });
});

describe('desde el calendario', function () {
    it('muestra Mover y Liberar solo en reservas futuras pendientes', function () {
        $future = ($this->cita)('2026-12-04 10:00');
        $done = ($this->cita)('2026-12-04 11:00', status: AppointmentStatus::Completed);
        $past = ($this->cita)('2026-12-02 09:00');
        $c = Livewire::actingAs($this->user)->test('pages::calendar')->call('select', '2026-12-04')
            ->assertSeeHtml("data-test=\"move-{$future->id}\"")->assertDontSeeHtml("data-test=\"move-{$done->id}\"");
        $c->call('select', '2026-12-02')->assertDontSeeHtml("data-test=\"move-{$past->id}\"");
    });

    it('libera un cupo con motivo y avisa al cliente', function () {
        $a = ($this->cita)('2026-12-04 10:00', phone: '3001234567');
        Livewire::actingAs($this->user)->test('pages::calendar')->call('select', '2026-12-04')
            ->call('openRelease', $a->id)->assertSet('releaseNotify', true)->set('releaseReason', 'Cierre temprano')->call('release');

        $f = $a->fresh();
        expect($f->status)->toBe(AppointmentStatus::Canceled)->and($f->canceled_by)->toBe('barbero')->and($f->cancel_reason)->toBe('Cierre temprano')
            ->and(NotificationLog::where('type', 'cita_cancelada')->count())->toBe(1);
    });

    it('al liberar, el día se actualiza y la reserva sale de la lista', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        Livewire::actingAs($this->user)->test('pages::calendar')->call('select', '2026-12-04')->assertSee('Ana')
            ->call('openRelease', $a->id)->call('release')->assertDontSeeHtml("data-test=\"move-{$a->id}\"")->assertSeeHtml('data-test="day-empty"');
    });

    it('mueve una reserva: elige día y hora, se aplica y el calendario salta a ese día', function () {
        $a = ($this->cita)('2026-12-04 10:00', phone: '3001234567');
        $c = Livewire::actingAs($this->user)->test('pages::calendar')->call('select', '2026-12-04')
            ->call('openMove', $a->id)->assertSet('moveDate', '2026-12-04')->assertSeeHtml('data-test="move-slots"')
            ->set('moveDate', '2026-12-07')->assertSet('moveTime', null)
            ->set('moveTime', '15:00')->call('move')->assertHasNoErrors()->assertSet('selected', '2026-12-07');

        expect(($this->starts)($a))->toBe('2026-12-07 15:00')->and(NotificationLog::where('type', 'cita_cambiada')->count())->toBe(1);
        $c->assertSee('Ana');
    });

    it('mover sin avisar al cliente', function () {
        $a = ($this->cita)('2026-12-04 10:00', phone: '3001234567');
        Livewire::actingAs($this->user)->test('pages::calendar')->call('openMove', $a->id)->set('moveNotify', false)->set('moveTime', '15:00')->call('move');
        expect(NotificationLog::count())->toBe(0);
    });

    it('si la hora se ocupa mientras elegía, muestra el error y pide otra', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        $c = Livewire::actingAs($this->user)->test('pages::calendar')->call('openMove', $a->id)->set('moveTime', '15:00');
        ($this->cita)('2026-12-04 15:00');
        $c->call('move')->assertHasErrors('moveTime')->assertSet('moveTime', null);
        expect(($this->starts)($a))->toBe('2026-12-04 10:00');
    });

    it('sin hora elegida no mueve nada', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        Livewire::actingAs($this->user)->test('pages::calendar')->call('openMove', $a->id)->call('move')->assertHasErrors('moveTime');
        expect(($this->starts)($a))->toBe('2026-12-04 10:00');
    });

    it('un día sin horas libres lo indica', function () {
        $a = ($this->cita)('2026-12-04 10:00');
        Livewire::actingAs($this->user)->test('pages::calendar')->call('openMove', $a->id)->set('moveDate', '2026-12-06')->assertSeeHtml('data-test="move-none"');
    });

    it('un barbero no puede mover ni liberar reservas de otro, pero el administrador sí', function () {
        $ajena = ($this->cita)('2026-12-04 10:00', $this->other);
        Livewire::actingAs($this->user)->test('pages::calendar')->call('openMove', $ajena->id)->assertForbidden();
        Livewire::actingAs($this->user)->test('pages::calendar')->call('openRelease', $ajena->id)->assertForbidden();

        $c = Livewire::actingAs(User::factory()->admin()->create())->test('pages::calendar')->call('openMove', $ajena->id)->set('moveTime', '15:00')->call('move');
        expect(($this->starts)($ajena))->toBe('2026-12-04 15:00')->and($ajena->fresh()->barber_id)->toBe($this->other->id);
    });
});

describe('API', function () {
    it('lista las horas para mover y mueve la reserva', function () {
        Sanctum::actingAs($this->user);
        $a = ($this->cita)('2026-12-04 10:00');

        $r = $this->getJson("/api/v1/appointments/{$a->id}/slots?date=2026-12-04")->assertOk();
        expect($r->json('data'))->toContain('2026-12-04T10:10:00-05:00')->not->toContain('2026-12-04T13:00:00-05:00');

        $this->postJson("/api/v1/appointments/{$a->id}/move", ['starts_at' => '2026-12-04T15:00:00-05:00', 'notify' => false])->assertOk()
            ->assertJsonPath('data.starts_at', '2026-12-04T15:00:00-05:00')->assertJsonPath('data.status', 'agendado');
    });

    it('responde 409 si la hora no está disponible y 422 si la reserva no se puede mover', function () {
        Sanctum::actingAs($this->user);
        $a = ($this->cita)('2026-12-04 10:00');
        ($this->cita)('2026-12-04 15:00');
        $this->postJson("/api/v1/appointments/{$a->id}/move", ['starts_at' => '2026-12-04T15:00:00-05:00'])->assertStatus(409);

        $done = ($this->cita)('2026-12-04 11:00', status: AppointmentStatus::Completed);
        $this->postJson("/api/v1/appointments/{$done->id}/move", ['starts_at' => '2026-12-04T16:00:00-05:00'])->assertStatus(422);
    });

    it('valida y protege las reservas de otro barbero', function () {
        Sanctum::actingAs($this->user);
        $a = ($this->cita)('2026-12-04 10:00');
        $this->postJson("/api/v1/appointments/{$a->id}/move", [])->assertStatus(422)->assertJsonValidationErrors('starts_at');
        $this->getJson("/api/v1/appointments/{$a->id}/slots")->assertStatus(422);

        $ajena = ($this->cita)('2026-12-04 11:00', $this->other);
        $this->postJson("/api/v1/appointments/{$ajena->id}/move", ['starts_at' => '2026-12-04T15:00:00-05:00'])->assertForbidden();
        $this->getJson("/api/v1/appointments/{$ajena->id}/slots?date=2026-12-04")->assertForbidden();
    });
});
