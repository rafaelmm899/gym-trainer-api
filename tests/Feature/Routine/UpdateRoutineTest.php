<?php

use App\Data\Routine\ManualRoutineData;
use App\Enums\Cycle\CycleStatus;
use App\Enums\Recommendation\RecommendationStatus;
use App\Exceptions\Cycle\CycleGenerationInProgressException;
use App\Exceptions\Cycle\RoutineHasNoActiveCycleException;
use App\Exceptions\Routine\DuplicateDayExerciseException;
use App\Exceptions\Routine\RoutineArchivedException;
use App\Models\AthleteProfile;
use App\Models\Cycle;
use App\Models\CycleDay;
use App\Models\DayExercise;
use App\Models\Exercise;
use App\Models\ExerciseRecommendation;
use App\Models\Routine;
use App\Models\SetLog;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Routine\RoutineEditService;

// TC-6, TC-8..TC-25, TC-28 — manual-routine-spec.md §8

/**
 * A two-day routine for the user: day 1 prescribes A, B, C and day 2 prescribes
 * D, E, each with its own catalogue exercise.
 *
 * @return array{routine: Routine, days: list<CycleDay>, slots: array<string, DayExercise>}
 */
function editableRoutine(User $user): array
{
    $routine = Routine::factory()->for($user)->create(['days_per_cycle' => 2]);
    $cycle = Cycle::factory()->active()->for($routine)->create();
    $days = [];
    $slots = [];

    foreach ([1 => ['A', 'B', 'C'], 2 => ['D', 'E']] as $order => $names) {
        $day = CycleDay::factory()->for($cycle)->create(['order' => $order, 'label' => "Day {$order}"]);
        $days[] = $day;

        foreach ($names as $index => $name) {
            $slots[$name] = DayExercise::factory()->for($day)->for(Exercise::factory()->create(['name' => "Exercise {$name}"]))->create([
                'order' => $index + 1,
                'target_weight_kg' => 60,
                'rationale' => "Keep {$name}.",
            ]);
        }
    }

    return ['routine' => $routine, 'days' => $days, 'slots' => $slots];
}

/**
 * The PUT payload that describes the routine exactly as it is stored.
 *
 * @return array<string, mixed>
 */
function currentRoutinePayload(Routine $routine): array
{
    $cycle = $routine->cycles()->where('status', CycleStatus::Active)->with('cycleDays.dayExercises.exercise')->sole();

    return [
        'name' => $routine->name,
        'goal' => $routine->goal->value,
        'days' => $cycle->cycleDays->map(fn (CycleDay $day): array => [
            'id' => $day->uuid,
            'label' => $day->label,
            'exercises' => $day->dayExercises->map(fn (DayExercise $slot): array => [
                'id' => $slot->uuid,
                'exercise_id' => $slot->exercise->uuid,
                'sets' => $slot->sets,
                'rep_min' => $slot->rep_min,
                'rep_max' => $slot->rep_max,
                'rest_seconds' => $slot->rest_seconds,
            ])->all(),
        ])->all(),
    ];
}

/**
 * @return list<string> the catalogue exercise names of the stored day, in order
 */
function storedDayNames(CycleDay $day): array
{
    return $day->dayExercises()->with('exercise')->get()->map(fn (DayExercise $slot): string => $slot->exercise->name)->all();
}

beforeEach(function () {
    $this->withHeader('Origin', config('app.url'));
    $this->user = User::factory()->create();
    AthleteProfile::factory()->for($this->user)->create();
    ['routine' => $this->routine, 'days' => $this->days, 'slots' => $this->slots] = editableRoutine($this->user);
    $this->put = fn (array $payload, ?Routine $routine = null) => $this->actingAs($this->user)
        ->putJson('/api/v1/routines/'.($routine ?? $this->routine)->uuid, $payload);
});

// TC-6
it('requires authentication', function () {
    $this->putJson("/api/v1/routines/{$this->routine->uuid}", [])
        ->assertUnauthorized()
        ->assertJsonPath('data.code', 'AUTHENTICATION_EXCEPTION');
});

