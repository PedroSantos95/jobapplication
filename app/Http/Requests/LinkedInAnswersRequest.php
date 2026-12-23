<?php

namespace App\Http\Requests;

use App\Enums\FormQuestionKind;
use App\Models\Application;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * The person's answers to the questions of a form, one for each question of
 * the last visit and in the same order.
 */
class LinkedInAnswersRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('update', $this->route('application'));

        return true;
    }

    /**
     * @return array<string, list<string|In>>
     */
    public function rules(): array
    {
        $rules = ['visit' => ['required', 'string']];

        foreach ($this->questions() as $index => $question) {
            $kind = FormQuestionKind::from($question['kind']);
            $rules["answers.{$index}.values"] = [
                $question['required'] ? 'required' : 'present', 'array', 'list',
                'max:'.($kind === FormQuestionKind::Multiple ? count($question['options']) : 1),
            ];
            $rules["answers.{$index}.values.*"] = ['required', 'string', ...match ($kind) {
                FormQuestionKind::Text => ['max:'.min($question['max_length'] ?? 4000, 4000)],
                FormQuestionKind::Number => ['numeric', 'regex:/^-?\d{1,15}(\.\d{1,4})?$/D'],
                FormQuestionKind::Choice, FormQuestionKind::Multiple => [Rule::in($question['options'])],
                FormQuestionKind::Agreement => ['in:yes'],
            }];
            $rules["answers.{$index}.save"] = ['required', 'boolean'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'answers.*.values' => __('linkedin_apply.answer'),
            'answers.*.values.*' => __('linkedin_apply.answer'),
        ];
    }

    /**
     * @return array<int, array{values: list<string>, save: bool}>
     */
    public function answers(): array
    {
        return array_map(fn (int $index) => [
            'values' => array_values($this->input("answers.{$index}.values")),
            'save' => $this->boolean("answers.{$index}.save"),
        ], array_keys($this->questions()));
    }

    /**
     * @return list<array{question: string, kind: string, options: list<string>, required: bool, max_length: int|null, suggestion: list<string>, refused: bool}>
     */
    private function questions(): array
    {
        $application = $this->route('application');

        return $application instanceof Application ? $application->linkedInSubmission->questions ?? [] : [];
    }
}
