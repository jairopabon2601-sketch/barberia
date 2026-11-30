<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BookingRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Models\Barber;
use App\Services\BarberAccess;
use App\Services\ContingencyService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContingencyController extends Controller
{
    public function __construct(private readonly BarberAccess $access, private readonly ContingencyService $service) {}

    public function active(Request $request): JsonResponse
    {
        return response()->json(['data' => Presenter::contingency($this->service->active($this->barber($request)))]);
    }

    public function pause(Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return response()->json(['data' => Presenter::contingency($this->service->pause($this->barber($request), $data['reason'] ?? null))], 201);
    }

    public function resume(Request $request): JsonResponse
    {
        $barber = $this->barber($request);
        $pause = $this->service->active($barber);
        if (! $pause || $pause->type->value !== 'pausa') {
            throw new BookingRuleException('No hay una pausa activa.');
        }
        $r = $this->service->resume($pause);

        return response()->json(['data' => Presenter::contingency($r['contingency']), 'minutes' => $r['minutes'], 'moved' => $r['moved'], 'canceled' => $r['canceled']]);
    }

    public function postpone(Request $request): JsonResponse
    {
        $data = $request->validate(['minutes' => ['required', 'integer', 'min:5', 'max:480'], 'reason' => ['nullable', 'string', 'max:255']]);
        $r = $this->service->postpone($this->barber($request), $data['minutes'], $data['reason'] ?? null);

        return response()->json(['data' => Presenter::contingency($r['contingency']), 'moved' => $r['moved'], 'canceled' => $r['canceled']], 201);
    }

    public function cancelDay(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'reason' => ['nullable', 'string', 'max:255'], 'preview' => ['nullable', 'boolean']]);
        $barber = $this->barber($request);
        $date = CarbonImmutable::parse($data['date'] ?? today());

        if (! empty($data['preview'])) {
            return response()->json(['will_cancel' => $this->service->previewCancelDay($barber, $date)]);
        }
        $r = $this->service->cancelDay($barber, $date, $data['reason'] ?? null);

        return response()->json(['data' => Presenter::contingency($r['contingency']), 'canceled' => $r['canceled']], 201);
    }

    private function barber(Request $request): Barber
    {
        return $this->access->resolve($request->user(), $request->integer('barber_id') ?: null);
    }
}
