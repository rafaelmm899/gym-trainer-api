<?php

namespace App\Http\Resources\Cycle;

use App\Models\CycleDay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CycleDay
 */
class CycleDayResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'order' => $this->order,
            'label' => $this->label,
            'focus_muscle_groups' => $this->focus_muscle_groups,
            'rationale' => $this->rationale,
            'progression_state' => $this->progression_state->value,
            'is_completed' => $this->when(
                array_key_exists('is_completed', $this->resource->getAttributes()),
                fn (): bool => (bool) $this->resource->getAttribute('is_completed'),
            ),
            'cycle' => $this->whenLoaded('cycle', fn (): array => [
                'id' => $this->cycle->uuid,
                'sequence_number' => $this->cycle->sequence_number,
            ]),
            'exercises' => DayExerciseResource::collection($this->whenLoaded('dayExercises')),
        ];
    }
}
