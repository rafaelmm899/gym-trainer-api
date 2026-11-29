<?php

namespace App\Data\Routine;

use Spatie\LaravelData\Data;

/**
 * One exercise of a manually built day. `id` is the existing `day_exercises`
 * uuid on an edit (absent = a new exercise); `exercise_id` is the catalogue
 * exercise uuid. `target_weight_kg` is only read on create.
 */
final class ManualRoutineExerciseData extends Data
{
    public function __construct(
        public readonly string $exercise_id,
        public readonly int $sets,
        public readonly int $rep_min,
        public readonly int $rep_max,
        public readonly int $rest_seconds,
        public readonly ?string $id = null,
        public readonly ?float $target_weight_kg = null,
    ) {}
}
