<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Models\Service;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;

class CatalogController extends Controller
{
    public function services(): JsonResponse
    {
        return response()->json(['data' => Service::active()->orderBy('id')->get()->map(Presenter::service(...))]);
    }

    /** Reglas que la app necesita conocer para mostrar la reserva. */
    public function rules(SettingsService $settings): JsonResponse
    {
        return response()->json(['data' => $settings->only(['anticipacion_maxima', 'anticipacion_minima', 'limite_cambio_cliente', 'intervalo_horarios'])]);
    }
}
