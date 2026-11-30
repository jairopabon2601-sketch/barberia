<?php

namespace Database\Factories;

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Appointment> */
class AppointmentFactory extends Factory
{
    public function definition(): array
    {
        $start = now()->addDay()->setTime(10, 0);

        return [
            'type' => AppointmentType::Booking,
            'origin' => AppointmentOrigin::Web,
            'barber_id' => Barber::factory(),
            'customer_id' => Customer::factory(),
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes(20),
            'status' => AppointmentStatus::Scheduled,
        ];
    }

    /** Cita que empieza a la hora dada y dura $minutes (sin limpieza). */
    public function at(string $datetime, int $minutes = 20): static
    {
        return $this->state(fn () => [
            'starts_at' => $start = Carbon::parse($datetime),
            'ends_at' => $start->copy()->addMinutes($minutes),
        ]);
    }

    public function status(AppointmentStatus $status): static
    {
        return $this->state(['status' => $status]);
    }
}
