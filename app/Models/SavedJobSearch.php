<?php

namespace App\Models;

use App\Support\JobFilters;
use Illuminate\Database\Eloquent\Attributes\Fillable;

/**
 * Filters of the job list that a person kept with a name.
 *
 * @property int $id
 * @property string $name
 * @property array<string, mixed> $filters As in JobFilters::toQuery().
 * @property int $last_seen_job_id The newest job there was at the last visit.
 */
#[Fillable(['name', 'filters', 'last_seen_job_id'])]
class SavedJobSearch extends UserOwnedModel
{
    public const int MAX = 30;

    public function jobFilters(): JobFilters
    {
        return JobFilters::from($this->filters);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['filters' => 'array'];
    }
}
