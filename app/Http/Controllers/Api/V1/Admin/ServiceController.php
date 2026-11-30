<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Models\Service;
use App\Services\ServiceCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Service::orderBy('id')->get()->map(Presenter::service(...))]);
    }

    public function store(Request $request, ServiceCatalog $catalog): JsonResponse
    {
        $data = $request->validate(ServiceCatalog::rules());

        return response()->json(['data' => Presenter::service($catalog->save($data + ['is_active' => true]))], 201);
    }

    public function update(Request $request, Service $service, ServiceCatalog $catalog): JsonResponse
    {
        $data = $request->validate(ServiceCatalog::rules($service->id));

        return response()->json(['data' => Presenter::service($catalog->save($data, $service))]);
    }

    public function toggle(Service $service, ServiceCatalog $catalog): JsonResponse
    {
        return response()->json(['data' => Presenter::service($catalog->toggle($service))]);
    }
}
