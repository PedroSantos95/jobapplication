<?php

namespace App\Models;

use App\Enums\EmailOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt to send an application from the person's Gmail. Written only by
 * SendApplicationEmail, before anything goes to Google. The subject and the
 * text are those of the version.
 *
 * @property int $id
 * @property int $application_id
 * @property int $application_draft_id
 * @property string $recipient
 * @property list<array{document: string, name: string}> $files
 * @property EmailOutcome $outcome
 * @property string|null $gmail_message_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at When the outcome was known.
 * @property-read ApplicationDraft $draft
 */
#[Fillable([
    'application_id', 'application_draft_id', 'recipient', 'files', 'outcome', 'gmail_message_id', 'started_at', 'finished_at',
])]
class ApplicationEmail extends UserOwnedModel
{
    public $timestamps = false;

    /**
     * @return BelongsTo<ApplicationDraft, $this>
     */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(ApplicationDraft::class, 'application_draft_id');
    }

    /**
     * Whether only the person can tell if it was sent. An attempt that was
     * interrupted never got an outcome.
     */
    public function needsCheck(): bool
    {
        return $this->outcome === EmailOutcome::Unknown
            || ($this->outcome === EmailOutcome::Sending
                && $this->started_at->lessThan(now()->subSeconds(config()->integer('gmail.unknown_after'))));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'files' => 'array',
            'outcome' => EmailOutcome::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
