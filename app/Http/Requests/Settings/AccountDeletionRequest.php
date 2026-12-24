<?php

namespace App\Http\Requests\Settings;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * The word to type, besides the password.
 */
class AccountDeletionRequest extends ProfileDeleteRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || Str::upper(trim($value)) !== __('delete_account.word')) {
                    $fail(__('delete_account.word_wrong', ['word' => __('delete_account.word')]));
                }
            }],
            ...parent::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['confirmation' => __('delete_account.word_field')];
    }
}
