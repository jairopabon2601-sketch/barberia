<?php

use App\Enums\AppointmentStatus;
use App\Enums\ContingencyType;
use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Services\AppointmentManager;
use App\Services\AttendanceService;
use App\Services\Availability\AvailabilityService;
use App\Services\ContingencyService;
use App\Services\QueueService;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

// Miércoles 2026-12-02 y jueves 03. Horario 09:00-13:00 y 14:00-19:00. Limpieza 5, hueco 20.
beforeEach(function () {
    Carbon::setTestNow('2026-12-02 09:00');
    app(ScheduleService::class)->saveWeek(null, [
        3 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']],
        4 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']],
    ]);
    $this->barber = Barber::factory()->create();
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->svc = app(ContingencyService::class);
    $this->at = fn (string $t, string $day = '2026-12-02') => CarbonImmutable::parse("$day $t");
    $this->cita = function (string $t, int $min = 20, string $day = '2026-12-02', ?Barber $b = null, ?string $name = null) {
        $customer = Customer::factory()->create(array_filter(['name' => $name]));
        $a = Appointment::factory()->at("$day $t", $min)->create(['barber_id' => ($b ?? $this->barber)->id, 'customer_id' => $customer->id]);
        $a->services()->create(['service_id' => $this->corte->id, 'name' => 'Corte', 'duration_minutes' => $min, 'price' => 20000]);

        return $a;
    };
    $this->starts = fn (...$as) => collect($as)->map(fn ($a) => $a->fresh()->starts_at->format('H:i'))->all();
    $this->valid = fn (string $t, string $day = '2026-12-02', ?Barber $b = null) => app(AvailabilityService::class)->isSlotValid($b ?? $this->barber, CarbonImmutable::parse("$day $t"), 20, CarbonImmutable::parse('2026-12-01 08:00'));
});

afterEach(fn () => Carbon::setTestNow());

