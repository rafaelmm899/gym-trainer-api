<?php

namespace App\Http\Requests\Routine;

use App\Enums\Shared\Goal;
use App\Models\Routine;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoutineRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        return $user !== null && $user->can('update', $this->route('routine'));
    }

    /**
     * @return array<string, array<int, ValidationRule|string>>
     */
    public function rules(): array
    {
        /** @var Routine|null $routine */
        $routine = $this->route('routine');

        return [
            'name' => ['required', 'string', 'max:255'],
            'goal' => ['required', Rule::enum(Goal::class)],
            'days_per_cycle' => ['sometimes', 'integer', Rule::in([$routine?->days_per_cycle])],
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*.id' => ['required', 'uuid', 'distinct'],
            'days.*.label' => ['required', 'string', 'max:255'],
            'days.*.exercises' => ['required', 'array', 'min:1', 'max:12'],
            'days.*.exercises.*.id' => ['nullable', 'uuid'],
            'days.*.exercises.*.exercise_id' => ['required', 'uuid', 'exists:exercises,uuid'],
            'days.*.exercises.*.sets' => ['required', 'integer', 'between:1,10'],
            'days.*.exercises.*.rep_min' => ['required', 'integer', 'between:1,100'],
            'days.*.exercises.*.rep_max' => ['required', 'integer', 'max:100', 'gte:days.*.exercises.*.rep_min'],
            'days.*.exercises.*.rest_seconds' => ['required', 'integer', 'between:0,600'],
            'days.*.exercises.*.target_weight_kg' => ['prohibited'],
        ];
    }
}
