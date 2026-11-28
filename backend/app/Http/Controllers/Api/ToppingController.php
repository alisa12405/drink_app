<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Topping\StoreToppingRequest;
use App\Http\Requests\Topping\UpdateToppingRequest;
use App\Http\Resources\ToppingResource;
use App\Models\Topping;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ToppingController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $toppings = Topping::query()
            ->available()
            ->orderBy('name')
            ->get();

        return ToppingResource::collection($toppings);
    }

    public function adminIndex(): AnonymousResourceCollection
    {
        $toppings = Topping::query()
            ->orderBy('name')
            ->get();

        return ToppingResource::collection($toppings);
    }

    public function store(StoreToppingRequest $request): JsonResponse
    {
        $topping = Topping::query()->create($request->validated());

        return (new ToppingResource($topping))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateToppingRequest $request, Topping $topping): ToppingResource
    {
        $topping->update($request->validated());

        return new ToppingResource($topping->refresh());
    }

    public function destroy(Topping $topping): Response
    {
        $topping->delete();

        return response()->noContent();
    }
}
