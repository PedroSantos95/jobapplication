<?php

namespace App\Actions;

use App\Enums\ContractType;
use App\Enums\JobSource;
use App\Enums\SalaryPeriod;
use App\Enums\WorkMode;
use App\Models\JobPosting;
use App\Support\HtmlToText;
use App\Support\JobLink;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes jobs, for the form and for every import.
 */
class SaveJobPosting
{
    /**
     * Save a job for the current person. A job they already have, by its ID at
     * the source or by its link, is returned as it is, archived or not:
     * `wasRecentlyCreated` tells the difference.
     *
     * The description is plain text. Convert HTML with HtmlToText first.
     *
     * @param  array<string, mixed>  $data  The fields in `rules()`
     *
     * @throws ValidationException
     */
    public function handle(JobSource $source, array $data): JobPosting
    {
        $data = $this->validate($data);
        $link = isset($data['url']) ? JobLink::parse($data['url']) : null;

        $values = [
            ...$data,
            'source' => $source,
            'external_id' => $data['external_id'] ?? ($source === JobSource::LinkedIn ? $link?->linkedInJobId() : null),
            'url' => $link?->url(),
            'normalized_url' => $link?->normalized(),
            'published_at' => $this->utc($data['published_at'] ?? null),
            'expires_at' => $this->utc($data['expires_at'] ?? null),
        ];

        $existing = $this->find($source, $values['external_id'], $link);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(fn () => JobPosting::create($values));
        } catch (UniqueConstraintViolationException $exception) {
            // Added by another request in the meantime.
            return $this->find($source, $values['external_id'], $link) ?? throw $exception;
        }
    }

    public function find(JobSource $source, ?string $externalId, ?JobLink $link): ?JobPosting
    {
        $byId = $externalId === null ? null : JobPosting::query()
            ->where('source', $source)
            ->where('external_id', $externalId)
            ->first();

        return $byId ?? ($link === null ? null : JobPosting::query()
            ->where('normalized_url', $link->normalized())
            ->first());
    }

    /**
     * @return array<string, array<int, Closure|ValidationRule|string|object>>
     */
    public static function rules(): array
    {
        $salary = ['nullable', 'numeric', 'min:0', 'max:999999999'];

        return [
            'external_id' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || JobLink::parse($value) === null) {
                    $fail('jobs.error_link')->translate();
                }
            }],
            'title' => ['required', 'string', 'max:255'],
            'company' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/D'],
            'work_mode' => ['nullable', Rule::enum(WorkMode::class)],
            'contract_type' => ['nullable', Rule::enum(ContractType::class)],
            'salary_min' => $salary,
            'salary_max' => $salary,
            'salary_currency' => ['nullable', 'required_with:salary_min,salary_max', 'string', 'regex:/^[A-Z]{3}$/D'],
            'salary_period' => ['nullable', 'required_with:salary_min,salary_max', Rule::enum(SalaryPeriod::class)],
            'language' => ['nullable', 'string', 'regex:/^[a-z]{2}$/D'],
            'description' => ['required', 'string', 'max:50000'],
            'published_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validate(array $data): array
    {
        foreach (['title', 'company', 'location', 'description'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $text = HtmlToText::tidy($data[$field]);
                $data[$field] = $field === 'description' ? $text : Str::squish($text);
            }
        }

        $rules = self::rules();
        $names = Arr::mapWithKeys(array_keys($rules), fn (string $field) => [$field => Str::lcfirst(__("jobs.field.{$field}"))]);

        return Validator::make($data, $rules, attributes: $names)->validate();
    }

    private function utc(?string $instant): ?string
    {
        return $instant === null ? null : Date::parse($instant)->utc()->toDateTimeString();
    }
}