// TC-8 (update half)
it('rejects a days_per_cycle different from the cycle', function () {
    ($this->put)([...currentRoutinePayload($this->routine), 'days_per_cycle' => 3])
        ->assertUnprocessable()
        ->assertJsonPath('data.code', 'VALIDATION_EXCEPTION');
});

// TC-9
it('renames the routine and changes its goal without touching the cycle', function () {
    $dayUuids = collect($this->days)->pluck('uuid')->all();

    ($this->put)([...currentRoutinePayload($this->routine), 'name' => 'Renamed', 'goal' => 'strength'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Renamed')
        ->assertJsonPath('data.goal', 'strength')
        ->assertJsonPath('data.cycle.days.0.id', $dayUuids[0])
        ->assertJsonPath('data.cycle.days.0.is_completed', false)
        ->assertJsonPath('data.cycle.days.0.exercises.0.has_logged_sets', false);
});

// TC-10
it('adds an exercise at the given position and keeps the others', function () {
    $new = Exercise::factory()->create(['name' => 'Exercise N']);
    $payload = currentRoutinePayload($this->routine);
    array_splice($payload['days'][0]['exercises'], 1, 0, [['exercise_id' => $new->uuid, 'sets' => 3, 'rep_min' => 8, 'rep_max' => 12, 'rest_seconds' => 90]]);

    ($this->put)($payload)->assertOk();

    expect(storedDayNames($this->days[0]))->toBe(['Exercise A', 'Exercise N', 'Exercise B', 'Exercise C']);
    $added = $this->days[0]->dayExercises()->where('exercise_id', $new->id)->sole();
    expect($added->order)->toBe(2)
        ->and($added->rationale)->toBe('')
        ->and($added->target_weight_kg)->toBeNull()
        ->and($this->slots['A']->refresh()->uuid)->toBe($this->slots['A']->uuid)
        ->and($this->slots['B']->refresh()->order)->toBe(3);
});

// TC-11
it('removes an exercise and closes the gap', function () {
    $payload = currentRoutinePayload($this->routine);
    unset($payload['days'][0]['exercises'][1]);
    $payload['days'][0]['exercises'] = array_values($payload['days'][0]['exercises']);

    ($this->put)($payload)->assertOk();

    expect(storedDayNames($this->days[0]))->toBe(['Exercise A', 'Exercise C']);
    $this->assertModelMissing($this->slots['B']);
});

// TC-12
it('reorders and changes the prescription while keeping the load, rationale and rpe', function () {
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][1]['exercises'] = array_reverse($payload['days'][1]['exercises']);
    $payload['days'][1]['exercises'] = array_map(fn (array $slot): array => [...$slot, 'sets' => 5, 'rep_min' => 4, 'rep_max' => 6, 'rest_seconds' => 200], $payload['days'][1]['exercises']);
    $rpe = $this->slots['D']->target_rpe;

    ($this->put)($payload)->assertOk();

    expect(storedDayNames($this->days[1]))->toBe(['Exercise E', 'Exercise D']);
    $d = $this->slots['D']->refresh();
    expect($d->order)->toBe(2)
        ->and($d->sets)->toBe(5)
        ->and($d->rep_min)->toBe(4)
        ->and($d->rep_max)->toBe(6)
        ->and($d->rest_seconds)->toBe(200)
        ->and((float) $d->target_weight_kg)->toBe(60.0)
        ->and($d->rationale)->toBe('Keep D.')
        ->and($d->target_rpe)->toEqual($rpe);
});

// TC-13 (update half)
it('prohibits the load on update and preserves the stored one', function () {
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][0]['exercises'][0]['target_weight_kg'] = 80;

    ($this->put)($payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['days.0.exercises.0.target_weight_kg'], 'data.errors');

    ($this->put)(currentRoutinePayload($this->routine))->assertOk();
    expect((float) $this->slots['A']->refresh()->target_weight_kg)->toBe(60.0);
});

