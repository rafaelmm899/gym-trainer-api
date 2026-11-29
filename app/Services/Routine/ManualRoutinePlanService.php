<?php

namespace App\Services\Routine;

use App\Data\Cycle\CyclePlanData;
use App\Data\Cycle\CyclePlanDayData;
use App\Data\Cycle\CyclePlanExerciseData;
use App\Data\Routine\ManualRoutineData;
use App\Data\Routine\ManualRoutineDayData;
use App\Data\Routine\ManualRoutineExerciseData;
use App\Exceptions\Routine\DuplicateDayExerciseException;
use App\Models\Exercise;
use Illuminate\Support\Collection;

/**
 * Turns a hand-built routine into the same {@see CyclePlanData} the AI planner
 * produces, so `CycleDraftService` persists both the same way. The user does
 * not write the AI-owned columns: rationales are empty and the focus muscle
 * groups are derived from the day's exercises.
 */
final class ManualRoutinePlanService
{
    public function plan(ManualRoutineData $data): CyclePlanData
    {
        $catalogue = $this->catalogue($data);

        return new CyclePlanData(
            splitRationale: '',
            days: collect($data->days)
                ->map(fn (ManualRoutineDayData $day): CyclePlanDayData => $this->planDay($day, $catalogue))
                ->all(),
        );
    }

    /**
     * Each exercise uuid in the payload mapped to its catalogue row, in one query.
     *
     * @return Collection<string, Exercise>
     */
    public function catalogue(ManualRoutineData $data): Collection
    {
        $uuids = collect($data->days)
            ->flatMap(fn (ManualRoutineDayData $day): array => array_column($day->exercises, 'exercise_id'))
            ->unique();

        return Exercise::query()->whereIn('uuid', $uuids)->get()->keyBy('uuid');
    }

    /**
     * The distinct primary muscle groups of the exercises, in order of first
     * appearance; an exercise without one adds nothing.
     *
     * @param  iterable<Exercise>  $exercises
     * @return list<string>
     */
    public function focusMuscleGroups(iterable $exercises): array
    {
        return collect($exercises)
            ->map(fn (Exercise $exercise): ?string => $exercise->primary_muscle_group?->value)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<string, Exercise>  $catalogue
     */
    private function planDay(ManualRoutineDayData $day, Collection $catalogue): CyclePlanDayData
    {
        $exercises = collect($day->exercises)
            ->map(fn (ManualRoutineExerciseData $slot): array => [$slot, $catalogue->get($slot->exercise_id)]);

        throw_if(
            $exercises->pluck(1)->pluck('id')->duplicates()->isNotEmpty(),
            new DuplicateDayExerciseException,
        );

        return new CyclePlanDayData(
            label: $day->label,
            focusMuscleGroups: $this->focusMuscleGroups($exercises->pluck(1)),
            rationale: '',
            exercises: $exercises->map(fn (array $pair): CyclePlanExerciseData => new CyclePlanExerciseData(
                name: $pair[1]->name,
                primaryMuscleGroup: $pair[1]->primary_muscle_group?->value,
                sets: $pair[0]->sets,
                repMin: $pair[0]->rep_min,
                repMax: $pair[0]->rep_max,
                targetWeightKg: $pair[0]->target_weight_kg,
                targetRpe: null,
                restSeconds: $pair[0]->rest_seconds,
                rationale: '',
                exerciseId: $pair[1]->id,
            ))->values()->all(),
        );
    }
}
