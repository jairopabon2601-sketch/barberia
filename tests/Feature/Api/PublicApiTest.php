<?php

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Models\WaitlistEntry;
use App\Services\AppointmentManager;
use App\Services\ContingencyService;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

// Hoy martes 2026-12-01 08:00. Atiende miércoles 02 y jueves 03: 09-13 y 14-19.
beforeEach(function () {
    Carbon::setTestNow('2026-12-01 08:00');
    $day = [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']];
    app(ScheduleService::class)->saveWeek(null, [3 => $day, 4 => $day]);
    $this->barber = Barber::factory()->create(['name' => 'Carlos']);
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->barba = Service::factory()->create(['name' => 'Barba', 'duration_minutes' => 10, 'price' => 10000]);
    $this->book = fn (array $over = []) => $this->postJson('/api/v1/bookings', $over + ['name' => 'Ana Pérez', 'phone' => '300 123 4567', 'service_ids' => [$this->corte->id], 'starts_at' => '2026-12-02T10:00:00-05:00']);
    $this->links = fn () => ($this->book)()->assertCreated()->json('links');
});

afterEach(fn () => Carbon::setTestNow());

describe('catálogo y disponibilidad', function () {
    it('lista solo los servicios activos', function () {
        Service::factory()->inactive()->create(['name' => 'Oculto']);
        $r = $this->getJson('/api/v1/services')->assertOk();
        expect($r->json('data.*.name'))->toBe(['Corte', 'Barba'])->and($r->json('data.0'))->toMatchArray(['duration_minutes' => 20, 'price' => 20000]);
    });

    it('expone las reglas que necesita la app', function () {
        $this->getJson('/api/v1/rules')->assertOk()->assertJsonPath('data.limite_cambio_cliente', 120)->assertJsonPath('data.anticipacion_maxima', 14);
    });

    it('lista los días abiertos con indicador de horas', function () {
        $r = $this->getJson('/api/v1/availability/dates?service_ids[]='.$this->corte->id)->assertOk();
        $dates = collect($r->json('data'));
        expect($dates->pluck('date'))->toContain('2026-12-02')->not->toContain('2026-12-06')
            ->and($dates->firstWhere('date', '2026-12-02')['has_slots'])->toBeTrue()->and($r->json('duration_minutes'))->toBe(20);
    });

    it('lista las horas de un día en ISO 8601 con la zona del negocio', function () {
        $r = $this->getJson('/api/v1/availability/slots?date=2026-12-02&service_ids[]='.$this->corte->id.'&service_ids[]='.$this->barba->id)->assertOk();
        expect($r->json('data.0'))->toBe('2026-12-02T09:00:00-05:00')->and($r->json('duration_minutes'))->toBe(30);
    });

    it('valida la fecha y los servicios', function () {
        $this->getJson('/api/v1/availability/slots?service_ids[]=1')->assertStatus(422)->assertJsonValidationErrors('date');
        $this->getJson('/api/v1/availability/slots?date=2026-12-02')->assertStatus(422)->assertJsonValidationErrors('service_ids');
        $this->getJson('/api/v1/availability/slots?date=2026-12-02&service_ids[]=9999')->assertStatus(422);
    });
});

describe('reservar', function () {
    it('crea la cita y devuelve enlaces firmados', function () {
        $r = ($this->book)()->assertCreated();
        expect($r->json('data'))->toMatchArray(['status' => 'agendado', 'type' => 'cita', 'origin' => 'web', 'total' => 20000, 'starts_at' => '2026-12-02T10:00:00-05:00'])
            ->and($r->json('data.customer.phone'))->toBe('3001234567')
            ->and($r->json('data.barber.name'))->toBe('Carlos')
            ->and(array_keys($r->json('links')))->toBe(['show', 'slots', 'reschedule', 'cancel', 'confirm', 'rebook', 'web'])
            ->and($r->json('links.show'))->toContain('signature=');
        expect(NotificationLog::where('type', 'cita_confirmada')->count())->toBe(1);
    });

    it('valida nombre, celular, servicios y hora', function () {
        ($this->book)(['name' => '', 'phone' => '123', 'service_ids' => [], 'starts_at' => 'mañana'])->assertStatus(422)->assertJsonValidationErrors(['name', 'phone', 'service_ids', 'starts_at']);
        expect(Appointment::count())->toBe(0);
    });

    // Revisión, falla 5: una hora en otra zona horaria se guardaba corrida.
    it('convierte a la hora de Bogotá una hora que llega en otra zona horaria', function () {
        $r = ($this->book)(['starts_at' => '2026-12-02T15:00:00Z'])->assertCreated();
        expect($r->json('data.starts_at'))->toBe('2026-12-02T10:00:00-05:00')
            ->and(Appointment::firstOrFail()->starts_at->format('Y-m-d H:i'))->toBe('2026-12-02 10:00');
    });

    it('una hora en UTC no queda encima de otra cita', function () {
        ($this->book)(['starts_at' => '2026-12-02T15:00:00-05:00'])->assertCreated();
        ($this->book)(['name' => 'Otra', 'phone' => '3110000000', 'starts_at' => '2026-12-02T15:00:00Z'])->assertCreated();

        expect(Appointment::orderBy('starts_at')->get()->map(fn ($a) => $a->starts_at->format('H:i'))->all())->toBe(['10:00', '15:00']);
    });

    it('responde 409 si la hora ya no está disponible', function () {
        ($this->book)()->assertCreated();
        ($this->book)(['name' => 'Otra', 'phone' => '3110000000'])->assertStatus(409)->assertJsonPath('message', 'Esa hora ya no está disponible. Por favor elige otra.');
    });

    it('responde 422 al superar las citas activas por teléfono', function () {
        ($this->book)()->assertCreated();
        ($this->book)(['starts_at' => '2026-12-02T15:00:00-05:00'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'cita activa'));
    });

    it('tiene límite de peticiones', function () {
        foreach (range(1, 10) as $i) {
            ($this->book)(['phone' => '31000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)])->status();
        }
        ($this->book)(['phone' => '3109999999'])->assertStatus(429);
    });
});

describe('gestionar la cita con enlaces firmados', function () {
    it('muestra la cita solo con la firma correcta', function () {
        $links = ($this->links)();
        $this->getJson($links['show'])->assertOk()->assertJsonPath('data.status', 'agendado')->assertJsonPath('can_change', true);
        $this->getJson(preg_replace('/signature=[0-9a-f]+/', 'signature=falsa', $links['show']))->assertForbidden();
        $this->getJson('/api/v1/bookings/'.Appointment::first()->id)->assertForbidden();
    });

    it('un enlace de una cita no sirve para otra', function () {
        $links = ($this->links)();
        $other = Appointment::factory()->at('2026-12-02 15:00')->create(['barber_id' => $this->barber->id]);
        $this->getJson(str_replace('/bookings/'.Appointment::first()->id, '/bookings/'.$other->id, $links['show']))->assertForbidden();
    });

    it('el enlace vence', function () {
        $links = ($this->links)();
        Carbon::setTestNow('2027-01-30 10:00');
        $this->getJson($links['show'])->assertForbidden();
    });

    it('las horas para cambiar aceptan &date= sin romper la firma', function () {
        $links = ($this->links)();
        $r = $this->getJson($links['slots'].'&date=2026-12-03')->assertOk();
        expect($r->json('data.0'))->toBe('2026-12-03T09:00:00-05:00');
        $this->getJson($links['slots'])->assertStatus(422);
        $this->postJson(str_replace('/slots', '/cancel', $links['slots']).'&date=2026-12-03')->assertForbidden();
    });

    it('en las horas para cambiar cuenta como libre la hora de la propia cita', function () {
        $links = ($this->links)();
        $r = $this->getJson($links['slots'].'&date=2026-12-02')->assertOk();
        expect($r->json('data'))->toContain('2026-12-02T10:00:00-05:00');
    });

    it('cambia la hora', function () {
        $links = ($this->links)();
        $this->postJson($links['reschedule'], ['starts_at' => '2026-12-03T11:00:00-05:00'])->assertOk()->assertJsonPath('data.starts_at', '2026-12-03T11:00:00-05:00');
        expect(NotificationLog::where('type', 'cita_cambiada')->count())->toBe(1);
    });

    it('no cambia a una hora ocupada ni fuera de plazo', function () {
        $links = ($this->links)();
        Appointment::factory()->at('2026-12-03 11:00')->create(['barber_id' => $this->barber->id]);
        $this->postJson($links['reschedule'], ['starts_at' => '2026-12-03T11:00:00-05:00'])->assertStatus(409);

        Carbon::setTestNow('2026-12-02 08:30'); // faltan menos de 2 horas
        $this->postJson($links['reschedule'], ['starts_at' => '2026-12-03T15:00:00-05:00'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Ya no puedes'));
    });

    it('cancela y avisa', function () {
        $links = ($this->links)();
        $this->postJson($links['cancel'])->assertOk()->assertJsonPath('data.status', 'cancelado')->assertJsonPath('data.canceled_by', 'cliente');
        expect(NotificationLog::where('type', 'cita_cancelada')->count())->toBe(1);
    });

    it('confirma un turno pospuesto por el barbero', function () {
        $links = ($this->links)();
        Carbon::setTestNow('2026-12-02 10:00');
        app(ContingencyService::class)->postpone($this->barber, 30, null, CarbonImmutable::parse('2026-12-02 09:55'));
        $this->getJson($links['show'])->assertJsonPath('data.status', 'pospuesto');
        $this->postJson($links['confirm'])->assertOk()->assertJsonPath('data.status', 'agendado');
    });

    it('confirmar un turno que no está pospuesto da 422', function () {
        $this->postJson(($this->links)()['confirm'])->assertStatus(422);
    });

    it('reprograma un turno cancelado por el barbero', function () {
        $links = ($this->links)();
        app(AppointmentManager::class)->cancelByBarber(Appointment::first(), 'Imprevisto');
        $this->getJson($links['show'])->assertJsonPath('can_rebook', true);

        $r = $this->postJson($links['rebook'], ['starts_at' => '2026-12-03T10:00:00-05:00'])->assertCreated();
        expect($r->json('data.status'))->toBe('agendado')->and($r->json('data.id'))->not->toBe(Appointment::first()->id)->and($r->json('links.show'))->toContain('signature=');
    });

    it('un turno cancelado por el cliente no se puede reprogramar', function () {
        $links = ($this->links)();
        $this->postJson($links['cancel'])->assertOk();
        $this->postJson($links['rebook'], ['starts_at' => '2026-12-03T10:00:00-05:00'])->assertStatus(422);
    });
});

describe('lista de espera', function () {
    beforeEach(function () {
        // Llenar el miércoles 2 para que no haya horas
        Appointment::factory()->at('2026-12-02 09:00', 235)->create(['barber_id' => $this->barber->id]);
        Appointment::factory()->at('2026-12-02 14:00', 295)->create(['barber_id' => $this->barber->id]);
        $this->join = fn (array $over = []) => $this->postJson('/api/v1/waitlist', $over + ['name' => 'Luis', 'phone' => '3120000000', 'service_ids' => [$this->corte->id], 'date' => '2026-12-02', 'slot' => 'tarde']);
    });

    it('inscribe en un día sin horas', function () {
        ($this->join)()->assertCreated()->assertJsonPath('data.slot', 'tarde')->assertJsonPath('data.status', 'esperando');
        expect(WaitlistEntry::count())->toBe(1);
    });

    it('rechaza duplicados, días con horas y franjas inválidas', function () {
        ($this->join)()->assertCreated();
        ($this->join)()->assertStatus(422);
        ($this->join)(['date' => '2026-12-03', 'phone' => '3130000000'])->assertStatus(422);
        ($this->join)(['slot' => 'noche', 'phone' => '3140000000'])->assertStatus(422)->assertJsonValidationErrors('slot');
    });
});
