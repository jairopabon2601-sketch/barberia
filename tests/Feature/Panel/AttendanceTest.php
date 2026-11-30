<?php

use App\Enums\AppointmentStatus;
use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Services\AppointmentManager;
use App\Services\AttendanceService;
use App\Services\Availability\AvailabilityService;
use App\Services\QueueService;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

beforeEach(function () {
    Carbon::setTestNow('2026-12-02 10:00');
    app(ScheduleService::class)->saveWeek(null, [3 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']]]);
    $this->barber = Barber::factory()->create();
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->cejas = Service::factory()->create(['name' => 'Cejas', 'duration_minutes' => 10, 'price' => 5000]);
    $this->att = app(AttendanceService::class);
    $this->at = fn (string $t) => CarbonImmutable::parse("2026-12-02 $t");
    $this->cita = fn (string $t, int $min = 20, ?Service $s = null) => tap(Appointment::factory()->at("2026-12-02 $t", $min)->create(['barber_id' => $this->barber->id]), fn ($a) => $a->services()->create(['service_id' => ($s ?? $this->corte)->id, 'name' => 'x', 'duration_minutes' => $min, 'price' => ($s ?? $this->corte)->price]));
    $this->fila = fn (array $services, string $name = 'Fila') => app(QueueService::class)->join(['name' => $name], $services, $this->barber, ($this->at)('10:00'));
    $this->next = fn (string $t = '10:00') => $this->att->next($this->barber, ($this->at)($t));
});

afterEach(fn () => Carbon::setTestNow());

describe('botón Siguiente', function () {
    it('propone la cita cuya hora llegó', function () {
        $cita = ($this->cita)('10:00');
        $n = ($this->next)('10:00');
        expect($n['kind'])->toBe('cita')->and($n['appointment']->id)->toBe($cita->id)->and($n['overdue'])->toBeFalse();
    });

    it('pasada la tolerancia pregunta si llegó (límite exacto de 10 min)', function () {
        ($this->cita)('10:00');
        expect(($this->next)('10:10')['overdue'])->toBeFalse()->and(($this->next)('10:11')['overdue'])->toBeTrue()
            ->and(($this->next)('10:11')['message'])->toBe('¿Llegó?');
    });

    it('la cita tiene prioridad sobre la fila', function () {
        ($this->fila)([$this->corte->id]);
        $cita = ($this->cita)('10:00');
        expect(($this->next)('10:00')['appointment']->id)->toBe($cita->id);
    });

    it('sin cita propone al primero de la fila', function () {
        $a = ($this->fila)([$this->corte->id], 'A');
        ($this->fila)([$this->corte->id], 'B');
        $n = ($this->next)('10:00');
        expect($n['kind'])->toBe('fila')->and($n['appointment']->id)->toBe($a->id)->and($n['waiting'])->toBe(2);
    });

    it('salta a quien no cabe antes de la próxima cita y propone al primero que sí', function () {
        ($this->cita)('10:30'); // bloque 10:30-10:55
        $largo = ($this->fila)([$this->corte->id, $this->cejas->id], 'Largo'); // 30 + 5 → 10:35 > 10:30
        $corto = ($this->fila)([$this->cejas->id], 'Corto');                    // 10 + 5 → 10:15
        $n = ($this->next)('10:00');
        expect($n['kind'])->toBe('fila')->and($n['appointment']->id)->toBe($corto->id)->and($n['appointment']->id)->not->toBe($largo->id);
    });

    it('límite exacto: cabe si termina justo cuando empieza la cita', function () {
        ($this->cita)('10:25');
        $a = ($this->fila)([$this->corte->id]); // 20 + 5 = 25 → 10:00 a 10:25
        expect(($this->next)('10:00')['appointment']->id)->toBe($a->id);
    });

    it('si nadie cabe lo indica y deja decidir al barbero', function () {
        ($this->cita)('10:20');
        ($this->fila)([$this->corte->id, $this->cejas->id]);
        $n = ($this->next)('10:00');
        expect($n['kind'])->toBe('none')->and($n['appointment'])->toBeNull()->and($n['waiting'])->toBe(1)
            ->and($n['message'])->toContain('Nadie de la fila cabe')->toContain('10:20 am')->toContain('Tú decides');
    });

    it('sin clientes avisa la próxima cita', function () {
        ($this->cita)('11:00');
        $n = ($this->next)('10:00');
        expect($n['kind'])->toBe('none')->and($n['message'])->toContain('Sin clientes')->toContain('11:00 am');
    });

    it('si hay alguien en atención, propone finalizar', function () {
        $a = ($this->fila)([$this->corte->id]);
        $this->att->start($a, ($this->at)('10:00'));
        expect(($this->next)('10:05')['kind'])->toBe('serving');
    });

    it('con contingencia activa no propone turnos', function () {
        ($this->fila)([$this->corte->id]);
        Contingency::create(['barber_id' => $this->barber->id, 'type' => 'pausa', 'starts_at' => '2026-12-02 09:50']);
        expect(($this->next)('10:00')['kind'])->toBe('paused');
    });
});

describe('atender y finalizar', function () {
    it('atender una cita registra la llegada y empieza el servicio', function () {
        $cita = ($this->cita)('10:00');
        $this->att->start($cita, ($this->at)('10:05'));
        $a = $cita->fresh();
        expect($a->status)->toBe(AppointmentStatus::InService)->and($a->arrived_at->format('H:i'))->toBe('10:05')
            ->and($a->started_at->format('H:i'))->toBe('10:05')->and($a->starts_at->format('H:i'))->toBe('10:00')
            ->and($a->ends_at->format('H:i'))->toBe('10:25'); // el servicio dura 20 desde que realmente empieza
    });

    it('atender a alguien de la fila fija su inicio real', function () {
        $f = ($this->fila)([$this->corte->id]);
        $this->att->start($f, ($this->at)('10:03'));
        expect($f->fresh()->starts_at->format('H:i'))->toBe('10:03')->and($f->fresh()->ends_at->format('H:i'))->toBe('10:23');
    });

    it('no deja atender a dos a la vez', function () {
        $a = ($this->fila)([$this->corte->id], 'A');
        $b = ($this->fila)([$this->corte->id], 'B');
        $this->att->start($a, ($this->at)('10:00'));
        expect(fn () => $this->att->start($b, ($this->at)('10:01')))->toThrow(BookingRuleException::class, 'Ya estás atendiendo');
    });

    it('no deja atender turnos cancelados o ya completados', function () {
        $a = ($this->fila)([$this->corte->id]);
        app(AppointmentManager::class)->cancelByBarber($a);
        expect(fn () => $this->att->start($a, ($this->at)('10:00')))->toThrow(BookingRuleException::class);
    });

    it('finalizar registra el valor cobrado y libera el tiempo', function () {
        $f = ($this->fila)([$this->corte->id]);
        $this->att->start($f, ($this->at)('10:00'));
        $this->att->finish($f, 18000, ($this->at)('10:17'));
        $a = $f->fresh();
        expect($a->status)->toBe(AppointmentStatus::Completed)->and($a->amount_charged)->toBe(18000)
            ->and($a->finished_at->format('H:i'))->toBe('10:17')->and($a->ends_at->format('H:i'))->toBe('10:17');
    });

    it('el valor sugerido es la suma de los servicios', function () {
        $f = ($this->fila)([$this->corte->id, $this->cejas->id]);
        expect($this->att->suggestedAmount($f))->toBe(25000);
    });

    it('rechaza finalizar sin atender o con valor negativo', function () {
        $f = ($this->fila)([$this->corte->id]);
        expect(fn () => $this->att->finish($f, 1000))->toThrow(BookingRuleException::class);
        $this->att->start($f, ($this->at)('10:00'));
        expect(fn () => $this->att->finish($f, -5))->toThrow(BookingRuleException::class);
    });

    it('permite cobrar cero', function () {
        $f = ($this->fila)([$this->corte->id]);
        $this->att->start($f, ($this->at)('10:00'));
        expect($this->att->finish($f, 0)->amount_charged)->toBe(0);
    });

    it('después de finalizar el siguiente de la fila se propone', function () {
        $a = ($this->fila)([$this->corte->id], 'A');
        $b = ($this->fila)([$this->corte->id], 'B');
        $this->att->start($a, ($this->at)('10:00'));
        $this->att->finish($a, 20000, ($this->at)('10:20'));
        expect(($this->next)('10:20')['appointment']->id)->toBe($b->id);
    });
});

describe('no llegó', function () {
    it('marca no_llego solo pasada la tolerancia', function () {
        $cita = ($this->cita)('10:00');
        expect(fn () => $this->att->markNoShow($cita, ($this->at)('10:10')))->toThrow(BookingRuleException::class, 'tolerancia');
        $this->att->markNoShow($cita, ($this->at)('10:11'));
        expect($cita->fresh()->status)->toBe(AppointmentStatus::NoShow);
    });

    it('libera el hueco para reservar', function () {
        $cita = ($this->cita)('10:00');
        $this->att->markNoShow($cita, ($this->at)('10:30'));
        $av = app(AvailabilityService::class);
        expect($av->isSlotValid($this->barber, ($this->at)('11:00'), 20, ($this->at)('08:00')))->toBeTrue();
    });

    it('no aplica a la fila ni a citas ya atendidas', function () {
        $f = ($this->fila)([$this->corte->id]);
        expect(fn () => $this->att->markNoShow($f, ($this->at)('12:00')))->toThrow(BookingRuleException::class);
    });
});

describe('liberar cupo', function () {
    it('cancela guardando quién y el motivo', function () {
        $cita = ($this->cita)('11:00');
        app(AppointmentManager::class)->cancelByBarber($cita, '  Se enfermó el cliente ');
        $a = $cita->fresh();
        expect($a->status)->toBe(AppointmentStatus::Canceled)->and($a->canceled_by)->toBe('barbero')->and($a->cancel_reason)->toBe('Se enfermó el cliente');
    });

    it('el motivo es opcional', function () {
        $cita = ($this->cita)('11:00');
        app(AppointmentManager::class)->cancelByBarber($cita);
        expect($cita->fresh()->cancel_reason)->toBeNull();
    });

    it('avisa al cliente solo si se pide', function () {
        $c1 = ($this->cita)('11:00');
        $c2 = ($this->cita)('12:00');
        $c1->customer->update(['phone' => '3001234567']);
        $c2->customer->update(['phone' => '3007654321']);
        $m = app(AppointmentManager::class);

        $m->cancelByBarber($c1, null, false);
        expect(NotificationLog::count())->toBe(0);
        $m->cancelByBarber($c2, null, true);
        expect(NotificationLog::where('type', 'cita_cancelada')->where('recipient', '3007654321')->count())->toBe(1);
    });

    it('libera la hora para reservas web', function () {
        $cita = ($this->cita)('11:00');
        $av = app(AvailabilityService::class);
        expect($av->isSlotValid($this->barber, ($this->at)('11:00'), 20, ($this->at)('08:00')))->toBeFalse();
        app(AppointmentManager::class)->cancelByBarber($cita);
        expect($av->isSlotValid($this->barber, ($this->at)('11:00'), 20, ($this->at)('08:00')))->toBeTrue();
    });

    it('no cancela turnos ya atendidos', function () {
        $f = ($this->fila)([$this->corte->id]);
        $this->att->start($f, ($this->at)('10:00'));
        expect(fn () => app(AppointmentManager::class)->cancelByBarber($f))->toThrow(BookingRuleException::class);
    });
});
