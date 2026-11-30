<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\GapOpening;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Datos del panel del barbero (los usan la pantalla Livewire y la API). */
class PanelService
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly QueueService $queue,
        private readonly GapService $gaps,
        private readonly ContingencyService $contingencies,
    ) {}

    /**
     * Citas y atenciones de hoy (sin canceladas ni la fila en espera).
     *
     * @return Collection<int, Appointment>
     */
    public function agenda(Barber $barber, ?CarbonInterface $now = null): Collection
    {
        $now = CarbonImmutable::instance($now ?? now());

        return Appointment::with(['customer', 'services', 'barber'])
            ->where('barber_id', $barber->id)
            ->whereDate('starts_at', $now->toDateString())
            ->whereNotIn('status', [AppointmentStatus::Canceled->value, AppointmentStatus::Queued->value])
            ->orderBy('starts_at')->get();
    }

    /** @return array{count: int, amount: int} */
    public function stats(Barber $barber, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $done = Appointment::where('barber_id', $barber->id)
            ->where('status', AppointmentStatus::Completed->value)
            ->whereDate('finished_at', $now->toDateString());

        return ['count' => (clone $done)->count(), 'amount' => (int) (clone $done)->sum('amount_charged')];
    }

    /**
     * @return array{barber: Barber, now: CarbonImmutable, next: array{kind: string, appointment: Appointment|null, overdue: bool, next_cita: Appointment|null, waiting: int, message: string}, queue: Collection<int, array{position: int, appointment: Appointment, start: CarbonImmutable, end: CarbonImmutable, fits_today: bool}>, agenda: Collection<int, Appointment>, gaps: list<array{start: CarbonImmutable, end: CarbonImmutable, minutes: int, opening: GapOpening|null}>, stats: array{count: int, amount: int}, contingency: Contingency|null}
     */
    public function snapshot(Barber $barber, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());

        return [
            'barber' => $barber,
            'now' => $now,
            'next' => $this->attendance->next($barber, $now),
            'queue' => $this->queue->entries($barber, $now),
            'agenda' => $this->agenda($barber, $now),
            'gaps' => $this->gaps->freeIntervals($barber, $now),
            'stats' => $this->stats($barber, $now),
            'contingency' => $this->contingencies->active($barber, $now),
        ];
    }
}
