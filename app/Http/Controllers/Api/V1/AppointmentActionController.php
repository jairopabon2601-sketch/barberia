<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Models\Appointment;
use App\Services\AppointmentManager;
use App\Services\AttendanceService;
use App\Services\BarberAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Acciones del barbero sobre un turno: atender, finalizar, no llegó, liberar cupo. */
class AppointmentActionController extends Controller
{
    public function __construct(private readonly BarberAccess $access) {}

    public function attend(Request $request, Appointment $appointment, AttendanceService $attendance): JsonResponse
    {
        $this->authorizeFor($request, $appointment);

        return $this->respond($attendance->start($appointment));
    }

    public function finish(Request $request, Appointment $appointment, AttendanceService $attendance): JsonResponse
    {
        $this->authorizeFor($request, $appointment);
        $data = $request->validate(['amount' => ['nullable', 'integer', 'min:0', 'max:10000000']]);

        return $this->respond($attendance->finish($appointment, $data['amount'] ?? $attendance->suggestedAmount($appointment)));
    }

    public function noShow(Request $request, Appointment $appointment, AttendanceService $attendance): JsonResponse
    {
        $this->authorizeFor($request, $appointment);

        return $this->respond($attendance->markNoShow($appointment));
    }

    /** "Liberar cupo": cancela con motivo opcional y opción de avisar al cliente. */
    public function cancel(Request $request, Appointment $appointment, AppointmentManager $manager): JsonResponse
    {
        $this->authorizeFor($request, $appointment);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255'], 'notify' => ['nullable', 'boolean']]);

        return $this->respond($manager->cancelByBarber($appointment, $data['reason'] ?? null, (bool) ($data['notify'] ?? false)));
    }

    private function authorizeFor(Request $request, Appointment $appointment): void
    {
        abort_unless($this->access->canAccess($request->user(), $appointment->barber), 403, 'Ese turno no es de tu agenda.');
    }

    private function respond(Appointment $appointment): JsonResponse
    {
        return response()->json(['data' => Presenter::appointment($appointment->fresh())]);
    }
}
