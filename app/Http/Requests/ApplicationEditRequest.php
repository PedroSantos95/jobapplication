<?php

namespace App\Http\Requests;

use App\Support\DraftEdits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * The texts of an application as the person left them. `version` is the one
 * they started from and `latest` the newest one they knew about.
 */
class ApplicationEditRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('update', $this->route('application'));

        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $rules = [
            'version' => ['required', 'integer', 'min:1'],
            'latest' => ['required', 'integer', 'min:1'],
            'cv' => ['required', 'array'],
            'cv.contact' => ['required', 'array'],
            'cv.summary' => ['required', 'string', 'max:5000'],
            'email.subject' => ['required', 'string', 'max:255'],
        ];

        foreach (DraftEdits::CONTACT as $field => $required) {
            $rules["cv.contact.{$field}"] = $this->text($required, $field === 'email' ? 'email' : null);
        }

        foreach (DraftEdits::FIELDS as $section => $fields) {
            $rules["cv.{$section}"] = ['present', 'array', 'max:100'];
            $rules["cv.{$section}.*"] = ['array'];
            $rules["cv.{$section}.*.fact_id"] = ['required', 'string', 'max:40'];

            foreach ($fields as $field => $required) {
                $rules["cv.{$section}.*.{$field}"] = $this->text($required);
            }

            if (in_array($section, DraftEdits::WITH_LINES, true)) {
                $rules["cv.{$section}.*.lines"] = ['nullable', 'string', 'max:8000'];
            }
        }

        foreach (['letter', 'email'] as $part) {
            $rules[$part] = ['required', 'array'];
            $rules["{$part}.body"] = ['required', 'string', 'max:10000'];

            foreach (['greeting', 'closing', 'signature'] as $field) {
                $rules["{$part}.{$field}"] = $this->text(true);
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $names = [
            'cv.summary' => __('applications.field.summary'),
            'email.subject' => __('applications.subject'),
        ];

        foreach (array_keys(DraftEdits::CONTACT) as $field) {
            $names["cv.contact.{$field}"] = __("career_profile.field.{$field}");
        }

        foreach (DraftEdits::FIELDS as $section => $fields) {
            $names["cv.{$section}.*.lines"] = __('applications.field.lines');

            foreach (array_keys($fields) as $field) {
                $names["cv.{$section}.*.{$field}"] = __("career_profile.field.{$field}");
            }
        }

        foreach (['letter', 'email'] as $part) {
            foreach (['body', 'greeting', 'closing', 'signature'] as $field) {
                $names["{$part}.{$field}"] = __("applications.field.{$field}");
            }
        }

        return array_map(mb_strtolower(...), $names);
    }

    /**
     * @return list<string>
     */
    private function text(bool $required, ?string $rule = null): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'max:255', ...($rule === null ? [] : [$rule])];
    }
}
