<?php

namespace App\JobFeeds;

use App\Enums\JobFeedProblem;

/**
 * What a source had. Without a problem every open job was read, and only then
 * may the ones that are missing be closed.
 */
final readonly class JobFeedRead
{
    /**
     * @param  array<array<string, mixed>>  $jobs  The fields in SaveJobPosting::rules(), by external ID
     * @param  int|null  $retryAfter  Seconds the source asked to wait
     */
    public function __construct(
        public array $jobs,
        public ?JobFeedProblem $problem = null,
        public ?int $retryAfter = null,
    ) {}
}
