<?php

namespace App\Actions\Routine;

use App\Data\Routine\ManualRoutineData;
use App\Enums\Routine\RoutineStatus;
use App\Models\Routine;
use App\Models\User;
use App\Services\Cycle\CycleDraftService;
use App\Services\Routine\ManualRoutinePlanService;
use App\Services\Routine\RoutineActivationService;
use Illuminate\Support\Facades\DB;

final class RoutineManualCreateAction
{
    public function __construct(
        private ManualRoutinePlanService $manualPlan,
        private CycleDraftService $cycleDraft,
        private RoutineActivationService $activation,
    ) {}

    public function handle(User $user, ManualRoutineData $data): Routine
    {
        $this->activation->ensureOnboardingComplete($user);

        $plan = $this->manualPlan->plan($data);

        return DB::transaction(function () use ($user, $data, $plan): Routine {
            $this->activation->archiveCurrentActive($user);

            $routine = $user->routines()->create([
                'name' => $data->name,
                'goal' => $data->goal,
                'status' => RoutineStatus::Active,
                'days_per_cycle' => count($data->days),
            ]);

            $this->cycleDraft->persist($routine, $plan);

            return $routine->loadCurrentCycle();
        });
    }
}
