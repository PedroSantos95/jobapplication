<?php

namespace App\JobFeeds;

use App\Enums\ContractType;
use App\Enums\JobFeedProblem;
use App\Enums\SalaryPeriod;
use App\Enums\WorkMode;
use App\Support\HtmlToText;
use App\Support\JobLink;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * The open jobs of ITJobs, through its official API.
 *
 * @see https://www.itjobs.pt/api/docs/job
 */
class ItJobs implements JobFeedReader
{
    private const string LIST = 'https://api.itjobs.pt/job/list.json';

    private const int PAGE_SIZE = 100;

    private const int MAX_PAGES = 200;

    /** The whole read, well within the lock of ImportJobFeed. */
    private const int MAX_SECONDS = 600;

    /** The place that means "outside Portugal". */
    private const string INTERNATIONAL = '29';

    private const array WORK_MODES = [WorkMode::OnSite, WorkMode::Remote, WorkMode::Hybrid];

    public function isConfigured(): bool
    {
        return $this->key() !== '';
    }

    public function read(): JobFeedRead
    {
        $jobs = [];
        $total = null;
        $deadline = now()->addSeconds(self::MAX_SECONDS);

        for ($page = 1; $page <= self::MAX_PAGES && now()->lessThan($deadline); $page++) {
            if ($page > 1) {
                // They state no limits, so stay far from any.
                Sleep::for(1)->second();
            }

            $answer = $this->page($page);

            if ($answer instanceof JobFeedRead) {
                return new JobFeedRead($jobs, $answer->problem, $answer->retryAfter);
            }

            $total ??= $answer['total'];
            $before = count($jobs);
            $jobs += $answer['jobs'];

            if ($answer['total'] !== $total) {
                return new JobFeedRead($jobs, JobFeedProblem::Changed);
            }

            // A page without anything new is the last one, whatever the total says.
            if (count($jobs) === $before || count($jobs) >= $total) {
                return new JobFeedRead($jobs, match (true) {
                    count($jobs) !== $total => JobFeedProblem::Changed,
                    $total === 0 => JobFeedProblem::Empty,
                    default => null,
                });
            }
        }

        return new JobFeedRead($jobs, JobFeedProblem::Unreachable);
    }

    /**
     * @return array{total: int, jobs: array<array<string, mixed>>}|JobFeedRead
     */
    private function page(int $page): array|JobFeedRead
    {
        try {
            $response = Http::timeout(20)->connectTimeout(10)->withoutRedirecting()->acceptJson()
                ->get(self::LIST, ['api_key' => $this->key(), 'limit' => self::PAGE_SIZE, 'page' => $page]);
        } catch (ConnectionException) {
            // Its message has the address, with the key.
            return new JobFeedRead([], JobFeedProblem::Unreachable);
        }

        $data = $response->json();

        $problem = match (true) {
            $response->tooManyRequests() => JobFeedProblem::RateLimited,
            in_array($response->status(), [400, 401, 403], true) || isset($data['error']) => JobFeedProblem::Refused,
            ! $response->successful() => JobFeedProblem::Unreachable,
            ! is_array($data) || ! is_numeric($data['total'] ?? null) || ! is_array($data['results'] ?? null) => JobFeedProblem::Unreadable,
            default => null,
        };

        if ($problem !== null) {
            return new JobFeedRead([], $problem, $this->retryAfter($response));
        }

        $jobs = [];

        foreach ($data['results'] as $job) {
            if (! is_array($job) || ! is_numeric($job['id'] ?? null)) {
                return new JobFeedRead([], JobFeedProblem::Unreadable);
            }

            $jobs[(string) $job['id']] = $this->job($job);
        }

        return ['total' => (int) $data['total'], 'jobs' => $jobs];
    }

    /**
     * What does not fit is left out. The company's phone and email are not
     * kept, because the app does not use them.
     *
     * @param  array<mixed>  $job
     * @return array<string, mixed>
     */
    private function job(array $job): array
    {
        $body = is_string($job['body'] ?? null) ? HtmlToText::convert($job['body']) : '';

        return [
            'title' => $this->line($job['title'] ?? null),
            'company' => $this->line($job['company']['name'] ?? null),
            'url' => $this->url($job),
            ...$this->place($job),
            'work_mode' => is_numeric($job['workModel'] ?? null) ? (self::WORK_MODES[(int) $job['workModel']] ?? null)?->value : null,
            'contract_type' => $this->contractType($job)?->value,
            ...$this->salary($job),
            'description' => mb_substr($body, 0, 50000),
            'published_at' => $this->instant($job['publishedAt'] ?? null),
        ];
    }

