<?php

use App\Ai\Agents\Cycle\CyclePlannerAgent;
use App\Ai\Agents\Cycle\CycleProgressionAgent;
use App\Enums\Routine\RoutineStatus;
use App\Enums\Shared\MuscleGroup;
use App\Models\AthleteProfile;
use App\Models\Exercise;
use App\Models\Routine;
use App\Models\User;

// TC-1..TC-8 — manual-routine-spec.md §8

/**
 * @param  list<array<string, mixed>>  $days
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function manualPayload(array $days, array $overrides = []): array
{
    return array_merge([
        'name' => 'Torso / Pierna',
        'goal' => 'hypertrophy',
        'days_per_cycle' => count($days),
        'days' => $days,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function manualSlot(Exercise $exercise, array $overrides = []): array
{
    return array_merge([
        'exercise_id' => $exercise->uuid,
        'sets' => 3,
        'rep_min' => 8,
        'rep_max' => 12,
        'rest_seconds' => 90,
    ], $overrides);
}

beforeEach(function () {
    $this->withHeader('Origin', config('app.url'));
    CyclePlannerAgent::fake()->preventStrayPrompts();
    CycleProgressionAgent::fake()->preventStrayPrompts();
    $this->user = User::factory()->create();
    AthleteProfile::factory()->for($this->user)->create();
    $this->exercises = Exercise::factory()->count(3)->create();
});

// TC-1
it('creates the routine active with its days and exercises in payload order, without calling the AI', function () {
    [$a, $b, $c] = $this->exercises;

    $response = $this->actingAs($this->user)->postJson('/api/v1/routines/manual', manualPayload([
        ['label' => 'Torso', 'exercises' => [manualSlot($a), manualSlot($b, ['target_weight_kg' => 40])]],
        ['label' => 'Pierna', 'exercises' => [manualSlot($c)]],
    ]));

    $response->assertCreated()
        ->assertJsonPath('data.status', RoutineStatus::Active->value)
        ->assertJsonPath('data.days_per_cycle', 2)
        ->assertJsonPath('data.cycle.status', 'active')
        ->assertJsonPath('data.cycle.sequence_number', 1)
        ->assertJsonCount(2, 'data.cycle.days')
        ->assertJsonPath('data.cycle.days.0.label', 'Torso')
        ->assertJsonPath('data.cycle.days.0.exercises.0.name', $a->name)
        ->assertJsonPath('data.cycle.days.0.exercises.1.name', $b->name)
        ->assertJsonPath('data.cycle.days.0.exercises.0.rationale', '')
        ->assertJsonPath('data.cycle.days.0.exercises.0.target_weight_kg', null)
        ->assertJsonPath('data.cycle.days.0.exercises.1.target_weight_kg', 40)
        ->assertJsonPath('data.cycle.days.1.exercises.0.name', $c->name)
        ->assertJsonPath('data.cycle.days.0.is_completed', false)
        ->assertJsonPath('data.cycle.days.0.exercises.0.has_logged_sets', false);

    $this->assertDatabaseHas('day_exercises', ['exercise_id' => $a->id, 'target_weight_kg' => null, 'target_rpe' => null]);
    CyclePlannerAgent::assertNeverPrompted();
    CycleProgressionAgent::assertNeverPrompted();
});

// TC-2
it('archives the previous active routine and leaves exactly one active', function () {
    $previous = Routine::factory()->for($this->user)->create();

    $this->actingAs($this->user)->postJson('/api/v1/routines/manual', manualPayload([
        ['label' => 'Full', 'exercises' => [manualSlot($this->exercises[0])]],
    ]))->assertCreated();

    expect($previous->refresh()->status)->toBe(RoutineStatus::Archived)
        ->and($previous->archived_at)->not->toBeNull()
        ->and(Routine::query()->where('user_id', $this->user->id)->where('status', RoutineStatus::Active)->count())->toBe(1);
});

// TC-3
it('derives the focus muscle groups of each day from its exercises', function () {
    $bench = Exercise::factory()->create(['primary_muscle_group' => MuscleGroup::Chest]);
    $pushdown = Exercise::factory()->create(['primary_muscle_group' => MuscleGroup::Triceps]);
    $fly = Exercise::factory()->create(['primary_muscle_group' => MuscleGroup::Chest]);
    $untagged = Exercise::factory()->create(['primary_muscle_group' => null]);

    $this->actingAs($this->user)->postJson('/api/v1/routines/manual', manualPayload([
        ['label' => 'Push', 'exercises' => [manualSlot($bench), manualSlot($pushdown), manualSlot($fly), manualSlot($untagged)]],
    ]))->assertCreated()
        ->assertJsonPath('data.cycle.days.0.focus_muscle_groups', ['chest', 'triceps']);
});

// TC-4
it('rejects an invalid payload with VALIDATION_EXCEPTION and persists nothing', function (array $payload, string $errorKey) {
    $this->actingAs($this->user)->postJson('/api/v1/routines/manual', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('data.code', 'VALIDATION_EXCEPTION')
        ->assertJsonValidationErrors([$errorKey], 'data.errors');

    $this->assertDatabaseCount('routines', 0);
})->with(function () {
    $slot = fn (array $o = []) => array_merge(['sets' => 3, 'rep_min' => 8, 'rep_max' => 12, 'rest_seconds' => 90], $o);

    return [
        'no days' => fn () => [manualPayload([], ['days_per_cycle' => 1]), 'days'],
        'eight days' => fn () => [manualPayload(array_fill(0, 8, ['label' => 'D', 'exercises' => [$slot(['exercise_id' => $this->exercises[0]->uuid])]])), 'days_per_cycle'],
        'day without exercises' => fn () => [manualPayload([['label' => 'D', 'exercises' => []]]), 'days.0.exercises'],
        'thirteen exercises' => fn () => [manualPayload([['label' => 'D', 'exercises' => array_fill(0, 13, $slot(['exercise_id' => $this->exercises[0]->uuid]))]]), 'days.0.exercises'],
        'rep_max below rep_min' => fn () => [manualPayload([['label' => 'D', 'exercises' => [$slot(['exercise_id' => $this->exercises[0]->uuid, 'rep_min' => 10, 'rep_max' => 6])]]]), 'days.0.exercises.0.rep_max'],
        'unknown exercise' => fn () => [manualPayload([['label' => 'D', 'exercises' => [$slot(['exercise_id' => '11111111-1111-4111-8111-111111111111'])]]]), 'days.0.exercises.0.exercise_id'],
        'missing name' => fn () => [array_diff_key(manualPayload([['label' => 'D', 'exercises' => [$slot(['exercise_id' => $this->exercises[0]->uuid])]]]), ['name' => 1]), 'name'],
    ];
});

// TC-5
it('rejects the same exercise twice in a day but allows it in two days', function () {
    [$a] = $this->exercises;

    $this->actingAs($this->user)->postJson('/api/v1/routines/manual', manualPayload([
        ['label' => 'D', 'exercises' => [manualSlot($a), manualSlot($a)]],
    ]))->assertUnprocessable()->assertJsonPath('data.code', 'DUPLICATE_DAY_EXERCISE');

    $this->assertDatabaseCount('routines', 0);

    $this->actingAs($this->user)->postJson('/api/v1/routines/manual', manualPayload([
        ['label' => 'A', 'exercises' => [manualSlot($a)]],
        ['label' => 'B', 'exercises' => [manualSlot($a)]],
    ]))->assertCreated();
});

// TC-6
it('requires authentication', function () {
    $this->postJson('/api/v1/routines/manual', [])
        ->assertUnauthorized()
        ->assertJsonPath('data.code', 'AUTHENTICATION_EXCEPTION');
});

// TC-7
it('requires a complete athlete profile', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/api/v1/routines/manual', manualPayload([
        ['label' => 'D', 'exercises' => [manualSlot($this->exercises[0])]],
    ]))->assertConflict()->assertJsonPath('data.code', 'PROFILE_INCOMPLETE');

    $this->assertDatabaseCount('routines', 0);
});

// TC-8
it('requires days_per_cycle to match the number of days', function (int $declared) {
    $this->actingAs($this->user)->postJson('/api/v1/routines/manual', manualPayload([
        ['label' => 'A', 'exercises' => [manualSlot($this->exercises[0])]],
        ['label' => 'B', 'exercises' => [manualSlot($this->exercises[1])]],
        ['label' => 'C', 'exercises' => [manualSlot($this->exercises[2])]],
    ], ['days_per_cycle' => $declared]))
        ->assertUnprocessable()
        ->assertJsonPath('data.code', 'VALIDATION_EXCEPTION');
})->with([2, 4, 0, 8]);

// TC-13 (create half)
it('stores the optional starting weight on create and null when absent', function () {
    [$a, $b] = $this->exercises;

    $this->actingAs($this->user)->postJson('/api/v1/routines/manual', manualPayload([
        ['label' => 'D', 'exercises' => [manualSlot($a, ['target_weight_kg' => 52.5]), manualSlot($b)]],
    ]))->assertCreated();

    $this->assertDatabaseHas('day_exercises', ['exercise_id' => $a->id, 'target_weight_kg' => 52.5]);
    $this->assertDatabaseHas('day_exercises', ['exercise_id' => $b->id, 'target_weight_kg' => null]);
});
