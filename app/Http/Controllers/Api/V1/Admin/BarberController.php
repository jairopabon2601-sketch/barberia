<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Presenter;
use App\Models\Barber;
use App\Services\BarberManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BarberController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Barber::with('user')->orderBy('name')->get()->map(Presenter::barber(...))]);
    }

    public function store(Request $request, BarberManager $manager): JsonResponse
    {
        $data = $request->validate(BarberManager::rules());

        return response()->json(['data' => Presenter::barber($manager->save($data + ['is_active' => true])->load('user'))], 201);
    }

    public function update(Request $request, Barber $barber, BarberManager $manager): JsonResponse
    {
        $data = $request->validate(BarberManager::rules($barber));

        return response()->json(['data' => Presenter::barber($manager->save($data, $barber)->load('user'))]);
    }

    public function toggle(Request $request, Barber $barber, BarberManager $manager): JsonResponse
    {
        abort_if($barber->user_id === $request->user()->id, 422, 'No puedes desactivar tu propio usuario.');

        return response()->json(['data' => Presenter::barber($manager->toggle($barber)->load('user'))]);
    }
}
