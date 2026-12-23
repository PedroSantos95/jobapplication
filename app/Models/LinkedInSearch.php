<?php

namespace App\Models;

use App\Enums\ImportOutcome;
use App\Enums\PostedWithin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A search the person saved to run on LinkedIn, with what its last run found.
 * RunLinkedInSearch runs it.
 *
 * @property int $id
 * @property string $keywords
 * @property string|null $location
 * @property bool $remote Only remote jobs.
 * @property PostedWithin|null $posted_within Empty means any time.
 * @property string|null $helper_task_id The last run.
 * @property array<int|string, string> $outcomes An ImportOutcome for each LinkedIn ID of the last run.
 * @property bool $has_more Whether the last run stopped at its maximum.
 * @property Carbon|null $ran_at When the last run was asked for.
 * @property-read HelperTask|null $task
 */
#[Fillable(['keywords', 'location', 'remote', 'posted_within'])]
class LinkedInSearch extends UserOwnedModel
{
    /** @var array<string, mixed> */
    protected $attributes = ['outcomes' => '[]', 'has_more' => false];

    /**
     * @return BelongsTo<HelperTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(HelperTask::class, 'helper_task_id');
    }

    /**
     * @return array<string, int>
     */
    public function counts(): array
    {
        $found = array_count_values($this->outcomes);
        $counts = [];

        foreach (ImportOutcome::cases() as $outcome) {
            $counts[$outcome->value] = $found[$outcome->value] ?? 0;
        }

        return $counts;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'remote' => 'boolean',
            'posted_within' => PostedWithin::class,
            'outcomes' => 'array',
            'has_more' => 'boolean',
            'ran_at' => 'datetime',
        ];
    }
}
