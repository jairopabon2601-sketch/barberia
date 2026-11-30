<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Models\GapOpening;
use App\Services\BarberAccess;
use App\Services\GapService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GapController extends Controller
{
    public function store(Request $request, GapService $gaps, BarberAccess $access): JsonResponse
    {
        $data = $request->validate(['starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date', 'after:starts_at'], 'barber_id' => ['nullable', 'integer']]);
        $barber = $access->resolve($request->user(), $data['barber_id'] ?? null);

        $opening = $gaps->open($barber, CarbonImmutable::parse($data['starts_at']), CarbonImmutable::parse($data['ends_at']));

        return response()->json(['data' => Presenter::opening($opening)], 201);
    }

    public function destroy(Request $request, GapOpening $opening, GapService $gaps, BarberAccess $access): JsonResponse
    {
        abort_unless($access->canAccess($request->user(), $opening->barber), 403, 'Ese hueco no es de tu agenda.');

        return response()->json(['data' => Presenter::opening($gaps->close($opening))]);
    }
}
