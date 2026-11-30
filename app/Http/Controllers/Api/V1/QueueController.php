<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Models\Barber;
use App\Services\BarberAccess;
use App\Services\QueueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QueueController extends Controller
{
    /** Anota a alguien en la fila (barber_id vacío = "el primero libre"). */
    public function store(Request $request, QueueService $queue, BarberAccess $access): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'phone' => ['nullable', 'regex:/^[0-9 +\-]{7,20}$/'],
            'service_ids' => ['required', 'array', 'min:1'],
            'service_ids.*' => ['integer'],
            'barber_id' => ['nullable', 'integer', 'exists:barbers,id'],
        ]);

        $barber = ! empty($data['barber_id']) ? Barber::findOrFail((int) $data['barber_id']) : null;
        if ($barber && ! $request->user()->isAdmin() && ! $access->canAccess($request->user(), $barber)) {
            // un barbero puede anotar a la fila de otro barbero (no ve su agenda), solo si está activo
            abort_unless($barber->is_active, 422, 'Ese barbero no está activo.');
        }

        $entry = $queue->join(['name' => trim($data['name']), 'phone' => $data['phone'] ?? null], array_values(array_map('intval', $data['service_ids'])), $barber);
        $position = $queue->entries($entry->barber)->firstWhere('appointment.id', $entry->id);

        return response()->json(['data' => Presenter::queueEntry($position)], 201);
    }
}
