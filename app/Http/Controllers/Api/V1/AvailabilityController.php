<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Availability\AvailabilityService;
use App\Services\ServiceCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AvailabilityController extends Controller
{
    public function dates(Request $request, AvailabilityService $availability, ServiceCatalog $catalog): JsonResponse
    {
        $duration = $this->duration($request, $catalog);
        $open = $availability->openDays();

        return response()->json(['data' => $open->map(fn (CarbonImmutable $d) => [
            'date' => $d->toDateString(),
            'has_slots' => $availability->slotsForDate($d, $duration)->isNotEmpty(),
        ])->values(), 'duration_minutes' => $duration]);
    }

    public function slots(Request $request, AvailabilityService $availability, ServiceCatalog $catalog): JsonResponse
    {
        $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $duration = $this->duration($request, $catalog);

        return response()->json([
            'data' => $availability->slotsForDate(CarbonImmutable::parse($request->query('date')), $duration)->map->toIso8601String()->values(),
            'duration_minutes' => $duration,
        ]);
    }

    private function duration(Request $request, ServiceCatalog $catalog): int
    {
        $request->validate(['service_ids' => ['required', 'array', 'min:1'], 'service_ids.*' => ['integer']]);

        return (int) $catalog->selection(array_values(array_map('intval', (array) $request->query('service_ids'))))->sum('duration_minutes');
    }
}