describe('pausar', function () {
    it('registra tipo, motivo, inicio y barbero, sin fin', function () {
        $c = $this->svc->pause($this->barber, ' Llamada urgente ', ($this->at)('10:00'));
        expect($c->type)->toBe(ContingencyType::Pause)->and($c->reason)->toBe('Llamada urgente')
            ->and($c->starts_at->format('H:i'))->toBe('10:00')->and($c->ends_at)->toBeNull()->and($c->barber_id)->toBe($this->barber->id);
    });

    it('mientras dura no entran reservas para ese barbero, pero sí para otro', function () {
        $other = Barber::factory()->create();
        Carbon::setTestNow('2026-12-02 10:00');
        $this->svc->pause($this->barber, null, ($this->at)('10:00'));
        expect(($this->valid)('15:00'))->toBeFalse()->and(($this->valid)('15:00', '2026-12-02', $other))->toBeTrue();
    });

    it('no permite dos contingencias activas', function () {
        $this->svc->pause($this->barber, null, ($this->at)('10:00'));
        expect(fn () => $this->svc->pause($this->barber, null, ($this->at)('10:05')))->toThrow(BookingRuleException::class, 'activa');
    });

    it('al reanudar corre solo la cita afectada: el hueco libre absorbe el retraso', function () {
        $a = ($this->cita)('10:00');
        $b = ($this->cita)('10:50');
        $c = ($this->cita)('12:00');
        $pause = $this->svc->pause($this->barber, null, ($this->at)('09:50'));

        $r = $this->svc->resume($pause, ($this->at)('10:20'));

        expect(($this->starts)($a, $b, $c))->toBe(['10:20', '10:50', '12:00'])
            ->and($r['moved'])->toBe(1)->and($r['canceled'])->toBe(0)->and($r['minutes'])->toBe(30)
            ->and($pause->fresh()->ends_at->format('H:i'))->toBe('10:20');
        expect($a->fresh()->ends_at->format('H:i'))->toBe('10:40')->and($a->fresh()->status)->toBe(AppointmentStatus::Scheduled);
    });

    it('si los huecos no alcanzan, el retraso se propaga en cadena', function () {
        $a = ($this->cita)('10:00');
        $b = ($this->cita)('10:30');
        $c = ($this->cita)('11:00');
        $pause = $this->svc->pause($this->barber, null, ($this->at)('09:50'));

        $r = $this->svc->resume($pause, ($this->at)('10:25'));

        expect(($this->starts)($a, $b, $c))->toBe(['10:25', '10:50', '11:15'])->and($r['moved'])->toBe(3);
    });

    it('avisa a cada cliente que se corrió su cita con su enlace', function () {
        $a = ($this->cita)('10:00', name: 'Ana');
        $a->customer->update(['phone' => '3001234567']);
        $pause = $this->svc->pause($this->barber, null, ($this->at)('09:50'));
        $this->svc->resume($pause, ($this->at)('10:20'));

        $log = NotificationLog::where('type', 'cita_corrida')->firstOrFail();
        expect($log->recipient)->toBe('3001234567')->and($log->message)->toContain('Ana')->toContain('antes 10:00 am')->toContain('/reserva/'.$a->id);
    });

    it('una cita que cae en el almuerzo pasa al inicio de la tarde', function () {
        $a = ($this->cita)('12:30'); // 12:30-12:50, bloque hasta 12:55
        $pause = $this->svc->pause($this->barber, null, ($this->at)('12:20'));
        $this->svc->resume($pause, ($this->at)('12:45')); // 12:45 + 25 = 13:10 > cierre de la mañana
        expect(($this->starts)($a))->toBe(['14:00']);
    });

    it('lo que ya no cabe hoy se cancela con aviso y enlace para reprogramar', function () {
        $a = ($this->cita)('18:40', name: 'Tarde');
        $a->customer->update(['phone' => '3001234567']);
        $pause = $this->svc->pause($this->barber, null, ($this->at)('18:30'));

        $r = $this->svc->resume($pause, ($this->at)('18:50'));

        $a->refresh();
        expect($r['canceled'])->toBe(1)->and($a->status)->toBe(AppointmentStatus::Canceled)->and($a->canceled_by)->toBe('barbero')
            ->and(NotificationLog::where('type', 'cita_cancelada_contingencia')->where('appointment_id', $a->id)->value('message'))->toContain('Elige una nueva hora')->toContain('signature=');
    });

    it('espera a que termine lo que se está atendiendo', function () {
        $serving = ($this->cita)('09:40');
        app(AttendanceService::class)->start($serving, ($this->at)('09:40')); // en atención hasta 10:00 → libre 10:05
        $a = ($this->cita)('10:00', 20);
        $pause = $this->svc->pause($this->barber, null, ($this->at)('09:55'));
        $this->svc->resume($pause, ($this->at)('09:58'));
        expect(($this->starts)($a))->toBe(['10:05']);
    });

    it('no toca citas de otro barbero, de otro día, completadas ni la fila', function () {
        $other = Barber::factory()->create();
        $ajena = ($this->cita)('10:00', 20, '2026-12-02', $other);
        $manana = ($this->cita)('10:00', 20, '2026-12-03');
        $hecha = ($this->cita)('09:30');
        $hecha->update(['status' => AppointmentStatus::Completed, 'ends_at' => '2026-12-02 09:50']);
        $fila = app(QueueService::class)->join(['name' => 'F'], [$this->corte->id], $this->barber, ($this->at)('10:30'));

        $pause = $this->svc->pause($this->barber, null, ($this->at)('09:55'));
        $this->svc->resume($pause, ($this->at)('10:30'));

        expect(($this->starts)($ajena, $manana, $hecha))->toBe(['10:00', '10:00', '09:30'])
            ->and($fila->fresh()->status)->toBe(AppointmentStatus::Queued);
    });

    it('no se puede reanudar dos veces ni reanudar algo que no es pausa', function () {
        $pause = $this->svc->pause($this->barber, null, ($this->at)('10:00'));
        $this->svc->resume($pause, ($this->at)('10:05'));
        expect(fn () => $this->svc->resume($pause->fresh(), ($this->at)('10:06')))->toThrow(BookingRuleException::class);

        $post = $this->svc->postpone($this->barber, 30, null, ($this->at)('11:00'))['contingency'];
        expect(fn () => $this->svc->resume($post, ($this->at)('11:05')))->toThrow(BookingRuleException::class);
    });

    it('al reanudar el barbero vuelve a recibir reservas', function () {
        Carbon::setTestNow('2026-12-02 10:00');
        $pause = $this->svc->pause($this->barber, null, ($this->at)('10:00'));
        expect(($this->valid)('15:00'))->toBeFalse();
        $this->svc->resume($pause, ($this->at)('10:05'));
        expect(($this->valid)('15:00'))->toBeTrue();
    });

    // Revisión, falla 1: una pausa sin reanudar bloqueaba todos los días siguientes.
    it('una pausa sin reanudar bloquea el resto de su día pero no el día siguiente', function () {
        $this->svc->pause($this->barber, null, ($this->at)('18:00'));
        expect(($this->valid)('18:30'))->toBeFalse();

        Carbon::setTestNow('2026-12-03 08:00');
        expect(($this->valid)('10:00', '2026-12-03'))->toBeTrue()
            ->and($this->svc->active($this->barber, ($this->at)('08:00', '2026-12-03')))->toBeNull();

        $nueva = $this->svc->pause($this->barber, null, ($this->at)('10:00', '2026-12-03'));
        expect($nueva->starts_at->format('Y-m-d H:i'))->toBe('2026-12-03 10:00');
    });

    it('cierra de noche las pausas que quedaron abiertas de días anteriores', function () {
        $vieja = $this->svc->pause($this->barber, null, ($this->at)('18:00'));
        $otro = Barber::factory()->create();
        $deHoy = $this->svc->pause($otro, null, ($this->at)('00:00', '2026-12-03'));

        expect($this->svc->closeStalePauses(($this->at)('00:01', '2026-12-03')))->toBe(1)
            ->and($vieja->fresh()->ends_at->format('Y-m-d H:i'))->toBe('2026-12-03 00:00')
            ->and($deHoy->fresh()->ends_at)->toBeNull();
    });

    it('reanudar una pausa de un día anterior la cierra al final de ese día sin mover citas', function () {
        $manana = ($this->cita)('10:00', 20, '2026-12-03');
        $pause = $this->svc->pause($this->barber, null, ($this->at)('18:00'));

        $r = $this->svc->resume($pause, ($this->at)('09:00', '2026-12-03'));

        expect($r['moved'])->toBe(0)->and($r['canceled'])->toBe(0)
            ->and($pause->fresh()->ends_at->format('Y-m-d H:i'))->toBe('2026-12-03 00:00')
            ->and(($this->starts)($manana))->toBe(['10:00'])
            ->and($manana->fresh()->status)->toBe(AppointmentStatus::Scheduled);
    });
});

