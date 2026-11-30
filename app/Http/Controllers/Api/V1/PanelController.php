<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Models\Barber;
use App\Services\BarberAccess;
use App\Services\PanelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PanelController extends Controller
{
    /** Todo lo del panel del barbero en una sola respuesta (se puede consultar cada pocos segundos). */
    public function show(Request $request, BarberAccess $access, PanelService $panel): JsonResponse
    {
        $barber = $access->resolve($request->user(), $request->integer('barber_id') ?: null);
        $s = $panel->snapshot($barber);

        return response()->json(['data' => [
            'barber' => ['id' => $barber->id, 'name' => $barber->name],
            'now' => Presenter::date($s['now']),
            'next' => Presenter::next($s['next']),
            'queue' => $s['queue']->map(Presenter::queueEntry(...))->values(),
            'agenda' => $s['agenda']->map(fn ($a) => Presenter::appointment($a))->values(),
            'gaps' => collect($s['gaps'])->map(Presenter::gap(...))->values(),
            'stats' => $s['stats'],
            'contingency' => Presenter::contingency($s['contingency']),
        ]]);
    }

    /** Barberos activos (para anotar en la fila a uno concreto). */
    public function barbers(): JsonResponse
    {
        return response()->json(['data' => Barber::active()->orderBy('name')->get()->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])]);
    }
}
