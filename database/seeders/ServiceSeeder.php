<?php

namespace Database\Seeders;

use App\Models\Service;
use Illuminate\Database\Seeder;

class ServiceSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['Corte normal', 20, 20000],
            ['Barba', 10, 10000],
            ['Cejas', 10, 5000],
            ['Corte con diseño', 40, 35000],
        ] as [$name, $minutes, $price]) {
            Service::firstOrCreate(['name' => $name], ['duration_minutes' => $minutes, 'price' => $price, 'is_active' => true]);
        }
    }
}
