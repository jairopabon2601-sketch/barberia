<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Calendario de reservas: cuántas hay cada día de un mes y el detalle de un día.
 * Con $barber null reúne a todos los barberos (solo lo usa el administrador).
 * Cuenta citas y atenciones; no cuenta las canceladas ni la fila en espera.
 */
class CalendarService
{
    public function __construct(private readonly ScheduleService $schedules) {}

    /**
     * @return array<string, array{total: int, pending: int, done: int, canceled: int, open: bool}>
     *                                                                                              Por fecha (Y-m-d) de todos los días del mes; `open` = algún barbero atiende ese día.
     */
    public function month(?Barber $barber, CarbonInterface $month): array
    {
        $first = CarbonImmutable::instance($month)->startOfMonth();
        $last = $first->endOfMonth();

        $rows = Appointment::query()
            ->when($barber, fn ($q) => $q->where('barber_id', $barber->id))
            ->whereBetween('starts_at', [$first, $last])
            ->where('status', '!=', AppointmentStatus::Queued->value)
            ->get(['id', 'starts_at', 'status'])
            ->groupBy(fn (Appointment $a) => $a->starts_at->toDateString());

        $barbers = $barber ? collect([$barber]) : Barber::active()->get();
        $days = [];

        for ($day = $first; $day <= $last; $day = $day->addDay()) {
            $list = $rows->get($day->toDateString(), collect());
            $count = fn (array $statuses) => $list->filter(fn (Appointment $a) => in_array($a->status, $statuses, true))->count();

            $days[$day->toDateString()] = [
                'total' => $count([AppointmentStatus::Scheduled, AppointmentStatus::Postponed, AppointmentStatus::InService, AppointmentStatus::Completed, AppointmentStatus::NoShow]),
                'pending' => $count([AppointmentStatus::Scheduled, AppointmentStatus::Postponed, AppointmentStatus::InService]),
                'done' => $count([AppointmentStatus::Completed]),
                'canceled' => $count([AppointmentStatus::Canceled]),
                'open' => $barbers->contains(fn (Barber $b) => $this->schedules->isOpen($b, $day)),
            ];
        }

        return $days;
    }

    /**
     * Turnos de un día, en orden. Por defecto sin canceladas ni la fila en espera.
     *
     * @return Collection<int, Appointment>
     */
    public function day(?Barber $barber, CarbonInterface $date, bool $withCanceled = false): Collection
    {
        $excluded = [AppointmentStatus::Queued->value];
        if (! $withCanceled) {
            $excluded[] = AppointmentStatus::Canceled->value;
        }

        return Appointment::with(['customer', 'services', 'barber'])
            ->when($barber, fn ($q) => $q->where('barber_id', $barber->id))
            ->whereDate('starts_at', CarbonImmutable::instance($date)->toDateString())
            ->whereNotIn('status', $excluded)
            ->orderBy('starts_at')->orderBy('id')
            ->get();
    }

    /**
     * Barbero a mostrar: el barbero ve solo el suyo; el administrador puede elegir uno o ver todos (null).
     *
     * @throws AuthorizationException
     */
    public function scopeFor(User $user, ?int $barberId, BarberAccess $access): ?Barber
    {
        if ($user->isAdmin()) {
            return $barberId ? $access->resolve($user, $barberId) : null;
        }

        return $access->resolve($user, $barberId);
    }
}