describe('posponer', function () {
    it('bloquea el lapso y propone nueva hora a las citas afectadas', function () {
        $a = ($this->cita)('10:10');
        $b = ($this->cita)('10:50');
        $c = ($this->cita)('12:00');
        $r = $this->svc->postpone($this->barber, 30, 'Se me dañó la máquina', ($this->at)('10:00'));

        expect(($this->starts)($a, $b, $c))->toBe(['10:30', '10:55', '12:00'])
            ->and($a->fresh()->status)->toBe(AppointmentStatus::Postponed)->and($b->fresh()->status)->toBe(AppointmentStatus::Postponed)
            ->and($c->fresh()->status)->toBe(AppointmentStatus::Scheduled)
            ->and($r['moved'])->toBe(2)
            ->and($r['contingency']->type)->toBe(ContingencyType::Postpone)->and($r['contingency']->ends_at->format('H:i'))->toBe('10:30')
            ->and($r['contingency']->reason)->toBe('Se me dañó la máquina');
    });

    it('avisa con la nueva hora y un enlace para confirmar o elegir otra', function () {
        $a = ($this->cita)('10:10', name: 'Ana');
        $a->customer->update(['phone' => '3001234567']);
        $this->svc->postpone($this->barber, 30, null, ($this->at)('10:00'));

        $m = NotificationLog::where('type', 'cita_pospuesta')->firstOrFail()->message;
        expect($m)->toContain('Ana')->toContain('de las 10:10 am')->toContain('10:30 a. m.')->toContain('Confirma o elige otra hora')->toContain('/reserva/'.$a->id);
    });

    it('valida el retraso', function (int $minutes) {
        $this->svc->postpone($this->barber, $minutes, null, ($this->at)('10:00'));
    })->with([0, 4, 481])->throws(BookingRuleException::class);

    it('mientras dura el retraso no se reserva con ese barbero', function () {
        Carbon::setTestNow('2026-12-02 10:00');
        $this->svc->postpone($this->barber, 120, null, ($this->at)('10:00'));
        expect(($this->valid)('11:00'))->toBeFalse()->and(($this->valid)('12:10'))->toBeTrue();
    });

    it('el cliente puede confirmar la nueva hora', function () {
        $a = ($this->cita)('10:10');
        $this->svc->postpone($this->barber, 30, null, ($this->at)('10:00'));
        app(AppointmentManager::class)->confirmPostponed($a->fresh(), ($this->at)('10:05'));
        expect($a->fresh()->status)->toBe(AppointmentStatus::Scheduled)->and(($this->starts)($a))->toBe(['10:30']);
    });

    it('confirmar solo vale para turnos pospuestos', function () {
        $a = ($this->cita)('11:00');
        expect(fn () => app(AppointmentManager::class)->confirmPostponed($a))->toThrow(BookingRuleException::class);
    });

    it('el cliente puede elegir otra hora aunque falte menos de 2 horas', function () {
        $a = ($this->cita)('10:10');
        $this->svc->postpone($this->barber, 30, null, ($this->at)('10:00'));
        Carbon::setTestNow('2026-12-02 10:05');
        $m = app(AppointmentManager::class);
        expect($m->customerCanChange($a->fresh()))->toBeTrue();

        $m->reschedule($a->fresh(), ($this->at)('15:00'), CarbonImmutable::parse('2026-12-02 10:05'));
        expect(($this->starts)($a))->toBe(['15:00'])->and($a->fresh()->status)->toBe(AppointmentStatus::Scheduled);
    });

    it('lo pospuesto sigue ocupando su nueva hora y sale en el Siguiente cuando llega', function () {
        $a = ($this->cita)('10:10');
        $this->svc->postpone($this->barber, 30, null, ($this->at)('10:00'));
        expect(($this->valid)('10:30'))->toBeFalse();

        $n = app(AttendanceService::class)->next($this->barber, ($this->at)('10:31'));
        expect($n['kind'])->toBe('cita')->and($n['appointment']->id)->toBe($a->id);
        app(AttendanceService::class)->start($a, ($this->at)('10:31'));
        expect($a->fresh()->status)->toBe(AppointmentStatus::InService);
    });

    it('con una pausa o posposición activa el Siguiente indica contingencia', function () {
        $this->svc->postpone($this->barber, 30, null, ($this->at)('10:00'));
        $n = app(AttendanceService::class)->next($this->barber, ($this->at)('10:05'));
        expect($n['kind'])->toBe('paused')->and($n['message'])->toContain('pospuestos hasta las 10:30 am');
    });
});

