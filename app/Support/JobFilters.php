<?php

namespace App\Support;

use App\Enums\JobSource;
use App\Enums\PostedWithin;
use App\Enums\WorkMode;
use BackedEnum;
use Illuminate\Support\Str;

/**
 * What the person wants to see in the job list. It comes from the address of
 * the page or from a saved search, and what makes no sense is left out.
 */
final readonly class JobFilters
{
    /**
     * @param  string|null  $q  All of these words
     * @param  string|null  $exclude  None of these words
     * @param  list<WorkMode>  $workModes  Any of them. Empty means all.
     * @param  list<JobSource>  $sources  Any of them. Empty means all.
     * @param  int|null  $salary  In euros a year
     * @param  bool  $unknownSalary  With `salary`, also the jobs that do not say
     * @param  bool|null  $applied  Whether the person applied. Null means both.
     * @param  bool  $closed  Also the closed and expired ones
     */
    private function __construct(
        public ?string $q,
        public ?string $exclude,
        public ?string $location,
        public array $workModes,
        public array $sources,
        public ?PostedWithin $postedWithin,
        public ?int $salary,
        public bool $unknownSalary,
        public ?int $score,
        public ?bool $applied,
        public bool $closed,
    ) {}

    /**
     * @param  array<array-key, mixed>  $query
     */
    public static function from(array $query): self
    {
        $salary = self::number($query['salary'] ?? null, 9999999);

        return new self(
            q: self::text($query['q'] ?? null, 200),
            exclude: self::text($query['exclude'] ?? null, 200),
            location: self::text($query['location'] ?? null, 100),
            workModes: self::cases(WorkMode::class, $query['work_mode'] ?? null),
            sources: self::cases(JobSource::class, $query['source'] ?? null),
            postedWithin: self::cases(PostedWithin::class, $query['posted_within'] ?? null)[0] ?? null,
            salary: $salary,
            unknownSalary: $salary !== null && self::yes($query['unknown_salary'] ?? null) === true,
            score: self::number($query['score'] ?? null, 100),
            applied: self::yes($query['applied'] ?? null),
            closed: self::yes($query['closed'] ?? null) === true,
        );
    }

    /**
     * Only what is set, always in the same way, for an address and to save.
     *
     * @return array<string, string|int|list<string>>
     */
    public function toQuery(): array
    {
        return array_filter([
            'q' => $this->q,
            'exclude' => $this->exclude,
            'location' => $this->location,
            'work_mode' => array_column($this->workModes, 'value'),
            'source' => array_column($this->sources, 'value'),
            'posted_within' => $this->postedWithin?->value,
            'salary' => $this->salary,
            'unknown_salary' => $this->unknownSalary ? 1 : null,
            'score' => $this->score,
            'applied' => $this->applied === null ? null : (int) $this->applied,
            'closed' => $this->closed ? 1 : null,
        ], fn (mixed $value) => $value !== null && $value !== []);
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = is_string($value) && mb_check_encoding($value, 'UTF-8') ? Str::squish(mb_substr($value, 0, $max)) : '';

        return $value === '' ? null : $value;
    }

    private static function number(mixed $value, int $max): ?int
    {
        $number = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        return $number === false || $number < 1 || $number > $max ? null : $number;
    }

    private static function yes(mixed $value): ?bool
    {
        return match ($value) {
            1, '1' => true,
            0, '0' => false,
            default => null,
        };
    }

    /**
     * In the order of the enum, so the order they were chosen in is the same
     * search.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return list<T>
     */
    private static function cases(string $enum, mixed $values): array
    {
        $values = is_array($values) ? $values : [$values];

        return array_values(array_filter($enum::cases(), fn (BackedEnum $case) => in_array($case->value, $values, true)));
    }
}
