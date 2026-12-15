<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Models\Appointment;
use App\Services\AppointmentManager;
use App\Services\Availability\AvailabilityService;
use App\Services\BookingNotifier;
use App\Support\LocalTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Gestión de una cita con los enlaces firmados (sin cuenta). */
class ManageBookingController extends Controller
{
    public function show(Appointment $appointment, AppointmentManager $manager, BookingNotifier $notifier): JsonResponse
    {
        return response()->json([
            'data' => Presenter::appointment($appointment),
            'can_change' => $manager->customerCanChange($appointment),
            'can_rebook' => $appointment->status->value === 'cancelado' && $appointment->canceled_by === 'barbero',
            'links' => $notifier->apiLinks($appointment),
        ]);
    }

    /** Horas libres para cambiar la cita (sin contar la propia). El enlace admite &date=YYYY-MM-DD. */
    public function slots(Request $request, Appointment $appointment, AvailabilityService $availability): JsonResponse
    {
        $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => $availability
            ->slotsForDate(CarbonImmutable::parse($request->query('date')), $appointment->durationMinutes(), null, $appointment->id)
            ->map->toIso8601String()->values()]);
    }

    public function reschedule(Request $request, Appointment $appointment, AppointmentManager $manager): JsonResponse
    {
        $data = $request->validate(['starts_at' => ['required', 'date']]);

        return response()->json(['data' => Presenter::appointment($manager->reschedule($appointment, LocalTime::parse($data['starts_at'])))]);
    }

    public function cancel(Appointment $appointment, AppointmentManager $manager, BookingNotifier $notifier): JsonResponse
    {
        $canceled = $manager->cancelByCustomer($appointment);
        $notifier->canceled($canceled);

        return response()->json(['data' => Presenter::appointment($canceled)]);
    }

    public function confirm(Appointment $appointment, AppointmentManager $manager): JsonResponse
    {
        return response()->json(['data' => Presenter::appointment($manager->confirmPostponed($appointment))]);
    }

    /** Reprogramar un turno cancelado por el barbero: crea una cita nueva. */
    public function rebook(Request $request, Appointment $appointment, AppointmentManager $manager, BookingNotifier $notifier): JsonResponse
    {
        $data = $request->validate(['starts_at' => ['required', 'date']]);
        $new = $manager->rebook($appointment, LocalTime::parse($data['starts_at']));

        return response()->json(['data' => Presenter::appointment($new), 'links' => $notifier->apiLinks($new)], 201);
    }
}
