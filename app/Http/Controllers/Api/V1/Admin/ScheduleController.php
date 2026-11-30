<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Barber;
use App\Services\ScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Horario general (sin barbero) o propio de un barbero. */
class ScheduleController extends Controller
{
    public function show(ScheduleService $schedules, ?Barber $barber = null): JsonResponse
    {
        return response()->json(['week' => $schedules->week($barber), 'inherits_general' => $barber && ! $barber->hasOwnSchedule()]);
    }

    public function update(Request $request, ScheduleService $schedules, ?Barber $barber = null): JsonResponse
    {
        $data = $request->validate(['week' => ['required', 'array'], 'week.*' => ['array'], 'week.*.*.start' => ['nullable', 'string'], 'week.*.*.end' => ['nullable', 'string']]);
        $schedules->saveWeek($barber, $data['week']);

        return response()->json(['week' => $schedules->week($barber)]);
    }

    public function inherit(ScheduleService $schedules, Barber $barber): JsonResponse
    {
        $schedules->inheritGeneral($barber);

        return response()->json(['week' => $schedules->week(null), 'inherits_general' => true]);
    }
}
