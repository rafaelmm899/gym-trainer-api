<?php

namespace App\Data\Routine;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * One day of a manually built routine; `id` is the existing `cycle_days` uuid
 * on an edit. The position of the exercise in the list is its `order`.
 */
final class ManualRoutineDayData extends Data
{
    /**
     * @param  list<ManualRoutineExerciseData>  $exercises
     */
    public function __construct(
        public readonly string $label,
        #[DataCollectionOf(ManualRoutineExerciseData::class)]
        public readonly array $exercises,
        public readonly ?string $id = null,
    ) {}
}
