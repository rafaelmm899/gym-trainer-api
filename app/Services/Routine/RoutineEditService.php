<?php

namespace App\Services\Routine;

use App\Data\Routine\ManualRoutineData;
use App\Data\Routine\ManualRoutineDayData;
use App\Data\Routine\ManualRoutineExerciseData;
use App\Enums\Cycle\CycleStatus;
use App\Enums\Recommendation\RecommendationStatus;
use App\Enums\Routine\RoutineStatus;
use App\Enums\Session\SessionStatus;
use App\Exceptions\Cycle\CycleDayNotInActiveCycleException;
use App\Exceptions\Cycle\CycleGenerationInProgressException;
use App\Exceptions\Cycle\RoutineHasNoActiveCycleException;
use App\Exceptions\Routine\DayExerciseNotInDayException;
use App\Exceptions\Routine\DuplicateDayExerciseException;
use App\Exceptions\Routine\RoutineArchivedException;
use App\Exceptions\Routine\RoutineDaysMismatchException;
use App\Exceptions\Session\CycleDayAlreadyCompletedException;
use App\Models\Cycle;
use App\Models\CycleDay;
use App\Models\DayExercise;
use App\Models\Exercise;
use App\Models\ExerciseRecommendation;
use App\Models\Routine;
use Illuminate\Support\Collection;

/**
 * Applies a whole-routine edit to the routine's active cycle: checks the
 * guards in a fixed order (state first, then structure), then diffs each
 * pending day against what is stored. Writes inside the caller's transaction.
 *
 * A swapped exercise is a delete plus a create, never an update of
 * `exercise_id`: the logged sets keep their `exercise_id` and lose the
 * `day_exercise_id` link (`nullOnDelete`) instead of pointing at a slot of a
 * different exercise.
 */
final class RoutineEditService
{
    /**
     * Added to the surviving rows before their final positions are written, so
     * `unique(cycle_day_id, order)` never sees a transient duplicate.
     */
    private const ORDER_OFFSET = 1000;

    public function __construct(private ManualRoutinePlanService $manualPlan) {}

    public function apply(Routine $routine, ManualRoutineData $data): Cycle
    {
        $cycle = $this->activeCycle($routine);
        $catalogue = $this->manualPlan->catalogue($data);
        $days = $this->matchDays($cycle, $data);

        $this->ensureExercisesBelongToTheirDay($days);
        $this->ensureNoDuplicateExercises($days, $catalogue);
        $completed = $this->ensureCompletedDaysUnchanged($days, $catalogue);

        $removedExerciseIds = collect();

        foreach ($days as [$day, $payload]) {
            if (! $completed->contains($day->id)) {
                $removedExerciseIds = $removedExerciseIds->merge($this->applyDay($day, $payload, $catalogue));
            }
        }

        $this->dropRecommendationsOfRemovedExercises($routine, $cycle, $removedExerciseIds);

        return $cycle;
    }

    private function activeCycle(Routine $routine): Cycle
    {
        throw_if($routine->status === RoutineStatus::Archived, new RoutineArchivedException);
        throw_if(
            $routine->cycles()->where('status', CycleStatus::Generating)->exists(),
            new CycleGenerationInProgressException,
        );

        $cycle = $routine->cycles()
            ->where('status', CycleStatus::Active)
            ->with('cycleDays.dayExercises')
            ->first();

        throw_if($cycle === null, new RoutineHasNoActiveCycleException);

        return $cycle;
    }

    /**
     * Pairs each payload day with its stored day.
     *
     * @return Collection<int, array{0: CycleDay, 1: ManualRoutineDayData}>
     */
    private function matchDays(Cycle $cycle, ManualRoutineData $data): Collection
    {
        $stored = $cycle->cycleDays->keyBy('uuid');

        $pairs = collect($data->days)->map(fn (ManualRoutineDayData $day): array => [
            $stored->get($day->id) ?? throw new CycleDayNotInActiveCycleException,
            $day,
        ]);

        throw_if($pairs->count() !== $stored->count(), new RoutineDaysMismatchException);

        return $pairs->values();
    }

    /**
     * @param  Collection<int, array{0: CycleDay, 1: ManualRoutineDayData}>  $days
     */
    private function ensureExercisesBelongToTheirDay(Collection $days): void
    {
        foreach ($days as [$day, $payload]) {
            $own = $day->dayExercises->pluck('uuid');

            $foreign = collect($payload->exercises)->pluck('id')->filter()->diff($own);

            throw_if($foreign->isNotEmpty(), new DayExerciseNotInDayException);
        }
    }

    /**
     * @param  Collection<int, array{0: CycleDay, 1: ManualRoutineDayData}>  $days
     * @param  Collection<string, Exercise>  $catalogue
     */
    private function ensureNoDuplicateExercises(Collection $days, Collection $catalogue): void
    {
        foreach ($days as [, $payload]) {
            $ids = collect($payload->exercises)->map(fn (ManualRoutineExerciseData $slot): int => $catalogue[$slot->exercise_id]->id);

            throw_if($ids->duplicates()->isNotEmpty(), new DuplicateDayExerciseException);
        }
    }

