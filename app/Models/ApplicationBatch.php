<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Applications that were asked for together. It only groups them: each has its
 * own task, versions and approval. Created only by PrepareBatch.
 *
 * @property int $id
 * @property string $request_key
 * @property CarbonImmutable $created_at
 */
#[Fillable(['request_key'])]
class ApplicationBatch extends UserOwnedModel
{
    /**
     * @return HasMany<ApplicationBatchItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ApplicationBatchItem::class)->orderBy('id');
    }
}
