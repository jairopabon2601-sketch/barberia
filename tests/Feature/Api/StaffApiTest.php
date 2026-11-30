<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\Customer;
use App\Models\GapOpening;
use App\Models\Service;
use App\Models\User;
use App\Services\QueueService;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;

// Miércoles 2026-12-02 10:00. Horario 09-13 y 14-19.
beforeEach(function () {
    Carbon::setTestNow('2026-12-02 10:00');
    app(ScheduleService::class)->saveWeek(null, [3 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']]]);
    $this->user = User::factory()->create(['name' => 'Carlos', 'email' => 'carlos@barberia.test', 'password' => 'clave-segura-1']);
    $this->barber = Barber::factory()->create(['user_id' => $this->user->id, 'name' => 'Carlos']);
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->cejas = Service::factory()->create(['name' => 'Cejas', 'duration_minutes' => 10, 'price' => 5000]);
    $this->cita = function (string $t, ?Barber $b = null) {
        $a = Appointment::factory()->at("2026-12-02 $t")->create(['barber_id' => ($b ?? $this->barber)->id, 'customer_id' => Customer::factory()->create()->id]);
        $a->services()->create(['service_id' => $this->corte->id, 'name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);

        return $a;
    };
    $this->asBarber = fn () => Sanctum::actingAs($this->user);
    $this->asAdmin = fn () => Sanctum::actingAs(User::factory()->admin()->create());
});

afterEach(fn () => Carbon::setTestNow());

describe('autenticación', function () {
    it('inicia sesión y devuelve un token que sirve', function () {
        $r = $this->postJson('/api/v1/auth/login', ['email' => 'carlos@barberia.test', 'password' => 'clave-segura-1', 'device_name' => 'iPhone'])->assertOk();
        expect($r->json('user'))->toMatchArray(['name' => 'Carlos', 'role' => 'barbero', 'barber_id' => $this->barber->id]);

        $this->withToken($r->json('token'))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.email', 'carlos@barberia.test');
        expect($this->user->tokens()->first()->name)->toBe('iPhone');
    });

    it('rechaza credenciales incorrectas y usuarios inactivos', function () {
        $this->postJson('/api/v1/auth/login', ['email' => 'carlos@barberia.test', 'password' => 'mala'])->assertStatus(422);
        $this->user->update(['is_active' => false]);
        $this->postJson('/api/v1/auth/login', ['email' => 'carlos@barberia.test', 'password' => 'clave-segura-1'])->assertStatus(422);
    });

    it('bloquea tras 5 intentos fallidos', function () {
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/v1/auth/login', ['email' => 'carlos@barberia.test', 'password' => 'mala'])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'carlos@barberia.test', 'password' => 'clave-segura-1'])->assertStatus(422)->assertJsonPath('errors.email.0', fn ($m) => str_contains($m, 'Demasiados intentos'));
    });

    it('cierra sesión revocando el token', function () {
        $token = $this->postJson('/api/v1/auth/login', ['email' => 'carlos@barberia.test', 'password' => 'clave-segura-1'])->json('token');
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        expect($this->user->tokens()->count())->toBe(0);
    });

    it('exige token y rechaza usuarios desactivados con token vigente', function () {
        $this->getJson('/api/v1/panel')->assertUnauthorized();
        $token = $this->user->createToken('x')->plainTextToken;
        $this->user->update(['is_active' => false]);
        $this->withToken($token)->getJson('/api/v1/panel')->assertForbidden();
    });

    it('los tokens vencen a los 30 días por defecto', function () {
        expect(config('sanctum.expiration'))->toBe(43200);
    });
});

describe('panel', function () {
    it('devuelve el panel completo del barbero', function () {
        ($this->asBarber)();
        ($this->cita)('10:00');
        app(QueueService::class)->join(['name' => 'Pedro'], [$this->cejas->id], $this->barber);
        $r = $this->getJson('/api/v1/panel')->assertOk();

        expect($r->json('data.barber.name'))->toBe('Carlos')->and($r->json('data.next.kind'))->toBe('cita')
            ->and($r->json('data.queue.0.position'))->toBe(1)->and($r->json('data.queue.0.appointment.customer.name'))->toBe('Pedro')
            ->and($r->json('data.agenda'))->toHaveCount(1)->and($r->json('data.stats'))->toBe(['count' => 0, 'amount' => 0])
            ->and($r->json('data'))->toHaveKeys(['now', 'gaps', 'contingency']);
    });

    it('un barbero no ve la agenda de otro', function () {
        ($this->asBarber)();
        $other = Barber::factory()->create();
        $this->getJson('/api/v1/panel?barber_id='.$other->id)->assertForbidden();
    });

    it('el administrador ve la de cualquier barbero', function () {
        ($this->asAdmin)();
        ($this->cita)('11:00');
        $this->getJson('/api/v1/panel?barber_id='.$this->barber->id)->assertOk()->assertJsonCount(1, 'data.agenda');
    });

    it('lista barberos activos', function () {
        ($this->asBarber)();
        Barber::factory()->inactive()->create(['name' => 'Inactivo']);
        expect($this->getJson('/api/v1/barbers')->json('data.*.name'))->toBe(['Carlos']);
    });
});

describe('atender', function () {
    it('atiende y finaliza con el valor cobrado', function () {
        ($this->asBarber)();
        $a = ($this->cita)('10:00');
        $this->postJson("/api/v1/appointments/{$a->id}/attend")->assertOk()->assertJsonPath('data.status', 'en_atencion');
        $this->postJson("/api/v1/appointments/{$a->id}/finish", ['amount' => 18000])->assertOk()->assertJsonPath('data.status', 'completado')->assertJsonPath('data.amount_charged', 18000);
    });

    it('si no se envía valor, cobra la suma de los servicios', function () {
        ($this->asBarber)();
        $a = ($this->cita)('10:00');
        $this->postJson("/api/v1/appointments/{$a->id}/attend")->assertOk();
        $this->postJson("/api/v1/appointments/{$a->id}/finish")->assertOk()->assertJsonPath('data.amount_charged', 20000);
    });

    it('valida el valor y los estados', function () {
        ($this->asBarber)();
        $a = ($this->cita)('10:00');
        $this->postJson("/api/v1/appointments/{$a->id}/finish", ['amount' => 1000])->assertStatus(422); // no está en atención
        $this->postJson("/api/v1/appointments/{$a->id}/attend")->assertOk();
        $this->postJson("/api/v1/appointments/{$a->id}/finish", ['amount' => -5])->assertStatus(422)->assertJsonValidationErrors('amount');
    });

    it('marca no llegó solo pasada la tolerancia', function () {
        ($this->asBarber)();
        $a = ($this->cita)('09:55');
        $this->postJson("/api/v1/appointments/{$a->id}/no-show")->assertStatus(422);
        Carbon::setTestNow('2026-12-02 10:06');
        $this->postJson("/api/v1/appointments/{$a->id}/no-show")->assertOk()->assertJsonPath('data.status', 'no_llego');
    });

    it('libera un cupo con motivo', function () {
        ($this->asBarber)();
        $a = ($this->cita)('11:00');
        $this->postJson("/api/v1/appointments/{$a->id}/cancel", ['reason' => 'Se enfermó', 'notify' => false])->assertOk()
            ->assertJsonPath('data.canceled_by', 'barbero')->assertJsonPath('data.cancel_reason', 'Se enfermó');
    });

    it('no deja operar turnos de otro barbero', function () {
        ($this->asBarber)();
        $a = ($this->cita)('11:00', Barber::factory()->create());
        foreach (['attend', 'finish', 'no-show', 'cancel'] as $action) {
            $this->postJson("/api/v1/appointments/{$a->id}/$action")->assertForbidden();
        }
        expect($a->fresh()->status)->toBe(AppointmentStatus::Scheduled);
    });
});

describe('fila y huecos', function () {
    it('anota en la fila a "el primero libre"', function () {
        ($this->asBarber)();
        $r = $this->postJson('/api/v1/queue', ['name' => 'Pedro', 'phone' => '300 111 2233', 'service_ids' => [$this->corte->id]])->assertCreated();
        expect($r->json('data.position'))->toBe(1)->and($r->json('data.appointment.type'))->toBe('fila')->and($r->json('data.appointment.barber.id'))->toBe($this->barber->id);
    });

    it('valida la fila', function () {
        ($this->asBarber)();
        $this->postJson('/api/v1/queue', ['name' => '', 'service_ids' => []])->assertStatus(422)->assertJsonValidationErrors(['name', 'service_ids']);
    });

    it('abre y cierra un hueco', function () {
        ($this->asBarber)();
        ($this->cita)('10:30');
        ($this->cita)('11:30');
        $gap = $this->getJson('/api/v1/panel')->json('data.gaps.0');
        $id = $this->postJson('/api/v1/gaps', ['starts_at' => $gap['starts_at'], 'ends_at' => $gap['ends_at']])->assertCreated()->json('data.id');
        $this->deleteJson("/api/v1/gaps/$id")->assertOk()->assertJsonPath('data.closed_at', fn ($v) => $v !== null);
    });

    it('un barbero no cierra el hueco de otro', function () {
        ($this->asBarber)();
        $opening = GapOpening::create(['barber_id' => Barber::factory()->create()->id, 'starts_at' => '2026-12-02 11:00', 'ends_at' => '2026-12-02 12:00']);
        $this->deleteJson("/api/v1/gaps/{$opening->id}")->assertForbidden();
    });
});

describe('contingencias', function () {
    it('pausa y reanuda corriendo los turnos', function () {
        ($this->asBarber)();
        $a = ($this->cita)('10:00');
        $this->postJson('/api/v1/contingencies/pause', ['reason' => 'Llamada'])->assertCreated()->assertJsonPath('data.type', 'pausa');
        $this->getJson('/api/v1/contingencies/active')->assertJsonPath('data.reason', 'Llamada');
        $this->postJson('/api/v1/contingencies/pause')->assertStatus(422);

        Carbon::setTestNow('2026-12-02 10:20');
        $this->postJson('/api/v1/contingencies/resume')->assertOk()->assertJsonPath('moved', 1)->assertJsonPath('minutes', 20);
        expect($a->fresh()->starts_at->format('H:i'))->toBe('10:20');
        $this->postJson('/api/v1/contingencies/resume')->assertStatus(422);
    });

    it('pospone', function () {
        ($this->asBarber)();
        $a = ($this->cita)('10:10');
        $this->postJson('/api/v1/contingencies/postpone', ['minutes' => 30])->assertCreated()->assertJsonPath('moved', 1);
        expect($a->fresh()->status)->toBe(AppointmentStatus::Postponed);
        $this->postJson('/api/v1/contingencies/postpone', ['minutes' => 2])->assertStatus(422);
    });

    it('cancela el día, con vista previa', function () {
        ($this->asBarber)();
        ($this->cita)('11:00');
        ($this->cita)('15:00');
        $this->postJson('/api/v1/contingencies/cancel-day', ['preview' => true])->assertOk()->assertJsonPath('will_cancel', 2);
        expect(Appointment::where('status', 'cancelado')->count())->toBe(0);
        $this->postJson('/api/v1/contingencies/cancel-day', ['reason' => 'Duelo'])->assertCreated()->assertJsonPath('canceled', 2);
    });

    it('un barbero no pausa a otro', function () {
        ($this->asBarber)();
        $this->postJson('/api/v1/contingencies/pause', ['barber_id' => Barber::factory()->create()->id])->assertForbidden();
        expect(Contingency::count())->toBe(0);
    });
});

describe('administración', function () {
    it('es solo para el administrador', function () {
        ($this->asBarber)();
        foreach (['services', 'barbers', 'settings', 'schedule'] as $r) {
            $this->getJson("/api/v1/admin/$r")->assertForbidden();
        }
        $this->postJson('/api/v1/admin/services', ['name' => 'X', 'duration_minutes' => 10, 'price' => 1000])->assertForbidden();
    });

    it('gestiona servicios', function () {
        ($this->asAdmin)();
        $id = $this->postJson('/api/v1/admin/services', ['name' => 'Afeitado', 'duration_minutes' => 15, 'price' => 12000])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/admin/services/$id", ['name' => 'Afeitado', 'duration_minutes' => 15, 'price' => 15000])->assertOk()->assertJsonPath('data.price', 15000);
        $this->postJson("/api/v1/admin/services/$id/toggle")->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson('/api/v1/admin/services', ['name' => 'Afeitado', 'duration_minutes' => 2, 'price' => -1])->assertStatus(422)->assertJsonValidationErrors(['name', 'duration_minutes', 'price']);
        expect($this->getJson('/api/v1/admin/services')->json('data'))->toHaveCount(3);
    });

    it('gestiona barberos', function () {
        ($this->asAdmin)();
        $r = $this->postJson('/api/v1/admin/barbers', ['name' => 'Luis', 'email' => 'luis@barberia.test', 'password' => 'clave-segura-1'])->assertCreated();
        expect($r->json('data.email'))->toBe('luis@barberia.test');
        $this->postJson('/api/v1/admin/barbers/'.$r->json('data.id').'/toggle')->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson('/api/v1/admin/barbers', ['name' => 'Luis', 'email' => 'luis@barberia.test', 'password' => '123'])->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);
    });

    it('lee y guarda el horario general y el de un barbero', function () {
        ($this->asAdmin)();
        $week = [3 => [['start' => '10:00', 'end' => '12:00']]];
        $this->putJson('/api/v1/admin/schedule', ['week' => $week])->assertOk()->assertJsonPath('week.3.0.start', '10:00');
        $this->getJson('/api/v1/admin/schedule')->assertJsonPath('week.3.0.end', '12:00');

        $this->getJson("/api/v1/admin/barbers/{$this->barber->id}/schedule")->assertJsonPath('inherits_general', true);
        $this->putJson("/api/v1/admin/barbers/{$this->barber->id}/schedule", ['week' => [4 => [['start' => '08:00', 'end' => '09:00']]]])->assertOk();
        $this->deleteJson("/api/v1/admin/barbers/{$this->barber->id}/schedule")->assertOk()->assertJsonPath('inherits_general', true);
        $this->putJson('/api/v1/admin/schedule', ['week' => [3 => [['start' => '12:00', 'end' => '10:00']]]])->assertStatus(422);
    });

    it('lee y guarda las reglas', function () {
        ($this->asAdmin)();
        $this->getJson('/api/v1/admin/settings')->assertJsonPath('data.hueco_libre_minimo', 20);
        $this->putJson('/api/v1/admin/settings', ['hueco_libre_minimo' => 25, 'recordatorio_antes' => null])->assertOk()->assertJsonPath('data.hueco_libre_minimo', 25)->assertJsonPath('data.recordatorio_antes', null);
        $this->putJson('/api/v1/admin/settings', ['intervalo_horarios' => 1])->assertStatus(422)->assertJsonValidationErrors('intervalo_horarios');
    });
});
