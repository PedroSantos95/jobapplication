<?php

namespace App\Http\Requests\CareerProfile;

use App\Concerns\CareerFactValidationRules;
use App\Enums\CareerFactKind;
use App\Models\CareerFact;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Adds a fact, or changes the one in the route. A fact keeps its kind and
 * parent. CareerProposalRequest does the same for a proposal.
 */
class CareerFactRequest extends FormRequest
{
    use CareerFactValidationRules;

    public function authorize(): bool
    {
        $fact = $this->fact();

        $fact === null
            ? Gate::authorize('create', CareerFact::class)
            : Gate::authorize('update', $fact);

        return true;
    }

    /**
     * @return array<string, array<int, Closure|ValidationRule|array<mixed>|string|object>>
     */
    public function rules(): array
    {
        $kind = $this->kind();

        if ($kind === null) {
            return ['kind' => ['required', Rule::enum(CareerFactKind::class)]];
        }

        $parent = $this->fact() !== null ? [] : [
            'parent_id' => $kind === CareerFactKind::Achievement
                ? ['required', 'string', Rule::exists(CareerFact::class, 'id')
                    ->where('user_id', $this->user()->id)
                    ->where('kind', CareerFactKind::Experience->value)]
                : ['prohibited'],
        ];

        return [...$parent, ...$this->careerFactRules($kind, $this->all())];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['salary_period.required_with' => __('career_profile.error_salary_period')];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $names = [];

        foreach (array_keys($this->rules()) as $field) {
            $key = 'career_profile.field.'.Str::before($field, '.');
            $names[$field] = Str::lcfirst(__($key));
        }

        return $names;
    }

    public function kind(): ?CareerFactKind
    {
        return $this->fact()->kind ?? $this->enum('kind', CareerFactKind::class);
    }

    /**
     * The validated data with every field of the kind, null when left out.
     *
     * @return array<string, mixed>
     */
    public function factData(): array
    {
        $data = [];

        foreach ($this->rules() as $field => $rules) {
            if ($field === 'parent_id' || str_contains($field, '.')) {
                continue;
            }

            $value = $this->validated($field);

            $data[$field] = match (true) {
                $value === null => null,
                in_array('integer', $rules, true) => (int) $value,
                in_array('boolean', $rules, true) => (bool) $value,
                default => $value,
            };
        }

        return $data;
    }

    private function fact(): ?CareerFact
    {
        $fact = $this->route('fact');

        return $fact instanceof CareerFact ? $fact : null;
    }
}
