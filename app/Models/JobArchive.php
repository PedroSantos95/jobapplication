<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;

/**
 * That a person put a job aside. Bringing it back deletes this.
 *
 * @property int $id
 * @property int $job_posting_id
 * @property CarbonImmutable $archived_at
 */
#[Fillable(['job_posting_id', 'archived_at'])]
class JobArchive extends UserOwnedModel
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }
}
