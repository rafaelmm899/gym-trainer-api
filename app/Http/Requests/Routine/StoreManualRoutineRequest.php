<?php

namespace App\Http\Requests\Routine;

use App\Enums\Shared\Goal;
use App\Models\Routine;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreManualRoutineRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        return $user !== null && $user->can('create', Routine::class);
    }

    /**
     * @return array<string, array<int, ValidationRule|Closure|string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'goal' => ['required', Rule::enum(Goal::class)],
            'days_per_cycle' => ['required', 'integer', 'between:1,7'],
            'days' => ['required', 'array', 'min:1', 'max:7', $this->matchesDaysPerCycle()],
            'days.*.label' => ['required', 'string', 'max:255'],
            'days.*.exercises' => ['required', 'array', 'min:1', 'max:12'],
            'days.*.exercises.*.exercise_id' => ['required', 'uuid', 'exists:exercises,uuid'],
            'days.*.exercises.*.sets' => ['required', 'integer', 'between:1,10'],
            'days.*.exercises.*.rep_min' => ['required', 'integer', 'between:1,100'],
            'days.*.exercises.*.rep_max' => ['required', 'integer', 'max:100', 'gte:days.*.exercises.*.rep_min'],
            'days.*.exercises.*.rest_seconds' => ['required', 'integer', 'between:0,600'],
            'days.*.exercises.*.target_weight_kg' => ['nullable', 'numeric', 'between:0,1000'],
        ];
    }

    private function matchesDaysPerCycle(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_array($value) && count($value) !== (int) $this->input('days_per_cycle')) {
                $fail('The days must contain exactly days_per_cycle entries.');
            }
        };
    }
}
