<?php

namespace App\Actions\Routine;

use App\Data\Routine\ManualRoutineData;
use App\Models\Routine;
use App\Services\Routine\RoutineEditService;
use Illuminate\Support\Facades\DB;

final class RoutineUpdateAction
{
    public function __construct(private RoutineEditService $editor) {}

    public function handle(Routine $routine, ManualRoutineData $data): Routine
    {
        return DB::transaction(function () use ($routine, $data): Routine {
            // Serializes this edit against another one and against the start of
            // cycle generation, which clones the cycle this edit is changing.
            $locked = Routine::query()->whereKey($routine->id)->lockForUpdate()->firstOrFail();

            $cycle = $this->editor->apply($locked, $data);

            $locked->update(['name' => $data->name, 'goal' => $data->goal]);

            return $locked->setRelation('cycle', $cycle->loadDays());
        });
    }
}