describe('cancelar el día', function () {
    it('cancela todo lo pendiente de hoy desde ahora y avisa con enlace para reprogramar', function () {
        $hecha = ($this->cita)('09:00');
        $hecha->update(['status' => AppointmentStatus::Completed]);
        $a = ($this->cita)('11:00', name: 'Ana');
        $a->customer->update(['phone' => '3001234567']);
        $b = ($this->cita)('15:00');
        $fila = app(QueueService::class)->join(['name' => 'Fila'], [$this->corte->id], $this->barber, ($this->at)('10:00'));
        $manana = ($this->cita)('11:00', 20, '2026-12-03');

        $r = $this->svc->cancelDay($this->barber, ($this->at)('00:00'), 'Cierre por duelo', ($this->at)('10:00'));

        expect($r['canceled'])->toBe(3)
            ->and($a->fresh()->status)->toBe(AppointmentStatus::Canceled)->and($b->fresh()->status)->toBe(AppointmentStatus::Canceled)
            ->and($fila->fresh()->status)->toBe(AppointmentStatus::Canceled)
            ->and($hecha->fresh()->status)->toBe(AppointmentStatus::Completed)
            ->and($manana->fresh()->status)->toBe(AppointmentStatus::Scheduled)
            ->and($a->fresh()->canceled_by)->toBe('barbero')->and($a->fresh()->cancel_reason)->toBe('Cierre por duelo')
            ->and($r['contingency']->type)->toBe(ContingencyType::CancelDay)
            ->and($r['contingency']->starts_at->format('Y-m-d H:i'))->toBe('2026-12-02 10:00')
            ->and($r['contingency']->ends_at->format('Y-m-d H:i'))->toBe('2026-12-03 00:00');

        $m = NotificationLog::where('type', 'cita_cancelada_contingencia')->where('recipient', '3001234567')->firstOrFail()->message;
        expect($m)->toContain('Elige una nueva hora')->toContain('/reserva/'.$a->id);
    });

    it('bloquea el resto del día para ese barbero pero no el siguiente', function () {
        Carbon::setTestNow('2026-12-02 10:00');
        $this->svc->cancelDay($this->barber, ($this->at)('00:00'), null, ($this->at)('10:00'));
        expect(($this->valid)('15:00'))->toBeFalse()->and(($this->valid)('10:00', '2026-12-03'))->toBeTrue();
    });

    it('puede cancelar un día futuro completo sin tocar hoy', function () {
        $hoy = ($this->cita)('15:00');
        $manana = ($this->cita)('11:00', 20, '2026-12-03');
        $r = $this->svc->cancelDay($this->barber, ($this->at)('00:00', '2026-12-03'), null, ($this->at)('10:00'));

        expect($r['canceled'])->toBe(1)->and($manana->fresh()->status)->toBe(AppointmentStatus::Canceled)->and($hoy->fresh()->status)->toBe(AppointmentStatus::Scheduled)
            ->and($r['contingency']->starts_at->format('Y-m-d H:i'))->toBe('2026-12-03 00:00');
        expect(($this->valid)('11:00', '2026-12-03'))->toBeFalse();
    });

    // Revisión, falla 2: cancelar un día futuro cancelaba y avisaba a la fila de hoy.
    it('cancelar un día futuro no cancela ni avisa a la fila de hoy', function () {
        $fila = app(QueueService::class)->join(['name' => 'Fila', 'phone' => '3001234567'], [$this->corte->id], $this->barber, ($this->at)('10:00'));
        $manana = ($this->cita)('11:00', 20, '2026-12-03');
        expect($this->svc->previewCancelDay($this->barber, ($this->at)('00:00', '2026-12-03'), ($this->at)('10:00')))->toBe(1);

        $r = $this->svc->cancelDay($this->barber, ($this->at)('00:00', '2026-12-03'), null, ($this->at)('10:00'));

        expect($r['canceled'])->toBe(1)
            ->and($manana->fresh()->status)->toBe(AppointmentStatus::Canceled)
            ->and($fila->fresh()->status)->toBe(AppointmentStatus::Queued)
            ->and(NotificationLog::where('appointment_id', $fila->id)->where('type', 'cita_cancelada_contingencia')->exists())->toBeFalse();
    });

    it('muestra cuántos turnos se cancelarían antes de confirmar', function () {
        ($this->cita)('11:00');
        ($this->cita)('15:00');
        ($this->cita)('11:00', 20, '2026-12-03');
        expect($this->svc->previewCancelDay($this->barber, ($this->at)('00:00'), ($this->at)('10:00')))->toBe(2)
            ->and($this->svc->previewCancelDay($this->barber, ($this->at)('00:00', '2026-12-03'), ($this->at)('10:00')))->toBe(1);
    });

    it('rechaza cancelar un día que ya pasó o con una contingencia activa', function () {
        expect(fn () => $this->svc->cancelDay($this->barber, ($this->at)('00:00', '2026-12-01'), null, ($this->at)('10:00')))->toThrow(BookingRuleException::class, 'ya pasó');
        $this->svc->pause($this->barber, null, ($this->at)('10:00'));
        expect(fn () => $this->svc->cancelDay($this->barber, ($this->at)('00:00'), null, ($this->at)('10:05')))->toThrow(BookingRuleException::class, 'activa');
    });

    it('permite reprogramar con los mismos servicios y cliente', function () {
        $a = ($this->cita)('11:00', name: 'Ana');
        $a->customer->update(['phone' => '3001234567']);
        $this->svc->cancelDay($this->barber, ($this->at)('00:00'), null, ($this->at)('10:00'));

        $new = app(AppointmentManager::class)->rebook($a->fresh(), ($this->at)('11:00', '2026-12-03'), CarbonImmutable::parse('2026-12-02 10:00'));

        expect($new->id)->not->toBe($a->id)->and($new->customer_id)->toBe($a->customer_id)->and($new->starts_at->format('Y-m-d H:i'))->toBe('2026-12-03 11:00')
            ->and($new->services->pluck('service_id')->all())->toBe([$this->corte->id])->and($new->status)->toBe(AppointmentStatus::Scheduled);
    });

    it('no se pueden reprogramar turnos cancelados por el cliente', function () {
        $a = ($this->cita)('11:00');
        app(AppointmentManager::class)->cancelByCustomer($a, CarbonImmutable::parse('2026-12-02 09:00'));
        expect(fn () => app(AppointmentManager::class)->rebook($a->fresh(), ($this->at)('11:00', '2026-12-03')))->toThrow(BookingRuleException::class);
    });
});