// TC-14
it('swaps an exercise by deleting the slot and creating a new one', function () {
    $other = Exercise::factory()->create(['name' => 'Exercise Z']);
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][0]['exercises'][1]['exercise_id'] = $other->uuid;

    ($this->put)($payload)->assertOk();

    expect(storedDayNames($this->days[0]))->toBe(['Exercise A', 'Exercise Z', 'Exercise C']);
    $this->assertModelMissing($this->slots['B']);
    $swapped = $this->days[0]->dayExercises()->where('exercise_id', $other->id)->sole();
    expect($swapped->order)->toBe(2)
        ->and($swapped->uuid)->not->toBe($this->slots['B']->uuid)
        ->and($swapped->rationale)->toBe('')
        ->and($swapped->target_weight_kg)->toBeNull()
        ->and($swapped->target_rpe)->toBeNull();
});

// TC-15
it('keeps logged sets with their exercise when the slot is removed or swapped', function () {
    $session = TrainingSession::factory()->for($this->user)->for($this->routine)->planned($this->days[0])->create();
    $removedSet = SetLog::factory()->for($session, 'session')->for($this->slots['B']->exercise)->create(['day_exercise_id' => $this->slots['B']->id]);
    $swappedSet = SetLog::factory()->for($session, 'session')->for($this->slots['C']->exercise)->create(['day_exercise_id' => $this->slots['C']->id]);

    $payload = currentRoutinePayload($this->routine);
    $payload['days'][0]['exercises'][2]['exercise_id'] = Exercise::factory()->create()->uuid;
    unset($payload['days'][0]['exercises'][1]);
    $payload['days'][0]['exercises'] = array_values($payload['days'][0]['exercises']);

    ($this->put)($payload)->assertOk();

    expect($removedSet->refresh()->exercise_id)->toBe($this->slots['B']->exercise_id)
        ->and($removedSet->day_exercise_id)->toBeNull()
        ->and($swappedSet->refresh()->exercise_id)->toBe($this->slots['C']->exercise_id)
        ->and($swappedSet->day_exercise_id)->toBeNull()
        ->and($session->refresh()->status->value)->toBe('in_progress');
});

// TC-16
it('refuses to edit an archived routine', function () {
    $this->routine->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    ($this->put)([...currentRoutinePayload($this->routine), 'name' => 'Nope'])
        ->assertConflict()
        ->assertJsonPath('data.code', 'ROUTINE_ARCHIVED');

    expect($this->routine->refresh()->name)->not->toBe('Nope');
});

// TC-17
it('answers CYCLE_GENERATION_IN_PROGRESS while the next cycle is being generated', function () {
    $payload = currentRoutinePayload($this->routine);
    Cycle::factory()->generating()->for($this->routine)->create(['sequence_number' => 2]);

    ($this->put)($payload)->assertConflict()->assertJsonPath('data.code', 'CYCLE_GENERATION_IN_PROGRESS');
});

it('answers ROUTINE_HAS_NO_ACTIVE_CYCLE when the routine has no active cycle', function () {
    $payload = currentRoutinePayload($this->routine);
    $this->routine->cycles()->update(['status' => CycleStatus::Completed]);

    ($this->put)($payload)->assertUnprocessable()->assertJsonPath('data.code', 'ROUTINE_HAS_NO_ACTIVE_CYCLE');
});

// TC-18
it('refuses to change a completed day and rolls the whole request back', function (string $change) {
    TrainingSession::factory()->for($this->user)->for($this->routine)->completed()->planned($this->days[0])->create();
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][1]['label'] = 'Edited pending day';

    if ($change === 'exercises') {
        $payload['days'][0]['exercises'][0]['sets'] = 9;
    } else {
        $payload['days'][0]['label'] = 'Renamed completed day';
    }

    ($this->put)($payload)->assertConflict()->assertJsonPath('data.code', 'CYCLE_DAY_ALREADY_COMPLETED');

    expect($this->days[1]->refresh()->label)->toBe('Day 2')
        ->and($this->days[0]->refresh()->label)->toBe('Day 1');
})->with(['exercises', 'label']);

