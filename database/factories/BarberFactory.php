<?php

namespace Database\Factories;

use App\Models\Barber;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Barber> */
class BarberFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => null, 'name' => fake()->firstName(), 'is_active' => true];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
