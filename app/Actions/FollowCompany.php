<?php

namespace App\Actions;

use App\Enums\JobFeedProblem;
use App\JobFeeds\JobFeedRead;
use App\Models\FollowedCompany;
use App\Models\JobFeed;
use App\Support\CompanyLink;
use Illuminate\Support\Facades\Cache;

/**
 * The only place that makes the current person follow a company. The company
 * has one feed, whoever follows it, and the schedule imports it.
 *
 * @phpstan-type Company array{name: string, total: int, wanted: int}
 */
class FollowCompany
{
    /** Each one is read several times a day. */
    public const int MAX = 100;

    private const int MINUTES_KEPT = 10;

    /**
     * What the page has now: every open job, and those that would be imported.
     *
     * @return Company|JobFeedProblem
     */
    public function look(CompanyLink $link): array|JobFeedProblem
    {
        $key = 'company-page:'.hash('sha256', "{$link->source->value}:{$link->key()}");
        $kept = Cache::get($key);

        if (is_array($kept) && is_string($kept['name'] ?? null) && is_int($kept['total'] ?? null) && is_int($kept['wanted'] ?? null)) {
            return ['name' => $kept['name'], 'total' => $kept['total'], 'wanted' => $kept['wanted']];
        }

        $page = JobFeed::companyPage($link->source, $link->board);
        $name = $page->name();
        $read = $name instanceof JobFeedRead ? $name : $page->read();

        if ($name instanceof JobFeedRead || $read->problem !== null) {
            return $read->problem ?? JobFeedProblem::Unexpected;
        }

        $company = ['name' => $name, 'total' => $read->found ?? count($read->jobs), 'wanted' => count($read->jobs)];
        // So following it right after does not read everything again.
        Cache::put($key, $company, now()->addMinutes(self::MINUTES_KEPT));

        return $company;
    }

    /**
     * Following again changes nothing: `wasRecentlyCreated` tells.
     */
    public function handle(CompanyLink $link): FollowedCompany|JobFeedProblem
    {
        $company = $this->look($link);

        if ($company instanceof JobFeedProblem) {
            return $company;
        }

        return FollowedCompany::query()->createOrFirst(['job_feed_id' => JobFeed::ofCompany($link, $company['name'])->id]);
    }
}
