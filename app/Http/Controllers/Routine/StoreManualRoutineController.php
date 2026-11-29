<?php

namespace App\Http\Controllers\Routine;

use App\Actions\Routine\RoutineManualCreateAction;
use App\Data\Routine\ManualRoutineData;
use App\Http\Requests\Routine\StoreManualRoutineRequest;
use App\Http\Resources\Routine\RoutineResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class StoreManualRoutineController
{
    public function __invoke(StoreManualRoutineRequest $request, RoutineManualCreateAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $routine = $action->handle($user, ManualRoutineData::from($request->validated()));

        return RoutineResource::make($routine)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
