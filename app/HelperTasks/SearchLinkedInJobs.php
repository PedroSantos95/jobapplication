<?php

namespace App\HelperTasks;

use App\Actions\RunLinkedInSearch;
use App\Enums\LinkedInUse;
use App\Models\HelperTask;

/**
 * Reads the public job pages of LinkedIn, without the person's session. Each
 * job arrives as a part, so what was found stays when the run is cut short.
 */
class SearchLinkedInJobs extends LinkedInTask
{
    public const string NAME = 'linkedin_search';

    public function name(): string
    {
        return self::NAME;
    }

    public function countsAs(): LinkedInUse
    {
        return LinkedInUse::Search;
    }

    public function applyPart(HelperTask $task, array $part): void
    {
        app(RunLinkedInSearch::class)->saveJob($task, $part);
    }

    public function applyResult(HelperTask $task, array $result): void
    {
        app(RunLinkedInSearch::class)->finish($task, $result['more']);
    }
}
