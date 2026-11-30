<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\GapOpening;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Models\User;
use App\Services\GapService;
use App\Services\QueueService;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-02 10:00');
    app(ScheduleService::class)->saveWeek(null, [3 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']]]);
    $this->user = User::factory()->create(['name' => 'Carlos']);
    $this->barber = Barber::factory()->create(['user_id' => $this->user->id, 'name' => 'Carlos']);
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->cejas = Service::factory()->create(['name' => 'Cejas', 'duration_minutes' => 10, 'price' => 5000]);
    $this->panel = fn () => Livewire::actingAs($this->user)->test('pages::panel');
    $this->cita = fn (string $t, string $name = 'Ana', ?Barber $b = null) => tap(Appointment::factory()->at("2026-12-02 $t")->create(['barber_id' => ($b ?? $this->barber)->id, 'customer_id' => Customer::factory()->create(['name' => $name])->id]), fn ($a) => $a->services()->create(['service_id' => $this->corte->id, 'name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]));
});

afterEach(fn () => Carbon::setTestNow());

it('muestra el panel al barbero y se actualiza solo (polling)', function () {
    $this->actingAs($this->user)->get(route('dashboard'))->assertOk()->assertSee('Hola, Carlos')->assertSee('wire:poll', false);
});

it('un usuario sin perfil de barbero ve un aviso', function () {
    Livewire::actingAs(User::factory()->create())->test('pages::panel')->assertSee('Sin perfil de barbero');
});

it('un barbero no puede ver el panel de otro manipulando el id', function () {
    $other = Barber::factory()->create(['name' => 'Otro']);
    ($this->cita)('11:00', 'Cliente ajeno', $other);
    ($this->panel)()->set('barberId', $other->id)->assertSee('Sin perfil de barbero')->assertDontSee('Cliente ajeno');
});

it('el administrador puede ver el panel de cualquier barbero', function () {
    $admin = User::factory()->admin()->create();
    Barber::factory()->create(['user_id' => $admin->id, 'name' => 'Dueño']);
    ($this->cita)('11:00', 'Cliente de Carlos');
    Livewire::actingAs($admin)->test('pages::panel')->set('barberId', $this->barber->id)->assertSee('Cliente de Carlos');
});

it('propone la cita de la hora y permite atender y finalizar con el valor cobrado', function () {
    $a = ($this->cita)('10:00', 'Ana');
    ($this->panel)()
        ->assertSeeHtml('data-kind="cita"')->assertSee('Ana')
        ->call('attend', $a->id)->assertSeeHtml('data-kind="serving"')
        ->call('openFinish', $a->id)->assertSet('finishAmount', 20000)
        ->set('finishAmount', 18000)->call('finish')->assertHasNoErrors()
        ->assertSeeHtml('data-kind="none"');

    $a->refresh();
    expect($a->status)->toBe(AppointmentStatus::Completed)->and($a->amount_charged)->toBe(18000);
});

it('las estadísticas cuentan lo atendido y cobrado hoy', function () {
    $a = ($this->cita)('10:00');
    ($this->panel)()->call('attend', $a->id)->set('finishId', $a->id)->set('finishAmount', 15000)->call('finish')
        ->assertSeeHtml('data-test="stat-count">1<')->assertSee('$15.000');
});

it('pasada la tolerancia pregunta si llegó y permite marcar que no llegó', function () {
    $a = ($this->cita)('09:40'); // 20 min de retraso, tolerancia 10
    ($this->panel)()->assertSee('¿Llegó?')->call('noShow', $a->id);
    expect($a->fresh()->status)->toBe(AppointmentStatus::NoShow);
});

it('no deja marcar no llegó dentro de la tolerancia y avisa', function () {
    $a = ($this->cita)('09:55');
    ($this->panel)()->call('noShow', $a->id);
    expect($a->fresh()->status)->toBe(AppointmentStatus::Scheduled);
});

it('anota a alguien en la fila desde el panel', function () {
    ($this->panel)()
        ->set('joinName', 'Pedro')->set('joinServices', [(string) $this->corte->id, (string) $this->cejas->id])
        ->call('join')->assertHasNoErrors()->assertSee('Pedro');
    $e = Appointment::where('type', 'fila')->firstOrFail();
    expect($e->barber_id)->toBe($this->barber->id)->and($e->durationMinutes())->toBe(30)->and($e->customer->phone)->toBeNull();
});

it('valida el nombre, los servicios y el WhatsApp al anotar', function () {
    ($this->panel)()->set('joinName', '')->set('joinServices', [])->set('joinPhone', 'abc')->call('join')
        ->assertHasErrors(['joinName', 'joinServices', 'joinPhone']);
    expect(Appointment::count())->toBe(0);
});

it('con WhatsApp avisa la posición y hora estimada', function () {
    ($this->panel)()->set('joinName', 'Pedro')->set('joinPhone', '300 123 4567')->set('joinServices', [(string) $this->corte->id])->call('join');
    expect(NotificationLog::where('type', 'fila_anotado')->where('recipient', '3001234567')->exists())->toBeTrue();
});

it('al terminar a uno propone al siguiente de la fila', function () {
    $q = app(QueueService::class);
    $a = $q->join(['name' => 'A'], [$this->corte->id], $this->barber);
    $b = $q->join(['name' => 'B'], [$this->corte->id], $this->barber);
    ($this->panel)()->assertSee('Siguiente de la fila')->call('attend', $a->id)->assertSee('Atendiendo')
        ->set('finishId', $a->id)->set('finishAmount', 20000)->call('finish')
        ->assertSeeHtml('data-kind="fila"')->assertSee('B');
});

it('si nadie cabe antes de la cita lo indica y permite atender igual', function () {
    ($this->cita)('10:20', 'Cita de las 10:20');
    $e = app(QueueService::class)->join(['name' => 'Largo'], [$this->corte->id, $this->cejas->id], $this->barber);
    ($this->panel)()->assertSee('Nadie de la fila cabe')->assertSee('Atender igual')->call('attend', $e->id)->assertSee('Atendiendo');
});

it('libera un cupo con motivo y avisa al cliente', function () {
    $a = ($this->cita)('11:00');
    $a->customer->update(['phone' => '3001234567']);
    ($this->panel)()->call('openCancel', $a->id)->assertSet('cancelNotify', true)
        ->set('cancelReason', 'Cierre temprano')->call('cancel');
    $a->refresh();
    expect($a->status)->toBe(AppointmentStatus::Canceled)->and($a->canceled_by)->toBe('barbero')->and($a->cancel_reason)->toBe('Cierre temprano')
        ->and(NotificationLog::where('type', 'cita_cancelada')->count())->toBe(1);
});

it('libera un cupo sin avisar si se desmarca', function () {
    $a = ($this->cita)('11:00');
    $a->customer->update(['phone' => '3001234567']);
    ($this->panel)()->call('openCancel', $a->id)->set('cancelNotify', false)->call('cancel');
    expect(NotificationLog::count())->toBe(0);
});

it('no permite tocar citas de otro barbero', function () {
    $other = Barber::factory()->create();
    $a = ($this->cita)('11:00', 'Ajena', $other);
    ($this->panel)()->call('attend', $a->id)->assertStatus(404);
    ($this->panel)()->call('openCancel', $a->id)->assertStatus(404);
    expect($a->fresh()->status)->toBe(AppointmentStatus::Scheduled);
});

it('abre un hueco libre y luego lo cierra', function () {
    ($this->cita)('10:30');
    ($this->cita)('11:30');
    $panel = ($this->panel)()->assertSee('Huecos libres')->assertSee('Abrir a la web');
    $gap = collect(app(GapService::class)->freeIntervals($this->barber))->first();

    $panel->call('openGap', $gap['start']->toIso8601String(), $gap['end']->toIso8601String());
    $opening = GapOpening::firstOrFail();
    expect($opening->barber_id)->toBe($this->barber->id)->and($opening->closed_at)->toBeNull();

    $panel->assertSee('abierto en la web')->call('closeGap', $opening->id);
    expect($opening->fresh()->closed_at)->not->toBeNull();
});
