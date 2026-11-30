<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function show(SettingsService $settings): JsonResponse
    {
        return response()->json(['data' => $settings->all()]);
    }

    public function update(Request $request, SettingsService $settings): JsonResponse
    {
        $rules = collect(SettingsService::rules())->only(array_keys($request->all()))->map(fn ($r) => array_map(fn ($x) => $x === 'required' ? 'sometimes' : $x, $r))->all();
        $settings->update($request->validate($rules));

        return response()->json(['data' => $settings->all()]);
    }
}