    private function line(mixed $value): ?string
    {
        return is_string($value) ? Str::limit(Str::squish(HtmlToText::convert($value)), 250, '…') : null;
    }

    /**
     * @param  array<mixed>  $job
     */
    private function url(array $job): string
    {
        $link = is_string($job['url'] ?? null) ? JobLink::parse($job['url']) : null;

        if ($link !== null && preg_match('/(^|\.)itjobs\.pt$/', $link->host())) {
            return $link->url();
        }

        $slug = is_string($job['slug'] ?? null) ? Str::slug($job['slug']) : '';

        return rtrim("https://www.itjobs.pt/oferta/{$job['id']}/{$slug}", '/');
    }

    /**
     * @param  array<mixed>  $job
     * @return array{location: string|null, country: string|null}
     */
    private function place(array $job): array
    {
        $places = $this->named($job['locations'] ?? null);
        $country = $job['country'] ?? null;

        return [
            // A bar, because FitRules reads what it separates as different places.
            'location' => $places === [] ? null : Str::limit(implode(' / ', $places), 250, '…'),
            'country' => match (true) {
                is_string($country) && preg_match('/^[a-z]{2}$/i', $country) === 1 => strtoupper($country),
                // Every other place is a district or an island of Portugal.
                $places !== [] && ! isset($places[self::INTERNATIONAL]) => 'PT',
                default => null,
            },
        ];
    }

    /**
     * The kind of contract when it says more than the hours do.
     *
     * @param  array<mixed>  $job
     */
    private function contractType(array $job): ?ContractType
    {
        $contracts = array_map(fn (int|string $id) => match ((int) $id) {
            1 => ContractType::Temporary,
            3, 5 => ContractType::Internship,
            4 => ContractType::Contractor,
            default => null,
        }, array_keys($this->named($job['contracts'] ?? null)));

        // With a choice of contracts none of them describes the job.
        if (count(array_unique($contracts, SORT_REGULAR)) === 1 && $contracts[0] !== null) {
            return $contracts[0];
        }

        $hours = $this->named($job['types'] ?? null);

        return match (true) {
            isset($hours['1']) => ContractType::FullTime,
            isset($hours['2']) => ContractType::PartTime,
            default => null,
        };
    }

    /**
     * @param  array<mixed>  $job
     * @return array{salary_min?: float|null, salary_max?: float|null, salary_currency?: string, salary_period?: string}
     */
    private function salary(array $job): array
    {
        $amount = fn (mixed $value) => is_numeric($value) && $value > 0 && $value < 1e9 ? round((float) $value, 2) : null;
        $min = $amount($job['salaryMin'] ?? null);
        $max = $amount($job['salaryMax'] ?? null);

        if (($min ?? $max) === null || ($min !== null && $max !== null && $min > $max)) {
            return [];
        }

        return [
            'salary_min' => $min,
            'salary_max' => $max,
            'salary_currency' => 'EUR',
            'salary_period' => SalaryPeriod::Year->value,
        ];
    }

    /**
     * Their times have no timezone. They are taken as times in Lisbon.
     */
    private function instant(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^20\d\d-\d\d-\d\d/', $value)) {
            return null;
        }

        try {
            return Date::parse($value, 'Europe/Lisbon')->utc()->toIso8601ZuluString();
        } catch (Exception) {
            return null;
        }
    }

    /**
     * A list of `{id, name}` as names by ID.
     *
     * @return array<string>
     */
    private function named(mixed $list): array
    {
        $names = [];

        foreach (is_array($list) ? $list : [] as $item) {
            $name = is_array($item) && is_numeric($item['id'] ?? null) ? $this->line($item['name'] ?? null) : null;

            if ($name !== null && $name !== '') {
                $names[(string) $item['id']] = $name;
            }
        }

        return $names;
    }

    /** In seconds or as a date. */
    private function retryAfter(Response $response): ?int
    {
        $value = $response->header('Retry-After');

        if (ctype_digit($value)) {
            return (int) min((float) $value, 86400);
        }

        $time = $value === '' ? false : strtotime($value);

        return $time === false ? null : max(0, min($time - now()->getTimestamp(), 86400));
    }

    private function key(): string
    {
        return trim((string) config('services.itjobs.key'));
    }
}
