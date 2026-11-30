<?php

use App\Enums\AppointmentStatus;
use App\Enums\ContingencyType;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\Customer;
use App\Models\Service;
use App\Models\User;
use App\Services\ContingencyService;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-02 10:00');
    app(ScheduleService::class)->saveWeek(null, [3 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']], 4 => [['start' => '09:00', 'end' => '13:00']]]);
    $this->user = User::factory()->create();
    $this->barber = Barber::factory()->create(['user_id' => $this->user->id, 'name' => 'Carlos']);
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->panel = fn () => Livewire::actingAs($this->user)->test('pages::panel');
    $this->cita = function (string $t, string $day = '2026-12-02') {
        $a = Appointment::factory()->at("$day $t")->create(['barber_id' => $this->barber->id, 'customer_id' => Customer::factory()->create()->id]);
        $a->services()->create(['service_id' => $this->corte->id, 'name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);

        return $a;
    };
});

afterEach(fn () => Carbon::setTestNow());

it('pausa desde el panel, muestra el estado y reanuda corriendo los turnos', function () {
    $a = ($this->cita)('10:00');
    ($this->panel)()
        ->assertSee('Contingencia')->assertSeeHtml('data-test="open-pause"')
        ->set('contingencyReason', 'Llamada')->call('pause')
        ->assertSeeHtml('data-kind="paused"')->assertSee('Pausa activa desde las 10:00 am')->assertSeeHtml('data-test="resume"');

    expect(Contingency::firstOrFail()->reason)->toBe('Llamada');

    Carbon::setTestNow('2026-12-02 10:20');
    ($this->panel)()->call('resume')->assertSeeHtml('data-test="open-pause"');
    expect($a->fresh()->starts_at->format('H:i'))->toBe('10:20')->and(Contingency::first()->ends_at)->not->toBeNull();
});

it('pospone desde el panel y avisa a los afectados', function () {
    $a = ($this->cita)('10:10');
    ($this->panel)()->set('postponeMinutes', 30)->set('contingencyReason', 'Máquina')->call('postpone')->assertHasNoErrors();
    expect($a->fresh()->status)->toBe(AppointmentStatus::Postponed)->and($a->fresh()->starts_at->format('H:i'))->toBe('10:30')
        ->and(Contingency::first()->type)->toBe(ContingencyType::Postpone);
});

it('valida el retraso al posponer', function () {
    ($this->panel)()->set('postponeMinutes', 2)->call('postpone')->assertHasErrors('postponeMinutes');
    expect(Contingency::count())->toBe(0);
});

it('cancela el día mostrando antes cuántos turnos se cancelan', function () {
    $a = ($this->cita)('11:00');
    ($this->cita)('15:00');
    ($this->cita)('11:00', '2026-12-03');
    $panel = ($this->panel)()->assertSet('cancelDayWhen', 'today');
    expect($panel->get('cancelDayCount'))->toBe(2);

    $panel->set('cancelDayWhen', 'tomorrow');
    expect($panel->get('cancelDayCount'))->toBe(1);

    $panel->set('cancelDayWhen', 'today')->set('contingencyReason', 'Duelo')->call('cancelDay');
    expect($a->fresh()->status)->toBe(AppointmentStatus::Canceled)->and($a->fresh()->cancel_reason)->toBe('Duelo');
});

it('no deja iniciar otra contingencia si ya hay una activa y oculta los botones', function () {
    app(ContingencyService::class)->postpone($this->barber, 60, null, now());
    ($this->panel)()->assertSeeHtml('data-test="contingency-active"')->assertDontSeeHtml('data-test="open-pause"')
        ->call('pause')->assertSee('Pospuesto hasta las 11:00 am');
    expect(Contingency::count())->toBe(1);
});

it('un barbero no puede pausar a otro manipulando el id', function () {
    $other = Barber::factory()->create();
    ($this->panel)()->set('barberId', $other->id)->call('pause');
    expect(Contingency::where('barber_id', $other->id)->count())->toBe(0);
});

it('el cliente ve su turno pospuesto, lo confirma o elige otra hora', function () {
    $a = ($this->cita)('10:10');
    app(ContingencyService::class)->postpone($this->barber, 30, null, now());

    Livewire::test('pages::booking-manage', ['appointment' => $a])
        ->assertSee('Tu turno se movió')->assertSee('10:30 am')->assertSee('Me sirve, confirmar')
        ->call('confirmPostponed')->assertSee('Confirmaste tu nuevo horario')->assertSee('¡Turno confirmado!');
    expect($a->fresh()->status)->toBe(AppointmentStatus::Scheduled);

    $b = ($this->cita)('11:00');
    $b->update(['status' => AppointmentStatus::Postponed]);
    Livewire::test('pages::booking-manage', ['appointment' => $b])->call('startReschedule')->call('selectDate', '2026-12-03')->call('selectTime', '09:00')->call('confirmReschedule')->assertHasNoErrors();
    expect($b->fresh()->starts_at->format('Y-m-d H:i'))->toBe('2026-12-03 09:00')->and($b->fresh()->status)->toBe(AppointmentStatus::Scheduled);
});

it('el cliente de un día cancelado reprograma desde su enlace', function () {
    $a = ($this->cita)('11:00');
    app(ContingencyService::class)->cancelDay($this->barber, today(), null, now());

    $component = Livewire::test('pages::booking-manage', ['appointment' => $a->fresh()])
        ->assertSee('Turno cancelado')->assertSee('Elegir nueva hora')
        ->call('startReschedule')->call('selectDate', '2026-12-03')->call('selectTime', '09:00')->call('confirmRebook')->assertHasNoErrors();

    $new = Appointment::where('status', 'agendado')->firstOrFail();
    expect($new->starts_at->format('Y-m-d H:i'))->toBe('2026-12-03 09:00')->and($component->effects['redirect'])->toContain('/reserva/'.$new->id);
});

it('un turno cancelado por el cliente no ofrece reprogramar', function () {
    $a = ($this->cita)('15:00');
    $a->update(['status' => AppointmentStatus::Canceled, 'canceled_by' => 'cliente']);
    Livewire::test('pages::booking-manage', ['appointment' => $a])->assertSee('Turno cancelado')->assertDontSee('Elegir nueva hora');
});
