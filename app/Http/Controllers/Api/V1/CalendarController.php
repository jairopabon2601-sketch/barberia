<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Services\BarberAccess;
use App\Services\CalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CalendarController extends Controller
{
    /**
     * Reservas por día de un mes (`?month=2026-12`) y, si se pide `date`, el detalle de ese día.
     * El administrador puede pasar `barber_id` (sin él ve todos); un barbero solo ve su agenda.
     */
    public function show(Request $request, CalendarService $calendar, BarberAccess $access): JsonResponse
    {
        $data = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'barber_id' => ['nullable', 'integer'],
            'with_canceled' => ['nullable', 'boolean'],
        ]);

        $barber = $calendar->scopeFor($request->user(), $data['barber_id'] ?? null, $access);
        $monthKey = $data['month'] ?? (isset($data['date']) ? substr($data['date'], 0, 7) : now()->format('Y-m'));
        $month = CarbonImmutable::createFromFormat('!Y-m', $monthKey);

        $payload = [
            'month' => $month->format('Y-m'),
            'barber_id' => $barber?->id,
            'days' => collect($calendar->month($barber, $month))->map(fn (array $d, string $date) => ['date' => $date] + $d)->values(),
        ];

        if (! empty($data['date'])) {
            $payload['day'] = [
                'date' => $data['date'],
                'appointments' => $calendar->day($barber, CarbonImmutable::parse($data['date']), (bool) ($data['with_canceled'] ?? false))
                    ->map(fn ($a) => Presenter::appointment($a))->values(),
            ];
        }

        return response()->json($payload);
    }
}
