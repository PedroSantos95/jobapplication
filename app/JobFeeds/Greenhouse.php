<?php

namespace App\JobFeeds;

use App\Enums\JobFeedProblem;
use App\Support\JobPlaces;

/**
 * @see https://docs.greenhouse.io/job-board.html
 */
class Greenhouse extends CompanyPage
{
    private const string BOARDS = 'https://boards-api.greenhouse.io/v1/boards/';

    public function address(): string
    {
        return 'https://boards.greenhouse.io/'.$this->encoded();
    }

    public function name(): string|JobFeedRead
    {
        $answer = $this->get(self::BOARDS.$this->encoded());

        if ($answer instanceof JobFeedRead) {
            return $answer;
        }

        return $this->line($answer['name'] ?? null) ?: parent::name();
    }

    public function read(): JobFeedRead
    {
        $answer = $this->get(self::BOARDS.$this->encoded().'/jobs', ['content' => 'true']);

        if ($answer instanceof JobFeedRead) {
            return $answer;
        }

        if (! is_array($answer['jobs'] ?? null)) {
            return new JobFeedRead([], JobFeedProblem::Unreadable);
        }

        $jobs = [];
        $seen = [];

        foreach ($answer['jobs'] as $job) {
            if (! is_array($job) || ! is_numeric($job['id'] ?? null)) {
                return new JobFeedRead([], JobFeedProblem::Unreadable);
            }

            $id = (string) $job['id'];
            $seen[$id] = true;
            $places = $this->places($job);

            if ($places->isWanted()) {
                $jobs[$id] = [
                    ...$this->fields($job['title'] ?? null, $job['absolute_url'] ?? null, "{$this->address()}/jobs/{$id}", is_string($job['content'] ?? null) ? $job['content'] : '', $places),
                    'language' => is_string($job['language'] ?? null) && preg_match('/^[a-z]{2}(?=-|$)/D', $job['language'], $match) ? $match[0] : null,
                    // Not in the documentation of the list, which only has the last change.
                    'published_at' => $this->instant($job['first_published'] ?? null),
                ];
            }
        }

        $total = $answer['meta']['total'] ?? null;

        // They say how many there are, so a list that was cut is noticed.
        return new JobFeedRead($jobs, is_numeric($total) && (int) $total !== count($seen) ? JobFeedProblem::Changed : null, found: count($seen));
    }

    /**
     * Whether it is remote is only in the text of the place.
     *
     * @param  array<mixed>  $job
     */
    private function places(array $job): JobPlaces
    {
        $places = JobPlaces::read([[$this->line($job['location']['name'] ?? null) ?? '', null]]);

        if ($places->isWanted() || $places->country !== null) {
            return $places;
        }

        // "Several places" says nothing, but the offices may.
        $offices = [];

        foreach (is_array($job['offices'] ?? null) ? $job['offices'] : [] as $office) {
            $offices[] = [$this->line($office['location'] ?? null) ?: $this->line($office['name'] ?? null) ?? '', null];
        }

        $byOffice = JobPlaces::read($offices);

        return $byOffice->inPortugal ? $byOffice : $places;
    }
}