    /**
     * A completed day is read-only, but a whole-routine request carries every
     * day, so it must come back exactly as stored.
     *
     * @param  Collection<int, array{0: CycleDay, 1: ManualRoutineDayData}>  $days
     * @param  Collection<string, Exercise>  $catalogue
     * @return Collection<int, int> the ids of the completed days
     */
    private function ensureCompletedDaysUnchanged(Collection $days, Collection $catalogue): Collection
    {
        $completedIds = CycleDay::query()
            ->whereIn('id', $days->pluck(0)->pluck('id'))
            ->whereHas('trainingSessions', fn ($sessions) => $sessions->where('status', SessionStatus::Completed))
            ->pluck('id');

        foreach ($days as [$day, $payload]) {
            throw_if(
                $completedIds->contains($day->id) && $this->snapshot($day, $payload, $catalogue) !== $this->storedSnapshot($day),
                new CycleDayAlreadyCompletedException,
            );
        }

        return $completedIds;
    }

    /**
     * @param  Collection<string, Exercise>  $catalogue
     * @return array<string, mixed>
     */
    private function snapshot(CycleDay $day, ManualRoutineDayData $payload, Collection $catalogue): array
    {
        return [
            'label' => $payload->label,
            'exercises' => collect($payload->exercises)->map(fn (ManualRoutineExerciseData $slot, int $index): array => [
                'id' => $slot->id,
                'exercise_id' => $catalogue[$slot->exercise_id]->id,
                'order' => $index + 1,
                'sets' => $slot->sets,
                'rep_min' => $slot->rep_min,
                'rep_max' => $slot->rep_max,
                'rest_seconds' => $slot->rest_seconds,
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedSnapshot(CycleDay $day): array
    {
        return [
            'label' => $day->label,
            'exercises' => $day->dayExercises->sortBy('order')->map(fn (DayExercise $slot): array => [
                'id' => $slot->uuid,
                'exercise_id' => $slot->exercise_id,
                'order' => $slot->order,
                'sets' => $slot->sets,
                'rep_min' => $slot->rep_min,
                'rep_max' => $slot->rep_max,
                'rest_seconds' => $slot->rest_seconds,
            ])->values()->all(),
        ];
    }

    /**
     * @param  Collection<string, Exercise>  $catalogue
     * @return Collection<int, int> the catalogue ids of the exercises removed from the day
     */
    private function applyDay(CycleDay $day, ManualRoutineDayData $payload, Collection $catalogue): Collection
    {
        $stored = $day->dayExercises->keyBy('uuid');

        $kept = collect($payload->exercises)
            ->filter(fn (ManualRoutineExerciseData $slot): bool => $slot->id !== null
                && $stored[$slot->id]->exercise_id === $catalogue[$slot->exercise_id]->id)
            ->pluck('id');

        $removed = $stored->reject(fn (DayExercise $slot): bool => $kept->contains($slot->uuid));

        DayExercise::query()->whereIn('id', $removed->pluck('id'))->delete();
        DayExercise::query()->where('cycle_day_id', $day->id)->increment('order', self::ORDER_OFFSET);

        foreach ($payload->exercises as $index => $slot) {
            $attributes = [
                'order' => $index + 1,
                'sets' => $slot->sets,
                'rep_min' => $slot->rep_min,
                'rep_max' => $slot->rep_max,
                'rest_seconds' => $slot->rest_seconds,
            ];

            if ($kept->contains($slot->id)) {
                // A query update, not the model: the in-memory `order` is stale after the offset.
                DayExercise::query()->whereKey($stored[$slot->id]->id)->update($attributes);

                continue;
            }

            $day->dayExercises()->create($attributes + [
                'exercise_id' => $catalogue[$slot->exercise_id]->id,
                'target_weight_kg' => null,
                'target_rpe' => null,
                'rationale' => '',
            ]);
        }

        $day->update([
            'label' => $payload->label,
            'focus_muscle_groups' => $this->manualPlan->focusMuscleGroups(
                collect($payload->exercises)->map(fn (ManualRoutineExerciseData $slot): Exercise => $catalogue[$slot->exercise_id]),
            ),
        ]);

        return $removed->pluck('exercise_id')->values();
    }

    /**
     * A recommendation is keyed by (routine, exercise), so it only goes once
     * the exercise is gone from every day of the cycle.
     *
     * @param  Collection<int, int>  $removedExerciseIds
     */
    private function dropRecommendationsOfRemovedExercises(Routine $routine, Cycle $cycle, Collection $removedExerciseIds): void
    {
        $stillPrescribed = DayExercise::query()
            ->whereIn('cycle_day_id', $cycle->cycleDays()->pluck('id'))
            ->whereIn('exercise_id', $removedExerciseIds)
            ->pluck('exercise_id');

        ExerciseRecommendation::query()
            ->where('routine_id', $routine->id)
            ->where('status', RecommendationStatus::Active)
            ->whereIn('exercise_id', $removedExerciseIds->diff($stillPrescribed))
            ->delete();
    }
}
