<?php

namespace App\Actions;

use App\Enums\ContractType;
use App\Enums\JobSource;
use App\Enums\SalaryPeriod;
use App\Enums\WorkMode;
use App\Models\JobFeed;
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
    /** A change to any of these may show that it is the same as another. */
    private const array COMPARED = ['title', 'company', 'normalized_url', 'location', 'country', 'work_mode', 'description'];

    public function __construct(private MergeJobs $merge) {}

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
        return $this->save($source, $this->validate($data));
    }

    /**
     * Save a job an import found. One the person already has gets what the
     * source says now. What the source leaves out stays, and so does the
     * archive.
     *
     * @param  array<string, mixed>  $data  The fields in `rules()`
     *
     * @throws ValidationException
     */
    public function import(JobSource $source, array $data): JobPosting
    {
        $data = $this->validate($data);
        $job = $this->save($source, $data);

        // What one person's import finds never changes a job of everybody.
        if (! $job->wasRecentlyCreated && ! $job->isShared()) {
            $job->update($this->news($data));
            $this->place($job);
        }

        return $job;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function save(JobSource $source, array $data): JobPosting
    {
        $link = isset($data['url']) ? JobLink::parse($data['url']) : null;
        $values = $this->values($source, $data, $link);
        $existing = $this->find($source, $values['external_id'], $link);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($values): JobPosting {
                $job = JobPosting::create($values);
                $this->place($job);

                return $job;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Added by another request in the meantime.
            return $this->find($source, $values['external_id'], $link) ?? throw $exception;
        }
    }

    /**
     * Save a job of a feed, for everybody. A known one becomes what the source
     * says now, without what it no longer says, and is open again if it was
     * closed. Only ImportJobFeed calls this.
     *
     * @param  array<string, mixed>  $data  The fields in `rules()`
     *
     * @throws ValidationException
     */
    public function share(JobFeed $feed, string $externalId, array $data): JobPosting
    {
        $data = $this->validate([...$data, 'external_id' => $externalId]);
        $link = isset($data['url']) ? JobLink::parse($data['url']) : null;

        $job = $feed->jobs()->firstOrNew(['external_id' => $externalId]);
        $job->fill([
            ...array_fill_keys(array_keys(self::rules()), null),
            ...$this->values($feed->source, $data, $link),
            'closed_at' => null,
        ])->save();
        $this->place($job);

        return $job;
    }

    private function place(JobPosting $job): void
    {
        if ($job->wasRecentlyCreated || $job->wasChanged(self::COMPARED)) {
            // A copy, so `$job` still says what the save did.
            $this->merge->place(clone $job);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(JobSource $source, array $data, ?JobLink $link): array
    {
        return [
            ...$data,
            'source' => $source,
            'external_id' => $data['external_id'] ?? ($source === JobSource::LinkedIn ? $link?->linkedInJobId() : null),
            'url' => $link?->url(),
            'normalized_url' => $link?->normalized(),
            'published_at' => $this->utc($data['published_at'] ?? null),
            'expires_at' => $this->utc($data['expires_at'] ?? null),
        ];
    }

    /**
     * One of the current person's own jobs first, and then a shared one. A
     * shared job that is not in their list does not count, or they could not
     * add it.
     */
    public function find(JobSource $source, ?string $externalId, ?JobLink $link): ?JobPosting
    {
        $byId = $externalId === null ? null : JobPosting::query()
            ->listed()
            ->where('source', $source)
            ->where('external_id', $externalId)
            ->orderByRaw('user_id is null')
            ->first();

        return $byId ?? ($link === null ? null : JobPosting::query()
            ->listed()
            ->where('normalized_url', $link->normalized())
            ->orderByRaw('user_id is null')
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
            'easy_apply' => ['nullable', 'boolean'],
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

    /**
     * What to change in a known job. How it was found never changes.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function news(array $data): array
    {
        $data = [
            ...$data,
            'published_at' => $this->utc($data['published_at'] ?? null),
            'expires_at' => $this->utc($data['expires_at'] ?? null),
        ];
        $news = Arr::whereNotNull(Arr::except($data, ['external_id', 'url']));

        // These only mean something together.
        foreach (['location' => ['country'], 'salary_currency' => ['salary_min', 'salary_max', 'salary_period']] as $field => $with) {
            if (isset($news[$field])) {
                $news = [...$news, ...array_fill_keys($with, null), ...Arr::only($data, $with)];
            }
        }

        return $news;
    }

    private function utc(?string $instant): ?string
    {
        return $instant === null ? null : Date::parse($instant)->utc()->toDateTimeString();
    }
}
