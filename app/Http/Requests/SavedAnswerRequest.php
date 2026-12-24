<?php

namespace App\Http\Requests;

use App\Enums\FormQuestionKind;
use App\Models\SavedAnswer;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * An answer the person writes or changes by hand. A new one is text. One that
 * came from a form keeps its kind.
 */
class SavedAnswerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $answer = $this->route('answer');
        $answer instanceof SavedAnswer ? Gate::authorize('update', $answer) : Gate::authorize('create', SavedAnswer::class);

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:1000', function (string $attribute, mixed $value, Closure $fail): void {
                // Only marks would be the same as any other question without words.
                if (is_string($value) && ! preg_match('/[\pL\pN]/u', $value)) {
                    $fail('saved_answers.error_question')->translate();
                }
            }],
            'values' => ['required', 'array', 'list', $this->kind() === FormQuestionKind::Multiple ? 'max:50' : 'size:1'],
            'values.*' => [
                'required', 'string', 'max:4000',
                ...($this->kind() === FormQuestionKind::Number ? ['regex:/^-?\d+(\.\d+)?$/D'] : []),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['values.*.regex' => __('saved_answers.error_number')];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $answer = __('saved_answers.field.answer');

        return ['question' => __('saved_answers.field.question'), 'values' => $answer, 'values.*' => $answer];
    }

    /**
     * Never in place of another answer, which would be lost without a word.
     *
     * @throws ValidationException
     */
    public function save(SavedAnswer $answer): void
    {
        $data = $this->validated();
        $key = SavedAnswer::key($data['question'], $this->kind());

        try {
            if (SavedAnswer::query()->where('question_key', $key)->whereKeyNot($answer->id)->exists()) {
                throw $this->known();
            }

            $answer->fill(['question_key' => $key, 'kind' => $this->kind(), 'question' => $data['question'], 'values' => $data['values']])->save();
        } catch (UniqueConstraintViolationException) {
            throw $this->known();
        }
    }

    private function kind(): FormQuestionKind
    {
        $answer = $this->route('answer');

        return $answer instanceof SavedAnswer ? $answer->kind : FormQuestionKind::Text;
    }

    private function known(): ValidationException
    {
        return ValidationException::withMessages(['question' => __('saved_answers.error_known')]);
    }
}
