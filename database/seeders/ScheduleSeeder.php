<?php

namespace Database\Seeders;

use App\Models\Schedule;
use Illuminate\Database\Seeder;

class ScheduleSeeder extends Seeder
{
    /** Horario general por defecto: lunes a sábado 9–13 y 14–19; domingo cerrado. */
    public function run(): void
    {
        if (Schedule::whereNull('barber_id')->exists()) {
            return;
        }

        foreach (range(1, 6) as $weekday) {
            foreach ([['09:00', '13:00'], ['14:00', '19:00']] as [$start, $end]) {
                Schedule::create(['barber_id' => null, 'weekday' => $weekday, 'start_time' => $start, 'end_time' => $end]);
            }
        }
    }
}
