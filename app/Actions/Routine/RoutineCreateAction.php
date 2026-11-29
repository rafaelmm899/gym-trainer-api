<?php

namespace App\Actions\Routine;

use App\Data\Routine\RoutineData;
use App\Enums\Routine\RoutineStatus;
use App\Models\Routine;
use App\Models\User;
use App\Services\Cycle\CycleDraftService;
use App\Services\Cycle\CyclePlannerService;
use App\Services\Routine\RoutineActivationService;
use Illuminate\Support\Facades\DB;

final class RoutineCreateAction
{
    public function __construct(
        private CyclePlannerService $planner,
        private CycleDraftService $cycleDraft,
        private RoutineActivationService $activation,
    ) {}

    public function handle(User $user, RoutineData $data): Routine
    {
        $profile = $this->activation->ensureOnboardingComplete($user);

        // Plan the first cycle before opening a transaction: if the AI call
        // fails, nothing is written — no routine row, and the incumbent active
        // routine is left untouched. The client retries by re-sending the POST.
        $plan = $this->planner->planFirstCycle($profile, $data->goal, $data->hint);

        return DB::transaction(function () use ($user, $data, $plan): Routine {
            $this->activation->archiveCurrentActive($user);

            $routine = $user->routines()->create([
                'name' => $data->name,
                'goal' => $data->goal,
                'hint' => $data->hint,
                'status' => RoutineStatus::Active,
            ]);

            $this->cycleDraft->persist($routine, $plan);

            return $routine->load('cycle.cycleDays.dayExercises.exercise');
        });
    }
}
