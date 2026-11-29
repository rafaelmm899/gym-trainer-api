<?php

namespace App\Data\Routine;

use App\Enums\Shared\Goal;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A whole routine as the user builds it by hand: sent as is on create and as
 * the full desired state on edit. The position of the day in the list is its
 * `order`.
 */
final class ManualRoutineData extends Data
{
    /**
     * @param  list<ManualRoutineDayData>  $days
     */
    public function __construct(
        public readonly string $name,
        public readonly Goal $goal,
        #[DataCollectionOf(ManualRoutineDayData::class)]
        public readonly array $days,
        public readonly ?int $days_per_cycle = null,
    ) {}
}
