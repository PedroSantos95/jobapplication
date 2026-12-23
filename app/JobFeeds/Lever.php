<?php

namespace App\JobFeeds;

use App\Enums\ContractType;
use App\Enums\JobFeedProblem;
use App\Enums\SalaryPeriod;
use App\Enums\WorkMode;
use App\Support\CompanyLink;
use App\Support\JobPlaces;
use Illuminate\Support\Sleep;

/**
 * @see https://github.com/lever/postings-api
 */
class Lever extends CompanyPage
{
    private const int PAGE_SIZE = 100;

    private const int MAX_PAGES = 50;

    /** The whole read, well within the lock of ImportJobFeed. */
    private const int MAX_SECONDS = 300;

    public function address(): string
    {
        return "https://jobs.{$this->region()}lever.co/{$this->encoded()}";
    }

    /**
     * They do not say how many there are, so each page starts with the last
     * job of the one before. When it is another one, the list has moved.
     */
    public function read(): JobFeedRead
    {
        $jobs = [];
        $seen = [];
        $last = null;
        $deadline = now()->addSeconds(self::MAX_SECONDS);

        for ($page = 1; $page <= self::MAX_PAGES && now()->lessThan($deadline); $page++) {
            if ($page > 1) {
                Sleep::for(1)->second();
            }

            $answer = $this->get("https://api.{$this->region()}lever.co/v0/postings/{$this->encoded()}", [
                'mode' => 'json', 'skip' => max(0, count($seen) - 1), 'limit' => self::PAGE_SIZE,
            ]);

            if ($answer instanceof JobFeedRead) {
                // It was there a moment ago.
                $problem = $page > 1 && $answer->problem === JobFeedProblem::NotFound ? JobFeedProblem::Changed : $answer->problem;

                return new JobFeedRead($jobs, $problem, $answer->retryAfter);
            }

            if (! array_is_list($answer)) {
                return new JobFeedRead($jobs, JobFeedProblem::Unreadable);
            }

            $before = count($seen);

            foreach ($answer as $index => $job) {
                $id = is_array($job) ? $job['id'] ?? null : null;

                if (! is_string($id) || $id === '' || strlen($id) > 255) {
                    return new JobFeedRead($jobs, JobFeedProblem::Unreadable);
                }

                if ($last !== null && ($index === 0) !== ($id === $last) || isset($seen[$id]) && $index > 0) {
                    return new JobFeedRead($jobs, JobFeedProblem::Changed);
                }

                $seen[$id] = true;
                $places = $this->places($job);

                if ($places->isWanted()) {
                    $jobs[$id] ??= $this->job($id, $job, $places);
                }
            }

            if ($last !== null && $answer === []) {
                return new JobFeedRead($jobs, JobFeedProblem::Changed);
            }

            if (count($seen) === $before) {
                return new JobFeedRead($jobs, found: count($seen));
            }

            $last = (string) array_key_last($seen);
        }

        return new JobFeedRead($jobs, JobFeedProblem::Unreachable);
    }

    private function region(): string
    {
        return str_starts_with($this->board, CompanyLink::EU) ? 'eu.' : '';
    }

    /**
     * @param  array<mixed>  $job
     */
    private function places(array $job): JobPlaces
    {
        $main = $this->line($job['categories']['location'] ?? null) ?? '';
        $country = is_string($job['country'] ?? null) ? $job['country'] : null;
        $places = [[$main, $country]];

        foreach (is_array($job['categories']['allLocations'] ?? null) ? $job['categories']['allLocations'] : [] as $other) {
            $other = $this->line($other);

            if ($other !== null && $other !== $main) {
                $places[] = [$other, null];
            }
        }

        return JobPlaces::read($places, match ($job['workplaceType'] ?? null) {
            'remote' => WorkMode::Remote,
            'hybrid' => WorkMode::Hybrid,
            'on-site', 'onsite' => WorkMode::OnSite,
            default => null,
        });
    }

    /**
     * @param  array<mixed>  $job
     * @return array<string, mixed>
     */
    private function job(string $id, array $job, JobPlaces $places): array
    {
        $text = fn (mixed $value) => is_string($value) ? $value : '';
        $html = '<div>'.($text($job['description'] ?? null) ?: nl2br(e($text($job['descriptionPlain'] ?? null)))).'</div>';

        foreach (is_array($job['lists'] ?? null) ? $job['lists'] : [] as $list) {
            $html .= '<h3>'.e($text($list['text'] ?? null)).'</h3><ul>'.$text($list['content'] ?? null).'</ul>';
        }

        $html .= '<div>'.$text($job['additional'] ?? null).'</div><div>'.$text($job['salaryDescription'] ?? null).'</div>';

        $salary = is_array($job['salaryRange'] ?? null) ? $job['salaryRange'] : [];
        // Such as "per-year-salary". The documentation does not list them.
        preg_match('/\b(year|month|week|day|hour)\b/', $text($salary['interval'] ?? null), $period);
        // Not in the documentation. In milliseconds.
        $created = $job['createdAt'] ?? null;

        return [
            ...$this->fields($job['text'] ?? null, $job['hostedUrl'] ?? null, "{$this->address()}/{$id}", $html, $places),
            'contract_type' => $this->contractType($text($job['categories']['commitment'] ?? null))?->value,
            ...$this->salaryRange($salary['min'] ?? null, $salary['max'] ?? null, $salary['currency'] ?? null, SalaryPeriod::tryFrom($period[1] ?? '')),
            'published_at' => is_int($created) && $created > 946684800000 && $created < 4102444800000 ? $this->instant(gmdate('Y-m-d\TH:i:s\Z', intdiv($created, 1000))) : null,
        ];
    }

    /** Each company writes its own. */
    private function contractType(string $commitment): ?ContractType
    {
        return match (1) {
            preg_match('/\bintern(ship)?\b|est[aá]gio/iu', $commitment) => ContractType::Internship,
            preg_match('/\btemp(orary)?\b|tempor[aá]rio/iu', $commitment) => ContractType::Temporary,
            preg_match('/\b(contract(or)?|freelance)\b/i', $commitment) => ContractType::Contractor,
            preg_match('/\bpart[ -]?time\b/i', $commitment) => ContractType::PartTime,
            preg_match('/\bfull[ -]?time\b/i', $commitment) => ContractType::FullTime,
            default => null,
        };
    }
}
