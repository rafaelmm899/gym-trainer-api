<?php

use App\Data\Routine\ManualRoutineData;
use App\Enums\Shared\MuscleGroup;
use App\Exceptions\Routine\DuplicateDayExerciseException;
use App\Models\Exercise;
use App\Services\Routine\ManualRoutinePlanService;

// manual-routine-spec.md TC-3, TC-5 (service half)

/**
 * @param  list<list<Exercise>>  $days
 */
function manualData(array $days): ManualRoutineData
{
    return ManualRoutineData::from([
        'name' => 'Plan',
        'goal' => 'hypertrophy',
        'days_per_cycle' => count($days),
        'days' => array_map(fn (array $exercises, int $index): array => [
            'label' => 'Day '.($index + 1),
            'exercises' => array_map(fn (Exercise $exercise): array => [
                'exercise_id' => $exercise->uuid, 'sets' => 3, 'rep_min' => 8, 'rep_max' => 12, 'rest_seconds' => 90,
            ], $exercises),
        ], $days, array_keys($days)),
    ]);
}

it('builds the plan with catalogue ids, empty rationales and the focus groups in order, distinct and without untagged exercises', function () {
    $chest = Exercise::factory()->create(['primary_muscle_group' => MuscleGroup::Chest]);
    $triceps = Exercise::factory()->create(['primary_muscle_group' => MuscleGroup::Triceps]);
    $fly = Exercise::factory()->create(['primary_muscle_group' => MuscleGroup::Chest]);
    $untagged = Exercise::factory()->create(['primary_muscle_group' => null]);

    $plan = app(ManualRoutinePlanService::class)->plan(manualData([[$chest, $triceps, $fly, $untagged]]));

    expect($plan->splitRationale)->toBe('')
        ->and($plan->days[0]->focusMuscleGroups)->toBe(['chest', 'triceps'])
        ->and($plan->days[0]->rationale)->toBe('')
        ->and($plan->days[0]->exercises[0]->exerciseId)->toBe($chest->id)
        ->and($plan->days[0]->exercises[0]->rationale)->toBe('')
        ->and($plan->days[0]->exercises[3]->exerciseId)->toBe($untagged->id);
});

it('rejects the same exercise twice in a day but not across days', function () {
    $exercise = Exercise::factory()->create();
    $service = app(ManualRoutinePlanService::class);

    expect(fn () => $service->plan(manualData([[$exercise, $exercise]])))->toThrow(DuplicateDayExerciseException::class)
        ->and($service->plan(manualData([[$exercise], [$exercise]]))->days)->toHaveCount(2);
});
