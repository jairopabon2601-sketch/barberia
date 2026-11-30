<?php

namespace App\Services;

use App\Models\Barber;
use App\Models\Schedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Horario de atención. Una sola tabla: barber_id NULL = general.
 * Un día sin rangos es un día cerrado. Un barbero con al menos un rango
 * propio usa solo su horario; sin rangos propios hereda el general.
 */
class ScheduleService
{
    public const WEEKDAYS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    /**
     * Rangos efectivos de un barbero (o del general) en una fecha.
     *
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable}>
     */
    public function rangesFor(?Barber $barber, CarbonInterface $date): array
    {
        $date = CarbonImmutable::instance($date)->startOfDay();
        $barberId = $barber && $barber->hasOwnSchedule() ? $barber->id : null;

        return array_values(Schedule::query()
            ->where('barber_id', $barberId)
            ->where('weekday', $date->isoWeekday())
            ->orderBy('start_time')
            ->get()
            ->map(fn (Schedule $s) => [
                'start' => $date->setTimeFromTimeString($s->start_time),
                'end' => $date->setTimeFromTimeString($s->end_time),
            ])
            ->all());
    }

    public function isOpen(?Barber $barber, CarbonInterface $date): bool
    {
        return $this->rangesFor($barber, $date) !== [];
    }

    /**
     * Semana editable: [weekday => [['start' => 'HH:MM', 'end' => 'HH:MM'], ...]]
     *
     * @return array<int, list<array{start: string, end: string}>>
     */
    public function week(?Barber $barber): array
    {
        $week = array_fill_keys(array_keys(self::WEEKDAYS), []);

        Schedule::query()->where('barber_id', $barber?->id)->orderBy('start_time')->get()
            ->each(function (Schedule $s) use (&$week) {
                $week[$s->weekday][] = ['start' => substr($s->start_time, 0, 5), 'end' => substr($s->end_time, 0, 5)];
            });

        return $week;
    }

    /**
     * Valida y reemplaza la semana completa del horario general o de un barbero.
     *
     * @param  array<int, list<array{start: string, end: string}>>  $week
     *
     * @throws ValidationException
     */
    public function saveWeek(?Barber $barber, array $week): void
    {
        $rows = $this->validated($week);

        DB::transaction(function () use ($barber, $rows) {
            Schedule::where('barber_id', $barber?->id)->delete();
            foreach ($rows as $row) {
                Schedule::create($row + ['barber_id' => $barber?->id]);
            }
        });
    }

    /** Copia el horario general como punto de partida del horario propio. */
    public function customize(Barber $barber): void
    {
        if ($barber->hasOwnSchedule()) {
            return;
        }
        $this->saveWeek($barber, $this->week(null));
    }

    /** Vuelve a heredar el horario general. */
    public function inheritGeneral(Barber $barber): void
    {
        Schedule::where('barber_id', $barber->id)->delete();
    }

    /**
     * @param  array<int|string, mixed>  $week
     * @return list<array{weekday: int, start_time: string, end_time: string}>
     */
    private function validated(array $week): array
    {
        $rows = [];
        $errors = [];

        foreach ($week as $weekday => $ranges) {
            if (! isset(self::WEEKDAYS[$weekday])) {
                continue;
            }
            $clean = [];
            foreach ($ranges as $i => $range) {
                $start = $range['start'] ?? '';
                $end = $range['end'] ?? '';
                if ($start === '' && $end === '') {
                    continue; // fila vacía
                }
                if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end)) {
                    $errors["week.$weekday.$i.start"] = self::WEEKDAYS[$weekday].': hora inválida.';

                    continue;
                }
                if ($end <= $start) {
                    $errors["week.$weekday.$i.end"] = self::WEEKDAYS[$weekday].': la hora de cierre debe ser posterior a la de apertura.';

                    continue;
                }
                $clean[] = ['start' => $start, 'end' => $end];
            }

            usort($clean, fn ($a, $b) => strcmp($a['start'], $b['start']));
            foreach ($clean as $i => $range) {
                if ($i > 0 && $range['start'] < $clean[$i - 1]['end']) {
                    $errors["week.$weekday"] = self::WEEKDAYS[$weekday].': hay rangos que se cruzan.';
                }
                $rows[] = ['weekday' => (int) $weekday, 'start_time' => $range['start'].':00', 'end_time' => $range['end'].':00'];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }
}
