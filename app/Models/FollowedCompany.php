<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * That a person follows a company. Its jobs come from a JobFeed, which is the
 * same for everybody who follows it. Added only by FollowCompany.
 *
 * @property int $id
 * @property int $job_feed_id
 * @property CarbonImmutable $created_at
 * @property-read JobFeed $feed
 */
#[Fillable(['job_feed_id'])]
class FollowedCompany extends UserOwnedModel
{
    /**
     * @return BelongsTo<JobFeed, $this>
     */
    public function feed(): BelongsTo
    {
        return $this->belongsTo(JobFeed::class, 'job_feed_id');
    }
}
