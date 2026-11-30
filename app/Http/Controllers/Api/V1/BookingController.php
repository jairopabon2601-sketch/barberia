<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Rules\ColombianMobile;
use App\Services\AppointmentBooker;
use App\Services\BookingNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookingController extends Controller
{
    /** Reserva pública (sin cuenta): nombre, celular, servicios y hora. */
    public function store(Request $request, AppointmentBooker $booker, BookingNotifier $notifier): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'phone' => ['required', new ColombianMobile],
            'service_ids' => ['required', 'array', 'min:1'],
            'service_ids.*' => ['integer'],
            'starts_at' => ['required', 'date'],
        ]);

        $appointment = $booker->book(
            ['name' => trim($data['name']), 'phone' => $data['phone']],
            array_values(array_map('intval', $data['service_ids'])),
            CarbonImmutable::parse($data['starts_at']),
        );

        return response()->json(['data' => Presenter::appointment($appointment), 'links' => $notifier->apiLinks($appointment)], 201);
    }
}
