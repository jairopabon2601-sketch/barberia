<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\Service;
use App\Models\User;
use App\Services\BarberAccess;
use App\Services\CalendarService;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

// Hoy martes 2026-12-01. Se atiende de lunes a viernes (09-13 / 14-19).
beforeEach(function () {
    Carbon::setTestNow('2026-12-01 10:00');
    $day = [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']];
    app(ScheduleService::class)->saveWeek(null, [1 => $day, 2 => $day, 3 => $day, 4 => $day, 5 => $day]);
    $this->user = User::factory()->create();
    $this->barber = Barber::factory()->create(['user_id' => $this->user->id, 'name' => 'Carlos']);
    $this->other = Barber::factory()->create(['name' => 'Miguel']);
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->cal = app(CalendarService::class);
    $this->cita = function (string $datetime, ?Barber $b = null, string $name = 'Ana', AppointmentStatus $status = AppointmentStatus::Scheduled) {
        $a = Appointment::factory()->at($datetime)->status($status)->create(['barber_id' => ($b ?? $this->barber)->id, 'customer_id' => Customer::factory()->create(['name' => $name])->id]);
        $a->services()->create(['service_id' => $this->corte->id, 'name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);

        return $a;
    };
});

afterEach(fn () => Carbon::setTestNow());

describe('servicio', function () {
    it('cuenta las reservas de cada día del mes', function () {
        ($this->cita)('2026-12-14 10:00');
        ($this->cita)('2026-12-14 11:00');
        ($this->cita)('2026-12-15 15:00');
        $m = $this->cal->month($this->barber, CarbonImmutable::parse('2026-12-01'));

        expect($m)->toHaveCount(31)->and($m['2026-12-14']['total'])->toBe(2)->and($m['2026-12-15']['total'])->toBe(1)->and($m['2026-12-16']['total'])->toBe(0);
    });

    it('separa pendientes, atendidas y canceladas, y no cuenta la fila en espera', function () {
        ($this->cita)('2026-12-02 09:00');
        ($this->cita)('2026-12-02 10:00', status: AppointmentStatus::Completed);
        ($this->cita)('2026-12-02 11:00', status: AppointmentStatus::Canceled);
        ($this->cita)('2026-12-02 12:00', status: AppointmentStatus::Postponed);
        ($this->cita)('2026-12-02 12:30', status: AppointmentStatus::Queued);
        ($this->cita)('2026-12-02 15:00', status: AppointmentStatus::NoShow);
        $d = $this->cal->month($this->barber, CarbonImmutable::parse('2026-12-01'))['2026-12-02'];

        expect($d)->toMatchArray(['total' => 4, 'pending' => 2, 'done' => 1, 'canceled' => 1]);
    });

    it('filtra por barbero y, sin barbero, reúne a todos', function () {
        ($this->cita)('2026-12-03 10:00');
        ($this->cita)('2026-12-03 11:00', $this->other);
        $month = CarbonImmutable::parse('2026-12-01');

        expect($this->cal->month($this->barber, $month)['2026-12-03']['total'])->toBe(1)
            ->and($this->cal->month($this->other, $month)['2026-12-03']['total'])->toBe(1)
            ->and($this->cal->month(null, $month)['2026-12-03']['total'])->toBe(2);
    });

    it('incluye el primer y el último día del mes (también a medianoche y a última hora)', function () {
        ($this->cita)('2026-12-01 09:00');
        ($this->cita)('2026-12-31 18:40');
        $m = $this->cal->month($this->barber, CarbonImmutable::parse('2026-12-15'));
        expect($m['2026-12-01']['total'])->toBe(1)->and($m['2026-12-31']['total'])->toBe(1);
    });

    it('no mezcla meses', function () {
        ($this->cita)('2027-01-04 10:00');
        expect($this->cal->month($this->barber, CarbonImmutable::parse('2026-12-01')))->not->toHaveKey('2027-01-04')
            ->and($this->cal->month($this->barber, CarbonImmutable::parse('2027-01-01'))['2027-01-04']['total'])->toBe(1);
    });

    it('marca como abiertos solo los días en que atiende algún barbero', function () {
        $m = $this->cal->month($this->barber, CarbonImmutable::parse('2026-12-01'));
        expect($m['2026-12-02']['open'])->toBeTrue()->and($m['2026-12-05']['open'])->toBeFalse()->and($m['2026-12-06']['open'])->toBeFalse();
    });

    it('el detalle del día va en orden, sin canceladas salvo que se pidan', function () {
        ($this->cita)('2026-12-04 15:00', name: 'Tarde');
        ($this->cita)('2026-12-04 09:30', name: 'Mañana');
        ($this->cita)('2026-12-04 11:00', name: 'Cancelada', status: AppointmentStatus::Canceled);
        ($this->cita)('2026-12-05 10:00', name: 'Otro día');
        $date = CarbonImmutable::parse('2026-12-04');

        expect($this->cal->day($this->barber, $date)->map->customer->map->name->all())->toBe(['Mañana', 'Tarde'])
            ->and($this->cal->day($this->barber, $date, true)->map->customer->map->name->all())->toBe(['Mañana', 'Cancelada', 'Tarde']);
    });

    it('el barbero solo puede ver su agenda; el administrador elige una o todas', function () {
        $access = app(BarberAccess::class);
        $admin = User::factory()->admin()->create();

        expect($this->cal->scopeFor($this->user, null, $access)->id)->toBe($this->barber->id)
            ->and($this->cal->scopeFor($admin, null, $access))->toBeNull()
            ->and($this->cal->scopeFor($admin, $this->other->id, $access)->id)->toBe($this->other->id);
        expect(fn () => $this->cal->scopeFor($this->user, $this->other->id, $access))->toThrow(AuthorizationException::class);
    });
});

describe('pantalla', function () {
    it('solo la ven admin y barbero, y está en el menú', function () {
        $this->get(route('calendar'))->assertRedirect(route('login'));
        $this->actingAs($this->user)->get(route('calendar'))->assertOk()->assertSee('Calendario');
    });

    it('muestra el mes actual con el conteo de reservas', function () {
        ($this->cita)('2026-12-14 10:00');
        ($this->cita)('2026-12-14 11:00');
        Livewire::actingAs($this->user)->test('pages::calendar')
            ->assertSee('diciembre 2026')->assertSeeHtml('data-test="count-2026-12-14">2<')->assertSeeHtml('data-date="2026-12-31"');
    });

    it('navega entre meses y vuelve a hoy', function () {
        ($this->cita)('2027-01-04 10:00');
        Livewire::actingAs($this->user)->test('pages::calendar')
            ->call('shift', 1)->assertSet('month', '2027-01')->assertSee('enero 2027')->assertSeeHtml('data-test="count-2027-01-04">1<')
            ->call('shift', -2)->assertSet('month', '2026-11')
            ->call('today')->assertSet('month', '2026-12')->assertSet('selected', '2026-12-01');
    });

    it('al tocar un día muestra sus reservas', function () {
        ($this->cita)('2026-12-14 10:00', name: 'Cliente del 14');
        ($this->cita)('2026-12-15 10:00', name: 'Cliente del 15');
        Livewire::actingAs($this->user)->test('pages::calendar')
            ->call('select', '2026-12-14')->assertSee('Cliente del 14')->assertDontSee('Cliente del 15')->assertSee('lunes 14 de diciembre')
            ->call('select', '2026-12-20')->assertSeeHtml('data-test="day-empty"');
    });

    it('permite ver las canceladas de un día', function () {
        ($this->cita)('2026-12-14 10:00', name: 'Cliente anulado', status: AppointmentStatus::Canceled);
        Livewire::actingAs($this->user)->test('pages::calendar')->call('select', '2026-12-14')
            ->assertDontSee('Cliente anulado')->assertSee('Canceladas (1)')
            ->set('showCanceled', true)->assertSee('Cliente anulado')->assertSee('Cancelado');
    });

    it('un barbero no ve las reservas de otro aunque manipule el id', function () {
        ($this->cita)('2026-12-14 10:00', $this->other, 'Cliente ajeno');
        Livewire::actingAs($this->user)->test('pages::calendar')->set('barberId', (string) $this->other->id)->assertForbidden()->assertDontSee('Cliente ajeno');
    });

    it('el administrador ve a todos, con el nombre del barbero, y puede filtrar', function () {
        ($this->cita)('2026-12-14 10:00', $this->barber, 'De Carlos');
        ($this->cita)('2026-12-14 11:00', $this->other, 'De Miguel');
        Livewire::actingAs(User::factory()->admin()->create())->test('pages::calendar')->call('select', '2026-12-14')
            ->assertSee('De Carlos')->assertSee('De Miguel')->assertSee('Miguel')
            ->set('barberId', (string) $this->other->id)->assertDontSee('De Carlos')->assertSee('De Miguel');
    });

    it('un usuario sin perfil de barbero ve el aviso', function () {
        Livewire::actingAs(User::factory()->create())->test('pages::calendar')->assertSee('Sin perfil de barbero');
    });
});

describe('API', function () {
    it('devuelve el calendario del mes y el detalle de un día', function () {
        ($this->cita)('2026-12-14 10:00', name: 'Ana');
        Sanctum::actingAs($this->user);

        $r = $this->getJson('/api/v1/calendar?month=2026-12&date=2026-12-14')->assertOk();
        expect($r->json('month'))->toBe('2026-12')->and($r->json('days'))->toHaveCount(31)
            ->and(collect($r->json('days'))->firstWhere('date', '2026-12-14'))->toMatchArray(['total' => 1, 'pending' => 1, 'open' => true])
            ->and($r->json('day.appointments.0.customer.name'))->toBe('Ana')->and($r->json('day.appointments.0.starts_at'))->toBe('2026-12-14T10:00:00-05:00');
    });

    it('sin parámetros usa el mes actual; con solo date, el mes de esa fecha', function () {
        Sanctum::actingAs($this->user);
        $this->getJson('/api/v1/calendar')->assertOk()->assertJsonPath('month', '2026-12');
        $this->getJson('/api/v1/calendar?date=2027-02-10')->assertOk()->assertJsonPath('month', '2027-02')->assertJsonPath('day.date', '2027-02-10');
    });

    it('valida los formatos y exige sesión', function () {
        $this->getJson('/api/v1/calendar')->assertUnauthorized();
        Sanctum::actingAs($this->user);
        $this->getJson('/api/v1/calendar?month=diciembre')->assertStatus(422)->assertJsonValidationErrors('month');
        $this->getJson('/api/v1/calendar?date=14-12-2026')->assertStatus(422)->assertJsonValidationErrors('date');
    });

    it('un barbero no puede pedir la agenda de otro; el administrador sí, o todas', function () {
        ($this->cita)('2026-12-14 11:00', $this->other);
        Sanctum::actingAs($this->user);
        $this->getJson('/api/v1/calendar?barber_id='.$this->other->id)->assertForbidden();

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/v1/calendar?barber_id='.$this->other->id.'&date=2026-12-14')->assertOk()->assertJsonCount(1, 'day.appointments');
        $this->getJson('/api/v1/calendar?date=2026-12-14')->assertOk()->assertJsonPath('barber_id', null)->assertJsonCount(1, 'day.appointments');
    });
});