it('accepts a completed day echoed back unchanged and edits the pending ones', function () {
    TrainingSession::factory()->for($this->user)->for($this->routine)->completed()->planned($this->days[0])->create();
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][1]['label'] = 'Edited pending day';

    ($this->put)($payload)
        ->assertOk()
        ->assertJsonPath('data.cycle.days.0.is_completed', true)
        ->assertJsonPath('data.cycle.days.1.is_completed', false);

    expect($this->days[1]->refresh()->label)->toBe('Edited pending day');
});

// TC-19
it('keeps the day structure fixed', function () {
    $payload = currentRoutinePayload($this->routine);

    $missing = [...$payload, 'days' => [$payload['days'][0]]];
    ($this->put)($missing)->assertUnprocessable()->assertJsonPath('data.code', 'ROUTINE_DAYS_MISMATCH');

    $foreign = $payload;
    $foreign['days'][1]['id'] = CycleDay::factory()->create()->uuid;
    ($this->put)($foreign)->assertUnprocessable()->assertJsonPath('data.code', 'CYCLE_DAY_NOT_IN_ACTIVE_CYCLE');

    $extra = $payload;
    $extra['days'][] = ['label' => 'New', 'exercises' => $payload['days'][0]['exercises']];
    ($this->put)($extra)->assertUnprocessable()->assertJsonPath('data.code', 'VALIDATION_EXCEPTION');

    expect(CycleDay::query()->where('cycle_id', $this->days[0]->cycle_id)->count())->toBe(2);
});

// TC-20
it('rejects an exercise id that belongs to another day', function () {
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][0]['exercises'][] = [...$payload['days'][1]['exercises'][0]];

    ($this->put)($payload)->assertUnprocessable()->assertJsonPath('data.code', 'DAY_EXERCISE_NOT_IN_DAY');
});

// TC-21
it('rejects the same catalogue exercise twice in a day, including through an add or a swap', function (string $how) {
    $payload = currentRoutinePayload($this->routine);
    $first = $payload['days'][0]['exercises'][0];

    if ($how === 'add') {
        $payload['days'][0]['exercises'][] = ['exercise_id' => $first['exercise_id'], 'sets' => 3, 'rep_min' => 8, 'rep_max' => 12, 'rest_seconds' => 90];
    } else {
        $payload['days'][0]['exercises'][1]['exercise_id'] = $first['exercise_id'];
    }

    ($this->put)($payload)->assertUnprocessable()->assertJsonPath('data.code', 'DUPLICATE_DAY_EXERCISE');
    expect(storedDayNames($this->days[0]))->toBe(['Exercise A', 'Exercise B', 'Exercise C']);
})->with(['add', 'swap']);

// TC-22
it('forbids editing another users routine and answers 404 for an unknown one', function () {
    $other = User::factory()->create();

    $this->actingAs($other)->putJson("/api/v1/routines/{$this->routine->uuid}", currentRoutinePayload($this->routine))
        ->assertForbidden()
        ->assertJsonPath('data.code', 'AUTHORIZATION_EXCEPTION');

    $this->actingAs($this->user)->putJson('/api/v1/routines/11111111-1111-4111-8111-111111111111', currentRoutinePayload($this->routine))
        ->assertNotFound();
});

// TC-23
it('answers the first failing guard when a payload breaks several rules', function () {
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][0]['exercises'][] = $payload['days'][0]['exercises'][0];
    unset($payload['days'][1]);

    ($this->put)($payload)->assertUnprocessable()->assertJsonPath('data.code', 'ROUTINE_DAYS_MISMATCH');

    $this->routine->forceFill(['status' => 'archived', 'archived_at' => now()])->save();
    ($this->put)($payload)->assertConflict()->assertJsonPath('data.code', 'ROUTINE_ARCHIVED');
});

