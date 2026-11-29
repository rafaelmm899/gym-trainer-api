<?php

namespace App\Http\Controllers\Routine;

use App\Actions\Routine\RoutineUpdateAction;
use App\Data\Routine\ManualRoutineData;
use App\Http\Requests\Routine\UpdateRoutineRequest;
use App\Http\Resources\Routine\RoutineResource;
use App\Models\Routine;

final class UpdateRoutineController
{
    public function __invoke(Routine $routine, UpdateRoutineRequest $request, RoutineUpdateAction $action): RoutineResource
    {
        return RoutineResource::make($action->handle($routine, ManualRoutineData::from($request->validated())));
    }
}
