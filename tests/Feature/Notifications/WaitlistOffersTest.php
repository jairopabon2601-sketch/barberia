<?php

use App\Enums\AppointmentStatus;
use App\Enums\WaitlistStatus;
use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Models\WaitlistEntry;
use App\Models\WaitlistOffer;
use App\Services\AppointmentManager;
use App\Services\GapService;
use App\Services\ScheduleService;
use App\Services\SettingsService;
use App\Services\WaitlistService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

// Hoy martes 2026-12-01 08:00. Cupo: miércoles 2026-12-02 a las 10:00. Limpieza 5, hueco 20.
beforeEach(function () {
    Carbon::setTestNow('2026-12-01 08:00');
    app(ScheduleService::class)->saveWeek(null, [3 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']]]);
    $this->barber = Barber::factory()->create();
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->svc = app(WaitlistService::class);
    $this->slot = CarbonImmutable::parse('2026-12-02 10:00');
    $this->cita = function (string $time = '10:00', ?Barber $b = null) {
        $a = Appointment::factory()->at("2026-12-02 $time")->create(['barber_id' => ($b ?? $this->barber)->id, 'customer_id' => Customer::factory()->create()->id]);
        $a->services()->create(['service_id' => $this->corte->id, 'name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);

        return $a;
    };
    $this->entry = fn (string $name, string $slot = 'cualquiera', int $minutes = 20, string $date = '2026-12-02', ?string $created = null) => tap(WaitlistEntry::create([
        'name' => $name, 'phone' => '3'.fake()->unique()->numerify('#########'), 'date' => $date, 'slot' => $slot,
        'service_ids' => [$this->corte->id], 'duration_minutes' => $minutes, 'status' => WaitlistStatus::Waiting,
    ]), fn ($e) => $created ? $e->forceFill(['created_at' => $created])->save() : null);
    $this->sent = fn (string $type) => NotificationLog::where('type', $type)->get();
});

afterEach(fn () => Carbon::setTestNow());

describe('ofertas', function () {
    it('avisa solo a las primeras 3 personas por orden de inscripción', function () {
        $es = collect(range(1, 5))->map(fn ($i) => ($this->entry)("P$i", created: "2026-12-01 07:0$i:00"));
        $offer = $this->svc->offerFreedSlot($this->slot, Carbon::now());

        expect($offer->status)->toBe('abierta')->and($offer->slot_starts_at->format('Y-m-d H:i'))->toBe('2026-12-02 10:00')
            ->and(($this->sent)('espera_oferta'))->toHaveCount(3);
        expect($es[0]->fresh()->status)->toBe(WaitlistStatus::Notified)->and($es[2]->fresh()->status)->toBe(WaitlistStatus::Notified)
            ->and($es[3]->fresh()->status)->toBe(WaitlistStatus::Waiting)->and($es[4]->fresh()->status)->toBe(WaitlistStatus::Waiting);
    });

    it('el número de avisos sale de la regla avisos_por_cupo', function () {
        app(SettingsService::class)->update(['avisos_por_cupo' => 1]);
        ($this->entry)('A', created: '2026-12-01 07:00:00');
        ($this->entry)('B', created: '2026-12-01 07:01:00');
        $this->svc->offerFreedSlot($this->slot);
        expect(($this->sent)('espera_oferta'))->toHaveCount(1);
    });

    it('el mensaje trae la hora y un enlace firmado', function () {
        $e = ($this->entry)('Luis');
        $this->svc->offerFreedSlot($this->slot);
        $m = ($this->sent)('espera_oferta')->first();
        expect($m->recipient)->toBe($e->phone)->and($m->message)->toContain('Luis')->toContain('10:00 a. m.')->toContain('/lista-espera/'.$e->id)->toContain('signature=');
    });

    it('respeta la franja elegida (mañana / tarde / cualquiera)', function () {
        $tarde = ($this->entry)('Tarde', 'tarde');
        $manana = ($this->entry)('Mañana', 'manana');
        $any = ($this->entry)('Cualquiera', 'cualquiera');
        $this->svc->offerFreedSlot($this->slot);

        expect($tarde->fresh()->status)->toBe(WaitlistStatus::Waiting)
            ->and($manana->fresh()->status)->toBe(WaitlistStatus::Notified)->and($any->fresh()->status)->toBe(WaitlistStatus::Notified);
    });

    it('solo avisa a quienes esperan ese mismo día', function () {
        $otro = ($this->entry)('Otro día', date: '2026-12-03');
        $this->svc->offerFreedSlot($this->slot);
        expect($otro->fresh()->status)->toBe(WaitlistStatus::Waiting)->and(WaitlistOffer::count())->toBe(0);
    });

    it('no avisa a quien su servicio no cabe en el cupo', function () {
        ($this->cita)('10:40');                                   // un servicio de 10 min cabe (termina 10:15, hueco 25); uno de 40 no
        $largo = ($this->entry)('Largo', minutes: 40);
        $corto = ($this->entry)('Corto', minutes: 10);
        $this->svc->offerFreedSlot($this->slot);
        expect($largo->fresh()->status)->toBe(WaitlistStatus::Waiting)->and($corto->fresh()->status)->toBe(WaitlistStatus::Notified);
    });

    it('no avisa si el cupo ya no está libre', function () {
        ($this->cita)('10:00');
        ($this->entry)('A');
        expect($this->svc->offerFreedSlot($this->slot))->toBeNull()->and(($this->sent)('espera_oferta'))->toHaveCount(0);
    });

    it('no repite avisos mientras haya una oferta abierta para ese cupo', function () {
        ($this->entry)('A');
        ($this->entry)('B');
        $this->svc->offerFreedSlot($this->slot);
        expect($this->svc->offerFreedSlot($this->slot))->toBeNull()->and(WaitlistOffer::count())->toBe(1);
    });

    it('ignora inscripciones vencidas o ya atendidas', function () {
        $viejo = ($this->entry)('Vencida');
        $viejo->update(['status' => WaitlistStatus::Expired]);
        ($this->entry)('Atendida')->update(['status' => WaitlistStatus::Fulfilled]);
        expect($this->svc->offerFreedSlot($this->slot))->toBeNull();
    });
});

describe('quién dispara las ofertas', function () {
    it('cuando el cliente cancela su cita', function () {
        $a = ($this->cita)('10:00');
        ($this->entry)('Espera');
        app(AppointmentManager::class)->cancelByCustomer($a, CarbonImmutable::parse('2026-12-01 08:00'));
        expect(($this->sent)('espera_oferta'))->toHaveCount(1);
    });

    it('cuando el barbero libera un cupo', function () {
        $a = ($this->cita)('10:00');
        ($this->entry)('Espera');
        app(AppointmentManager::class)->cancelByBarber($a);
        expect(($this->sent)('espera_oferta'))->toHaveCount(1);
    });

    it('cuando un cliente cambia su hora, se ofrece la hora que dejó', function () {
        $a = ($this->cita)('10:00');
        ($this->entry)('Espera');
        app(AppointmentManager::class)->reschedule($a, CarbonImmutable::parse('2026-12-02 15:00'), CarbonImmutable::parse('2026-12-01 08:00'));
        $offer = WaitlistOffer::firstOrFail();
        expect($offer->slot_starts_at->format('H:i'))->toBe('10:00');
    });

    it('cuando el barbero abre un hueco en la web', function () {
        Carbon::setTestNow('2026-12-02 08:00');
        ($this->cita)('09:00');   // bloque hasta 09:25
        ($this->cita)('10:00');
        ($this->entry)('Espera', minutes: 30);
        app(GapService::class)->open($this->barber, CarbonImmutable::parse('2026-12-02 09:25'), CarbonImmutable::parse('2026-12-02 10:00'), now: CarbonImmutable::parse('2026-12-02 08:00'));
        expect(WaitlistOffer::firstOrFail()->slot_starts_at->format('H:i'))->toBe('09:25');
    });
});

describe('confirmar el cupo', function () {
    beforeEach(function () {
        $this->a = ($this->entry)('Ana', created: '2026-12-01 07:00:00');
        $this->b = ($this->entry)('Beto', created: '2026-12-01 07:01:00');
        $this->offer = $this->svc->offerFreedSlot($this->slot);
        NotificationLog::query()->delete();
    });

    it('el primero que confirma toma el turno', function () {
        $appt = $this->svc->claim($this->a, CarbonImmutable::parse('2026-12-01 08:05'));

        expect($appt->starts_at->format('Y-m-d H:i'))->toBe('2026-12-02 10:00')->and($appt->customer->name)->toBe('Ana')->and($appt->status)->toBe(AppointmentStatus::Scheduled)
            ->and($this->a->fresh()->status)->toBe(WaitlistStatus::Fulfilled)->and($this->a->fresh()->appointment_id)->toBe($appt->id)
            ->and($this->offer->fresh()->status)->toBe('tomada')->and($this->offer->fresh()->taken_entry_id)->toBe($this->a->id);
        expect(NotificationLog::where('type', 'cita_confirmada')->count())->toBe(1);
    });

    it('los demás reciben "ya fue tomado" y vuelven a la espera', function () {
        $this->svc->claim($this->a, CarbonImmutable::parse('2026-12-01 08:05'));

        $m = ($this->sent)('espera_tomado');
        expect($m)->toHaveCount(1)->and($m->first()->recipient)->toBe($this->b->phone)->and($m->first()->message)->toContain('ya fue tomado');
        expect($this->b->fresh()->status)->toBe(WaitlistStatus::Waiting);
    });

    it('quien llega tarde no puede tomarlo y no se crea otra cita', function () {
        $this->svc->claim($this->a, CarbonImmutable::parse('2026-12-01 08:05'));
        expect(fn () => $this->svc->claim($this->b, CarbonImmutable::parse('2026-12-01 08:06')))->toThrow(BookingRuleException::class, 'ya fue tomado');
        expect(Appointment::where('status', 'agendado')->count())->toBe(1);
    });

    it('no se puede tomar dos veces', function () {
        $this->svc->claim($this->a, CarbonImmutable::parse('2026-12-01 08:05'));
        expect(fn () => $this->svc->claim($this->a->fresh(), CarbonImmutable::parse('2026-12-01 08:06')))->toThrow(BookingRuleException::class, 'Ya tomaste');
    });

    it('si el cupo se reservó por otro lado antes, avisa y vence la oferta', function () {
        ($this->cita)('10:00');
        expect(fn () => $this->svc->claim($this->a, CarbonImmutable::parse('2026-12-01 08:05')))->toThrow(BookingRuleException::class, 'ya no está disponible');
        expect($this->offer->fresh()->status)->toBe('vencida')->and($this->b->fresh()->status)->toBe(WaitlistStatus::Waiting);
    });

    it('una oferta que ya pasó de hora vence', function () {
        expect(fn () => $this->svc->claim($this->a, CarbonImmutable::parse('2026-12-02 10:01')))->toThrow(BookingRuleException::class, 'venció');
    });

    it('expireOffers vence las ofertas pasadas y devuelve a la espera a quienes no respondieron', function () {
        expect($this->svc->expireOffers(CarbonImmutable::parse('2026-12-02 10:00')))->toBe(1);
        expect($this->offer->fresh()->status)->toBe('vencida')->and($this->a->fresh()->status)->toBe(WaitlistStatus::Waiting)->and($this->b->fresh()->status)->toBe(WaitlistStatus::Waiting);
    });

    it('respeta el límite de citas activas por teléfono', function () {
        $existing = ($this->cita)('15:00');
        $existing->customer->update(['phone' => $this->a->phone]);
        expect(fn () => $this->svc->claim($this->a, CarbonImmutable::parse('2026-12-01 08:05')))->toThrow(BookingRuleException::class, 'cita activa');
    });
});

describe('pantalla del enlace', function () {
    beforeEach(function () {
        $this->a = ($this->entry)('Ana', created: '2026-12-01 07:00:00');
        $this->b = ($this->entry)('Beto', created: '2026-12-01 07:01:00');
        $this->svc->offerFreedSlot($this->slot);
    });

    it('solo abre con la firma correcta', function () {
        $this->get($this->svc->claimUrl($this->a))->assertOk()->assertSee('Se liberó un cupo');
        $this->get(route('waitlist.claim', $this->a))->assertForbidden();
    });

    it('muestra la hora ofrecida y permite tomarla', function () {
        $c = Livewire::test('pages::waitlist-claim', ['entry' => $this->a])->assertSee('Tomar este turno')->assertSee('10:00 am')->call('claim');
        expect(Appointment::where('status', 'agendado')->count())->toBe(1);
        expect($c->effects['redirect'])->toContain('/reserva/');
    });

    it('al segundo le dice que ya fue tomado', function () {
        Livewire::test('pages::waitlist-claim', ['entry' => $this->a])->call('claim');
        Livewire::test('pages::waitlist-claim', ['entry' => $this->b])->assertSee('Ya fue tomado')->assertDontSee('Tomar este turno');
    });

    it('si intenta tomarlo con la pantalla vieja abierta, muestra el error', function () {
        $stale = Livewire::test('pages::waitlist-claim', ['entry' => $this->b])->assertSee('Tomar este turno');
        Livewire::test('pages::waitlist-claim', ['entry' => $this->a])->call('claim');
        $stale->call('claim')->assertSee('ya fue tomado');
    });

    it('una oferta vencida lo indica', function () {
        $this->svc->expireOffers(CarbonImmutable::parse('2026-12-02 10:00'));
        Livewire::test('pages::waitlist-claim', ['entry' => $this->a])->assertSee('ya no está disponible');
    });
});
