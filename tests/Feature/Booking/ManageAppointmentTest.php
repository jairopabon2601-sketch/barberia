<?php

use App\Enums\AppointmentStatus;
use App\Exceptions\BookingRuleException;
use App\Exceptions\SlotUnavailableException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Services\AppointmentManager;
use App\Services\Availability\AvailabilityService;
use App\Services\BookingNotifier;
use App\Services\SettingsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\ScheduleSeeder;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 08:00');
    $this->seed(ScheduleSeeder::class);
    $this->barber = Barber::factory()->create();
    $service = Service::factory()->create(['name' => 'Corte normal', 'duration_minutes' => 20, 'price' => 20000]);
    $this->appointment = Appointment::factory()->at('2026-12-02 10:00')->create(['barber_id' => $this->barber->id]);
    $this->appointment->services()->create(['service_id' => $service->id, 'name' => 'Corte normal', 'duration_minutes' => 20, 'price' => 20000]);
    $this->url = app(BookingNotifier::class)->manageUrl($this->appointment);
    $this->manager = app(AppointmentManager::class);
});

afterEach(fn () => Carbon::setTestNow());

describe('enlace firmado', function () {
    it('abre con la firma correcta', function () {
        $this->get($this->url)->assertOk()->assertSee('Turno confirmado')->assertSee('Corte normal');
    });

    it('rechaza el enlace sin firma o alterado', function () {
        $this->get(route('booking.show', $this->appointment))->assertForbidden();
        $this->get(preg_replace('/signature=[0-9a-f]+/', 'signature=deadbeef', $this->url))->assertForbidden();
        $other = Appointment::factory()->at('2026-12-02 15:00')->create(['barber_id' => $this->barber->id]);
        $this->get(str_replace('/reserva/'.$this->appointment->id, '/reserva/'.$other->id, $this->url))->assertForbidden();
    });

    it('vence cuando la cita ya pasó (un día después)', function () {
        Carbon::setTestNow('2026-12-03 10:01');
        $this->get($this->url)->assertForbidden();
    });
});

describe('ventana de cambio del cliente', function () {
    it('permite cambiar hasta exactamente 2 horas antes', function () {
        expect($this->manager->customerCanChange($this->appointment, CarbonImmutable::parse('2026-12-02 08:00')))->toBeTrue()
            ->and($this->manager->customerCanChange($this->appointment, CarbonImmutable::parse('2026-12-02 08:01')))->toBeFalse();
    });

    it('el límite sale de la regla limite_cambio_cliente', function () {
        app(SettingsService::class)->update(['limite_cambio_cliente' => 30]);
        expect($this->manager->customerCanChange($this->appointment, CarbonImmutable::parse('2026-12-02 09:30')))->toBeTrue();
    });

    it('no permite cambiar citas que no estén agendadas', function () {
        $this->appointment->update(['status' => AppointmentStatus::Canceled]);
        expect($this->manager->customerCanChange($this->appointment))->toBeFalse();
    });
});

describe('cancelar', function () {
    it('cancela y registra quién canceló', function () {
        $this->manager->cancelByCustomer($this->appointment);
        $a = $this->appointment->fresh();
        expect($a->status)->toBe(AppointmentStatus::Canceled)->and($a->canceled_by)->toBe('cliente');
    });

    it('libera el horario para otras reservas', function () {
        $this->manager->cancelByCustomer($this->appointment);
        $av = app(AvailabilityService::class);
        expect($av->isSlotValid($this->barber, CarbonImmutable::parse('2026-12-02 10:00'), 20))->toBeTrue();
    });

    it('rechaza cancelar fuera del límite', function () {
        Carbon::setTestNow('2026-12-02 08:30');
        expect(fn () => $this->manager->cancelByCustomer($this->appointment))->toThrow(BookingRuleException::class, 'Ya no puedes');
        expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Scheduled);
    });

    it('desde la pantalla cancela y manda el aviso', function () {
        Livewire::test('pages::booking-manage', ['appointment' => $this->appointment])
            ->call('cancelAppointment')->assertSee('Turno cancelado');
        expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Canceled)
            ->and(NotificationLog::where('type', 'cita_cancelada')->count())->toBe(1);
    });

    it('desde la pantalla no deja cancelar fuera de plazo y oculta los botones', function () {
        Carbon::setTestNow('2026-12-02 09:00');
        Livewire::test('pages::booking-manage', ['appointment' => $this->appointment])
            ->assertSee('Ya no puedes cambiar ni cancelar')->assertDontSee('Cancelar turno')
            ->call('cancelAppointment')->assertHasErrors('cancel');
        expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Scheduled);
    });
});

describe('cambiar hora', function () {
    it('mueve la cita conservando la duración y avisa', function () {
        $this->manager->reschedule($this->appointment, CarbonImmutable::parse('2026-12-03 15:00'));
        $a = $this->appointment->fresh();
        expect($a->starts_at->format('Y-m-d H:i'))->toBe('2026-12-03 15:00')->and($a->ends_at->format('H:i'))->toBe('15:20')
            ->and(NotificationLog::where('type', 'cita_cambiada')->count())->toBe(1);
    });

    it('permite elegir una hora que solapa con la propia cita', function () {
        $this->manager->reschedule($this->appointment, CarbonImmutable::parse('2026-12-02 10:10'));
        expect($this->appointment->fresh()->starts_at->format('H:i'))->toBe('10:10');
    });

    it('rechaza una hora ocupada y deja la cita como estaba', function () {
        Appointment::factory()->at('2026-12-03 15:00')->create(['barber_id' => $this->barber->id]);
        expect(fn () => $this->manager->reschedule($this->appointment, CarbonImmutable::parse('2026-12-03 15:00')))
            ->toThrow(SlotUnavailableException::class);
        expect($this->appointment->fresh()->starts_at->format('Y-m-d H:i'))->toBe('2026-12-02 10:00');
    });

    it('rechaza cambiar fuera del límite', function () {
        Carbon::setTestNow('2026-12-02 09:00');
        expect(fn () => $this->manager->reschedule($this->appointment, CarbonImmutable::parse('2026-12-03 15:00')))
            ->toThrow(BookingRuleException::class);
    });

    it('desde la pantalla: elegir día y hora y confirmar', function () {
        Livewire::test('pages::booking-manage', ['appointment' => $this->appointment])
            ->call('startReschedule')->call('selectDate', '2026-12-04')->call('selectTime', '11:00')
            ->call('confirmReschedule')->assertHasNoErrors()->assertSee('Cambiamos tu turno');
        expect($this->appointment->fresh()->starts_at->format('Y-m-d H:i'))->toBe('2026-12-04 11:00');
    });

    it('la pantalla no deja manipular el id de la cita', function () {
        Livewire::test('pages::booking-manage', ['appointment' => $this->appointment])
            ->set('appointmentId', 999)->assertStatus(500);
    })->throws(Exception::class);
});
