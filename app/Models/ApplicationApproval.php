<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The person's yes to one version of an application, given by its user. Having
 * a record is not enough to send: ask ApplicationApprovals::approvedDraft().
 *
 * @property int $id
 * @property int $application_id
 * @property int $application_draft_id
 * @property string $content_hash ApplicationDraft::contentHash() at the time
 * @property CarbonImmutable $approved_at
 */
#[Fillable(['application_id', 'application_draft_id', 'content_hash', 'approved_at'])]
class ApplicationApproval extends UserOwnedModel
{
    public $timestamps = false;

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }
}
