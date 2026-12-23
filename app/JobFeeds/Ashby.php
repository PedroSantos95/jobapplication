<?php

namespace App\JobFeeds;

use App\Enums\ContractType;
use App\Enums\JobFeedProblem;
use App\Enums\SalaryPeriod;
use App\Enums\WorkMode;
use App\Support\JobPlaces;

/**
 * @see https://developers.ashbyhq.com/docs/public-job-posting-api
 */
class Ashby extends CompanyPage
{
    public function address(): string
    {
        return 'https://jobs.ashbyhq.com/'.$this->encoded();
    }

    public function read(): JobFeedRead
    {
        $answer = $this->get('https://api.ashbyhq.com/posting-api/job-board/'.$this->encoded(), ['includeCompensation' => 'true']);

        if ($answer instanceof JobFeedRead) {
            return $answer;
        }

        if (! is_array($answer['jobs'] ?? null)) {
            return new JobFeedRead([], JobFeedProblem::Unreadable);
        }

        $jobs = [];
        $found = 0;

        foreach ($answer['jobs'] as $job) {
            $url = is_array($job) ? $job['jobUrl'] ?? null : null;

            // The ID is only in the address.
            if (! is_string($url) || ! preg_match('~/([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})/?(?:[?#]|$)~i', $url, $match)) {
                return new JobFeedRead([], JobFeedProblem::Unreadable);
            }

            // Meant only for people who were given the link.
            if (($job['isListed'] ?? true) === false) {
                continue;
            }

            $found++;
            $places = $this->places($job);

            if ($places->isWanted()) {
                $id = strtolower($match[1]);
                $jobs[$id] = $this->job($id, $job, $places);
            }
        }

        return new JobFeedRead($jobs, found: $found);
    }

    /**
     * @param  array<mixed>  $job
     */
    private function places(array $job): JobPlaces
    {
        $places = [[$this->line($job['location'] ?? null) ?? '', $this->line($job['address']['postalAddress']['addressCountry'] ?? null)]];

        foreach (is_array($job['secondaryLocations'] ?? null) ? $job['secondaryLocations'] : [] as $other) {
            $address = $other['address'] ?? null;
            $places[] = [$this->line($other['location'] ?? null) ?? '', $this->line($address['postalAddress']['addressCountry'] ?? $address['addressCountry'] ?? null)];
        }

        return JobPlaces::read($places, match ($job['workplaceType'] ?? null) {
            'Remote' => WorkMode::Remote,
            'Hybrid' => WorkMode::Hybrid,
            'OnSite' => WorkMode::OnSite,
            // Also true for hybrid jobs, so it only counts alone.
            default => ($job['isRemote'] ?? null) === true ? WorkMode::Remote : null,
        });
    }

    /**
     * @param  array<mixed>  $job
     * @return array<string, mixed>
     */
    private function job(string $id, array $job, JobPlaces $places): array
    {
        $html = $job['descriptionHtml'] ?? null;
        $plain = $job['descriptionPlain'] ?? null;

        return [
            ...$this->fields($job['title'] ?? null, $job['jobUrl'], "{$this->address()}/{$id}", is_string($html) && $html !== '' ? $html : (is_string($plain) ? nl2br(e($plain)) : ''), $places),
            'contract_type' => match ($job['employmentType'] ?? null) {
                'FullTime' => ContractType::FullTime->value,
                'PartTime' => ContractType::PartTime->value,
                'Intern' => ContractType::Internship->value,
                'Contract' => ContractType::Contractor->value,
                'Temporary' => ContractType::Temporary->value,
                default => null,
            },
            ...$this->salary($job['compensation'] ?? null),
            'published_at' => $this->instant($job['publishedAt'] ?? null),
        ];
    }

    /**
     * @return array<string, float|string|null>
     */
    private function salary(mixed $compensation): array
    {
        $parts = is_array($compensation) && is_array($compensation['summaryComponents'] ?? null) ? $compensation['summaryComponents'] : [];
        $salaries = array_values(array_filter($parts, fn (mixed $part) => is_array($part) && ($part['compensationType'] ?? null) === 'Salary'));

        // With several, each is for another place or level.
        if (count($salaries) !== 1) {
            return [];
        }

        $interval = $salaries[0]['interval'] ?? null;
        $period = is_string($interval) && preg_match('/^1 (YEAR|MONTH|WEEK|DAY|HOUR)$/D', $interval, $match) ? SalaryPeriod::from(strtolower($match[1])) : null;

        return $this->salaryRange($salaries[0]['minValue'] ?? null, $salaries[0]['maxValue'] ?? null, $salaries[0]['currencyCode'] ?? null, $period);
    }
}
