<?php

namespace App\Concerns;

use App\Enums\CareerFactKind;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

trait CareerFactValidationRules
{
    /**
     * The rules for the data of a fact. The top-level keys are its fields.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, array<int, Closure|ValidationRule|array<mixed>|string>>
     */
    protected function careerFactRules(CareerFactKind $kind, array $input): array
    {
        $text = ['required', 'string', 'max:255'];
        $optionalText = ['nullable', 'string', 'max:255'];
        $longText = ['required', 'string', 'max:2000'];
        $optionalLongText = ['nullable', 'string', 'max:2000'];
        $url = ['string', 'url:http,https', 'max:2048'];

        return match ($kind) {
            CareerFactKind::Contact => [
                'name' => $text,
                'email' => [...$text, 'email'],
                'phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[\d\s().-]{6,}$/'],
                'location' => $optionalText,
            ],
            CareerFactKind::Summary, CareerFactKind::Achievement => [
                'text' => $longText,
            ],
            CareerFactKind::Experience => [
                'role' => $text,
                'role_en' => $optionalText,
                'employer' => $text,
                'location' => $optionalText,
                'start' => ['required', $this->monthRule(past: true)],
                'end' => ['nullable', $this->monthRule(from: $input['start'] ?? null)],
            ],
            CareerFactKind::Education => [
                'qualification' => $text,
                'qualification_en' => $optionalText,
                'institution' => $text,
                'start' => ['nullable', $this->monthRule()],
                'end' => ['nullable', $this->monthRule(from: $input['start'] ?? null)],
                'description' => $optionalLongText,
            ],
            CareerFactKind::Skill => [
                'name' => $text,
            ],
            CareerFactKind::Language => [
                'name' => $text,
                'level' => ['required', Rule::in(['native', 'C2', 'C1', 'B2', 'B1', 'A2', 'A1'])],
            ],
            CareerFactKind::Certification => [
                'name' => $text,
                'name_en' => $optionalText,
                'issuer' => $optionalText,
                'issued' => ['nullable', $this->monthRule(past: true)],
                'expires' => ['nullable', $this->monthRule(from: $input['issued'] ?? null)],
                'url' => ['nullable', ...$url],
            ],
            CareerFactKind::Project => [
                'name' => $text,
                'description' => $optionalLongText,
                'start' => ['nullable', $this->monthRule(past: true)],
                'end' => ['nullable', $this->monthRule(from: $input['start'] ?? null)],
                'url' => ['nullable', ...$url],
            ],
            CareerFactKind::Link => [
                'label' => $text,
                'url' => ['required', ...$url],
            ],
            CareerFactKind::Preferences => [
                'roles' => ['nullable', 'list', 'max:20'],
                'roles.*' => $text,
                'locations' => ['nullable', 'list', 'max:20'],
                'locations.*' => $text,
                'excluded_locations' => ['nullable', 'list', 'max:20'],
                'excluded_locations.*' => $text,
                'work_arrangement' => ['nullable', Rule::in(['remote', 'hybrid', 'on_site', 'any'])],
                'salary_amount' => ['nullable', 'integer', 'min:1', 'max:10000000'],
                'salary_period' => ['nullable', 'required_with:salary_amount', Rule::in(['year', 'month'])],
                'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:365'],
                'right_to_work_eu' => ['nullable', 'boolean'],
            ],
        };
    }

    /**
     * A month such as `2027-01`, which also sorts as text.
     *
     * @param  mixed  $from  The month this one may not come before.
     */
    private function monthRule(mixed $from = null, bool $past = false): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($from, $past): void {
            if (! is_string($value) || ! preg_match('/^(19[3-9]\d|20\d\d)-(0[1-9]|1[0-2])$/D', $value)) {
                $fail('career_profile.error_month')->translate();
            } elseif ($past && $value > now('Europe/Lisbon')->format('Y-m')) {
                $fail('career_profile.error_future')->translate();
            } elseif (is_string($from) && $value < $from) {
                $fail($attribute === 'expires' ? 'career_profile.error_expires_before_issued' : 'career_profile.error_end_before_start')->translate();
            }
        };
    }
}
