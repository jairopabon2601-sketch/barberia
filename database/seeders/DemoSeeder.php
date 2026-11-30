<?php

namespace Database\Seeders;

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\WaitlistSlot;
use App\Enums\WaitlistStatus;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\Service;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Services\AppointmentBooker;
use App\Services\Availability\AvailabilityService;
use App\Services\BarberManager;
use App\Services\GapService;
use App\Services\QueueService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Datos de demostración (NUNCA en producción): 3 barberos, clientes, historial,
 * reservas futuras (creadas con las mismas reglas que la web), fila, un hueco abierto
 * y una inscripción en lista de espera. Usa el canal "log": no envía mensajes reales.
 *
 *   php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'demo-1234';

    /** @var list<array{string, string}> */
    private const CUSTOMERS = [
        ['Andrés Gómez', '3001112201'], ['María López', '3001112202'], ['Juan Pérez', '3001112203'], ['Laura Ramírez', '3001112204'],
        ['Camilo Torres', '3001112205'], ['Daniela Rojas', '3001112206'], ['Santiago Vargas', '3001112207'], ['Valentina Cruz', '3001112208'],
        ['Sebastián Mora', '3001112209'], ['Paula Castro', '3001112210'], ['Felipe Ortiz', '3001112211'], ['Natalia Silva', '3001112212'],
        ['Mateo Herrera', '3001112213'], ['Luisa Díaz', '3001112214'], ['Esteban Ríos', '3001112215'],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoSeeder no se puede correr en producción.');
        }
        if (Customer::where('phone', self::CUSTOMERS[0][1])->exists()) {
            $this->command?->warn('Ya hay datos de demostración. Para empezar de cero: php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder');

            return;
        }

        config(['notifications.driver' => 'log']); // nunca mensajes reales con datos de mentira
        mt_srand(2026);

        $this->call(DatabaseSeeder::class);
        $barbers = $this->barbers();
        $customers = collect(self::CUSTOMERS)->map(fn ($c) => Customer::create(['name' => $c[0], 'phone' => $c[1]]));
        $services = Service::active()->orderBy('id')->get();

        $this->history($barbers, $customers, $services);
        $this->upcoming($customers->slice(0, 12), $services);
        $this->today($customers->slice(12), $barbers);

        $this->command?->info('Datos de demostración listos. Barberos: carlos@barberia.test y miguel@barberia.test (clave: '.self::PASSWORD.'); administrador: '.config('barberia.admin.email').'.');
    }

    /** @return Collection<int, Barber> */
    private function barbers()
    {
        $manager = app(BarberManager::class);
        foreach ([['Carlos Ruiz', 'carlos@barberia.test'], ['Miguel Torres', 'miguel@barberia.test']] as [$name, $email]) {
            if (! User::where('email', $email)->exists()) {
                $manager->save(['name' => $name, 'email' => $email, 'password' => self::PASSWORD, 'is_active' => true]);
            }
        }

        return Barber::active()->orderBy('id')->get();
    }

    /**
     * Atenciones completadas de los últimos días (para que los números del panel no estén vacíos).
     *
     * @param  Collection<int, Barber>  $barbers
     * @param  Collection<int, Customer>  $customers
     * @param  Collection<int, Service>  $services
     */
    private function history(Collection $barbers, Collection $customers, Collection $services): void
    {
        $now = CarbonImmutable::now();
        for ($d = 1; $d <= 6; $d++) {
            $day = $now->subDays($d)->startOfDay();
            foreach ($barbers as $barber) {
                $cursor = $day->setTime(9, 0);
                foreach (range(1, mt_rand(3, 6)) as $i) {
                    $service = $services[mt_rand(0, $services->count() - 1)];
                    $start = $cursor->addMinutes(mt_rand(0, 20));
                    $end = $start->addMinutes($service->duration_minutes);
                    $a = Appointment::create([
                        'type' => mt_rand(0, 2) ? AppointmentType::Booking : AppointmentType::Queue,
                        'origin' => mt_rand(0, 2) ? AppointmentOrigin::Web : AppointmentOrigin::Local,
                        'barber_id' => $barber->id,
                        'customer_id' => $customers->random()->id,
                        'starts_at' => $start, 'ends_at' => $end,
                        'status' => AppointmentStatus::Completed,
                        'amount_charged' => $service->price,
                        'arrived_at' => $start, 'started_at' => $start, 'finished_at' => $end,
                    ]);
                    $a->services()->create(['service_id' => $service->id, 'name' => $service->name, 'duration_minutes' => $service->duration_minutes, 'price' => $service->price]);
                    $cursor = $end->addMinutes(mt_rand(15, 50));
                }
            }
        }
    }

    /**
     * Reservas futuras en los próximos días abiertos, vía AppointmentBooker (respetan todas las reglas).
     *
     * @param  Collection<int, Customer>  $customers
     * @param  Collection<int, Service>  $services
     */
    private function upcoming(Collection $customers, Collection $services): void
    {
        $availability = app(AvailabilityService::class);
        $booker = app(AppointmentBooker::class);
        $days = $availability->openDays()->take(4)->values();

        foreach ($customers->values() as $i => $customer) {
            $day = $days[$i % max(1, $days->count())] ?? null;
            if (! $day) {
                break;
            }
            $picked = $services->random(mt_rand(1, 2));
            $slots = $availability->slotsForDate($day, (int) $picked->sum('duration_minutes'));
            if ($slots->isEmpty()) {
                continue;
            }
            $booker->book(['name' => $customer->name, 'phone' => $customer->phone], array_values(array_map('intval', $picked->pluck('id')->all())), $slots[mt_rand(0, $slots->count() - 1)]);
        }
    }

    /**
     * Si el negocio está abierto ahora: personas en la fila, un hueco abierto y una inscripción en espera.
     *
     * @param  Collection<int, Customer>  $walkIns
     * @param  Collection<int, Barber>  $barbers
     */
    private function today(Collection $walkIns, Collection $barbers): void
    {
        $now = CarbonImmutable::now();
        $queue = app(QueueService::class);
        $first = $barbers->first();
        $corte = Service::active()->orderBy('id')->first();
        $barba = Service::active()->orderBy('id')->skip(1)->first();

        foreach ($walkIns as $i => $c) {
            try {
                $queue->join(['name' => $c->name, 'phone' => $i === 0 ? $c->phone : null], [$i === 0 ? $corte->id : $barba->id], $first, $now);
            } catch (\Throwable) {
                break; // cerrado o sin tiempo hoy
            }
        }

        $gaps = app(GapService::class);
        foreach ($barbers as $barber) {
            $gap = collect($gaps->freeIntervals($barber, $now))->first(fn ($g) => ! $g['opening']);
            if ($gap) {
                $gaps->open($barber, $gap['start'], $gap['end'], now: $now);
                break;
            }
        }

        $next = app(AvailabilityService::class)->openDays()->skip(1)->first();
        if ($next) {
            WaitlistEntry::create([
                'name' => 'Cliente en espera', 'phone' => '3001112299', 'date' => $next->toDateString(), 'slot' => WaitlistSlot::Any,
                'service_ids' => [$corte->id], 'duration_minutes' => $corte->duration_minutes, 'status' => WaitlistStatus::Waiting,
            ]);
        }
    }
}