// TC-24
it('keeps the link of a logged slot that is only edited or moved', function () {
    $session = TrainingSession::factory()->for($this->user)->for($this->routine)->planned($this->days[0])->create();
    $set = SetLog::factory()->for($session, 'session')->for($this->slots['A']->exercise)->create(['day_exercise_id' => $this->slots['A']->id]);

    $payload = currentRoutinePayload($this->routine);
    $payload['days'][0]['exercises'][0]['sets'] = 6;
    $payload['days'][0]['exercises'] = [$payload['days'][0]['exercises'][1], $payload['days'][0]['exercises'][0], $payload['days'][0]['exercises'][2]];

    ($this->put)($payload)->assertOk()->assertJsonPath('data.cycle.days.0.exercises.1.has_logged_sets', true);

    expect($set->refresh()->day_exercise_id)->toBe($this->slots['A']->id)
        ->and($this->slots['A']->refresh()->order)->toBe(2)
        ->and($this->slots['A']->sets)->toBe(6);
});

// TC-25
it('deletes the recommendation of an exercise only once it leaves the whole cycle', function () {
    $shared = $this->slots['A']->exercise;
    DayExercise::factory()->for($this->days[1])->for($shared)->create(['order' => 3]);
    $recommendation = ExerciseRecommendation::factory()->for($this->user)->for($this->routine)->for($shared)->create(['status' => RecommendationStatus::Active]);
    $untouched = ExerciseRecommendation::factory()->for($this->user)->for($this->routine)->for($this->slots['D']->exercise)->create();

    $payload = currentRoutinePayload($this->routine);
    array_shift($payload['days'][0]['exercises']);
    ($this->put)($payload)->assertOk();
    $this->assertModelExists($recommendation);

    $payload = currentRoutinePayload($this->routine);
    array_pop($payload['days'][1]['exercises']);
    ($this->put)($payload)->assertOk();

    $this->assertModelMissing($recommendation);
    $this->assertModelExists($untouched);
});

// TC-28
it('applies nothing when a later day fails', function () {
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][0]['exercises'][] = ['exercise_id' => Exercise::factory()->create()->uuid, 'sets' => 3, 'rep_min' => 8, 'rep_max' => 12, 'rest_seconds' => 90];
    $payload['days'][1]['exercises'][] = $payload['days'][1]['exercises'][0];

    ($this->put)($payload)->assertUnprocessable()->assertJsonPath('data.code', 'DUPLICATE_DAY_EXERCISE');

    expect(storedDayNames($this->days[0]))->toBe(['Exercise A', 'Exercise B', 'Exercise C']);
});

// RoutineEditService called directly (manual-routine-spec.md work plan task 6)
it('checks the state guards in order: archived, then generating, then no active cycle', function () {
    $data = ManualRoutineData::from(currentRoutinePayload($this->routine));
    $service = app(RoutineEditService::class);

    $this->routine->cycles()->update(['status' => CycleStatus::Completed]);
    Cycle::factory()->generating()->for($this->routine)->create(['sequence_number' => 2]);
    $this->routine->forceFill(['status' => 'archived', 'archived_at' => now()])->save();

    expect(fn () => $service->apply($this->routine, $data))->toThrow(RoutineArchivedException::class);

    $this->routine->forceFill(['status' => 'active', 'archived_at' => null])->save();
    expect(fn () => $service->apply($this->routine, $data))->toThrow(CycleGenerationInProgressException::class);

    $this->routine->cycles()->where('status', CycleStatus::Generating)->delete();
    expect(fn () => $service->apply($this->routine, $data))->toThrow(RoutineHasNoActiveCycleException::class);
});

it('checks the structure guards before the completed-day comparison', function () {
    TrainingSession::factory()->for($this->user)->for($this->routine)->completed()->planned($this->days[0])->create();
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][0]['exercises'][0]['sets'] = 9;
    $payload['days'][1]['exercises'][] = $payload['days'][1]['exercises'][0];

    expect(fn () => app(RoutineEditService::class)->apply($this->routine, ManualRoutineData::from($payload)))
        ->toThrow(DuplicateDayExerciseException::class);
});

it('swaps the positions of two exercises without hitting the unique order constraint', function () {
    $payload = currentRoutinePayload($this->routine);
    $payload['days'][0]['exercises'] = array_reverse($payload['days'][0]['exercises']);

    app(RoutineEditService::class)->apply($this->routine, ManualRoutineData::from($payload));

    expect(storedDayNames($this->days[0]))->toBe(['Exercise C', 'Exercise B', 'Exercise A']);
});
