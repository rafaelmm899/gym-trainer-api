<?php

use App\Ai\Agents\Cycle\CycleProgressionAgent;
use App\Ai\Agents\Recommendation\SessionAnalystAgent;
use App\Enums\Recommendation\RecommendationStatus;
use App\Models\AthleteProfile;
use App\Models\Cycle;
use App\Models\Exercise;
use App\Models\Routine;
use App\Models\User;

// TC-26, TC-27, TC-32 — manual-routine-spec.md §8

/**
 * Builds a manual routine through the endpoint: one day per entry of `$dayCounts`,
 * each with that many catalogue exercises.
 *
 * @param  list<int>  $dayCounts
 */
function createManualRoutine(User $user, array $dayCounts): Routine
{
    $days = array_map(fn (int $count, int $index): array => [
        'label' => 'Day '.($index + 1),
        'exercises' => Exercise::factory()->count($count)->create()->map(fn (Exercise $exercise): array => [
            'exercise_id' => $exercise->uuid,
            'sets' => 3,
            'rep_min' => 8,
            'rep_max' => 12,
            'rest_seconds' => 90,
        ])->all(),
    ], $dayCounts, array_keys($dayCounts));

    test()->actingAs($user)->postJson('/api/v1/routines/manual', [
        'name' => 'Manual',
        'goal' => 'hypertrophy',
        'days_per_cycle' => count($days),
        'days' => $days,
    ])->assertCreated();

    return $user->routines()->latest('id')->firstOrFail();
}

beforeEach(function () {
    $this->withHeader('Origin', config('app.url'));
    fakeCycleProgression();
    $this->user = User::factory()->create();
    AthleteProfile::factory()->for($this->user)->create();
});

// TC-26
it('starts the next cycle from the edited day', function () {
    $routine = createManualRoutine($this->user, [2, 2]);
    $payload = $this->getJson("/api/v1/routines/{$routine->uuid}")->json('data');
    $extra = Exercise::factory()->create(['name' => 'Added Press']);

    $edit = [
        'name' => $payload['name'],
        'goal' => $payload['goal'],
        'days' => collect($payload['cycle']['days'])->map(fn (array $day): array => [
            'id' => $day['id'],
            'label' => $day['label'],
            'exercises' => collect($day['exercises'])->map(fn (array $slot): array => [
                'id' => $slot['id'],
                'exercise_id' => Exercise::query()->where('name', $slot['name'])->value('uuid'),
                'sets' => $slot['sets'],
                'rep_min' => $slot['rep_min'],
                'rep_max' => $slot['rep_max'],
                'rest_seconds' => $slot['rest_seconds'],
            ])->all(),
        ])->all(),
    ];
    array_unshift($edit['days'][0]['exercises'], ['exercise_id' => $extra->uuid, 'sets' => 4, 'rep_min' => 5, 'rep_max' => 5, 'rest_seconds' => 150]);
    $firstOriginal = $payload['cycle']['days'][0]['exercises'][0]['name'];

    $this->actingAs($this->user)->putJson("/api/v1/routines/{$routine->uuid}", $edit)->assertOk();

    $this->actingAs($this->user)->postJson("/api/v1/routines/{$routine->uuid}/cycles")
        ->assertStatus(202)
        ->assertJsonPath('data.days.0.exercises.0.name', 'Added Press')
        ->assertJsonPath('data.days.0.exercises.1.name', $firstOriginal)
        ->assertJsonCount(3, 'data.days.0.exercises');

    expect(Cycle::query()->where('routine_id', $routine->id)->where('sequence_number', 2)->exists())->toBeTrue();
});

// TC-27
it('generates a next cycle with the same day count for manual routines of 3 and 7 days', function (int $days) {
    $routine = createManualRoutine($this->user, array_fill(0, $days, 1));

    $this->actingAs($this->user)->postJson("/api/v1/routines/{$routine->uuid}/cycles")
        ->assertStatus(202)
        ->assertJsonCount($days, 'data.days');
})->with([3, 7]);

// TC-32
it('gives a manual routine AI recommendations and a progressed next cycle', function () {
    fakeSessionAnalyst();
    fakeCycleProgression(['1.1' => ['target_weight_kg' => 47.5]]);
    $routine = createManualRoutine($this->user, [2]);
    $day = $routine->loadCurrentCycle()->cycle->cycleDays->first();
    $slot = $day->dayExercises->first();

    $session = $this->actingAs($this->user)->postJson("/api/v1/routines/{$routine->uuid}/sessions", ['day' => $day->uuid])
        ->assertCreated()->json('data.id');
    $this->actingAs($this->user)->postJson("/api/v1/sessions/{$session}/sets", [
        'day_exercise_id' => $slot->uuid,
        'set_number' => 1,
        'weight_kg' => 40,
        'reps' => 10,
    ])->assertCreated();
    $this->actingAs($this->user)->postJson("/api/v1/sessions/{$session}/complete", [])->assertOk();

    SessionAnalystAgent::assertPrompted(fn () => true);
    $this->assertDatabaseHas('exercise_recommendations', [
        'routine_id' => $routine->id,
        'exercise_id' => $slot->exercise_id,
        'status' => RecommendationStatus::Active->value,
    ]);

    $this->actingAs($this->user)->postJson("/api/v1/routines/{$routine->uuid}/cycles")
        ->assertStatus(202)
        ->assertJsonPath('data.days.0.exercises.0.name', $slot->exercise->name)
        ->assertJsonPath('data.days.0.exercises.0.target_weight_kg', 47.5);

    CycleProgressionAgent::assertPrompted(fn () => true);
});
