<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\WaitlistSlot;
use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Rules\ColombianMobile;
use App\Services\WaitlistService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WaitlistController extends Controller
{
    /** Inscripción a la lista de espera de un día sin horas. */
    public function store(Request $request, WaitlistService $waitlist): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'phone' => ['required', new ColombianMobile],
            'service_ids' => ['required', 'array', 'min:1'],
            'service_ids.*' => ['integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'slot' => ['required', Rule::enum(WaitlistSlot::class)],
        ]);

        $entry = $waitlist->join(
            ['name' => trim($data['name']), 'phone' => $data['phone']],
            array_values(array_map('intval', $data['service_ids'])),
            CarbonImmutable::parse($data['date']),
            WaitlistSlot::from($data['slot']),
        );

        return response()->json(['data' => Presenter::waitlist($entry)], 201);
    }
}
