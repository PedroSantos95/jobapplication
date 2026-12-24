<?php

namespace App\Models;

use App\Enums\ApplicationEventKind;
use App\Enums\ApplicationState;
use App\Enums\DraftLanguage;
use App\Enums\HelperTaskState;
use App\Exceptions\ApplicationRefused;
use App\Support\JobLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Applying to one job. It keeps its own copy of the advert, so what happens
 * to the job later does not change it. Created only by PrepareApplication.
 *
 * @property int $id
 * @property int|null $job_posting_id
 * @property string|null $helper_task_id The last request to the AI.
 * @property ApplicationState $state Written only by ApplicationStatus.
 * @property DraftLanguage $language The one asked for last.
 * @property string $job_title
 * @property string $job_company
 * @property string|null $job_url
 * @property string $job_description Untrusted plain text, as in JobPosting.
 * @property string|null $form_url Where to apply, when the person gave another link. Read it with formLink().
 * @property CarbonImmutable $created_at
 * @property-read HelperTask|null $helperTask
 * @property-read JobPosting|null $jobPosting
 * @property-read LinkedInSubmission|null $linkedInSubmission
 * @property-read FormFill|null $formFill
 * @property-read ApplicationApproval|null $approval Changed and checked only by ApplicationApprovals.
 */
#[Fillable([
    'job_posting_id', 'helper_task_id', 'language', 'job_title', 'job_company', 'job_url', 'job_description', 'form_url',
])]
class Application extends UserOwnedModel
{
    protected $attributes = ['state' => ApplicationState::Draft->value];

    /**
     * Those that reached the company, also when the person gave up later.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function applied(Builder $query): void
    {
        $sent = [ApplicationState::Sent, ApplicationState::Replied, ApplicationState::Interview, ApplicationState::Offer, ApplicationState::Rejected];

        $query->where(fn (Builder $query) => $query
            ->whereIn('state', $sent)
            ->orWhere(fn (Builder $query) => $query
                ->where('state', ApplicationState::Withdrawn)
                ->whereHas('events', fn (Builder $events) => $events->where('to_state', ApplicationState::Withdrawn)->whereIn('from_state', $sent))));
    }

    /**
     * @return HasMany<ApplicationDraft, $this>
     */
    public function drafts(): HasMany
    {
        return $this->hasMany(ApplicationDraft::class)->orderByDesc('version');
    }

    /**
     * @return HasOne<ApplicationApproval, $this>
     */
    public function approval(): HasOne
    {
        return $this->hasOne(ApplicationApproval::class);
    }

    /**
     * @return BelongsTo<JobPosting, $this>
     */
    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class);
    }

    /**
     * @return HasOne<LinkedInSubmission, $this>
     */
    public function linkedInSubmission(): HasOne
    {
        return $this->hasOne(LinkedInSubmission::class);
    }

    /**
     * @return HasOne<FormFill, $this>
     */
    public function formFill(): HasOne
    {
        return $this->hasOne(FormFill::class);
    }

    /**
     * The whole history, with what was corrected and the notes.
     *
     * @return HasMany<ApplicationEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ApplicationEvent::class)->orderBy('id');
    }

    /**
     * What the person decided about reminders. Read the open ones from FollowUps.
     *
     * @return HasMany<ApplicationReminder, $this>
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(ApplicationReminder::class);
    }

    /**
     * What really happened, oldest first: a correction takes the place of the
     * event it corrects, and what was undone is left out. Statistics and
     * reminders start here.
     *
     * @return list<ApplicationEvent>
     */
    public function standingEvents(): array
    {
        $standing = [];

        // Only the last one that stands can be corrected or undone.
        foreach ($this->events as $event) {
            if (in_array($event->kind, [ApplicationEventKind::Correction, ApplicationEventKind::Undo], true)) {
                array_pop($standing);
            }

            if (in_array($event->kind, [ApplicationEventKind::Change, ApplicationEventKind::Correction], true)) {
                $standing[] = $event;
            }
        }

        return $standing;
    }

    /**
     * The newest event that is not just a note. It tells whether something
     * changed since a page was opened.
     */
    public function lastChangeId(): ?int
    {
        return $this->events->last(fn (ApplicationEvent $event) => $event->kind !== ApplicationEventKind::Note)?->id;
    }

    /**
     * @return BelongsTo<HelperTask, $this>
     */
    public function helperTask(): BelongsTo
    {
        return $this->belongsTo(HelperTask::class);
    }

    /**
     * The page to apply on: the one the person gave, or the one of the advert.
     * Null when there is none that is safe to open.
     */
    public function formLink(): ?JobLink
    {
        $url = $this->form_url ?? $this->job_url;

        return $url === null ? null : JobLink::parse($url);
    }

    /**
     * Whether the AI has a request for this application to answer.
     */
    public function isBeingWritten(): bool
    {
        return in_array($this->helperTask?->state, [HelperTaskState::Queued, HelperTaskState::Running], true);
    }

    /**
     * Read it again inside a transaction, before changing its texts or its
     * approval. Refused once it was sent or given up.
     *
     * @throws ApplicationRefused
     */
    public function lockForChange(): self
    {
        $application = self::query()->lockForUpdate()->findOrFail($this->id);

        return match (true) {
            $application->state->isEditable() => $application,
            $application->state === ApplicationState::Withdrawn => throw ApplicationRefused::withdrawn(),
            $application->state === ApplicationState::Sending => throw ApplicationRefused::sending(),
            default => throw ApplicationRefused::sent(),
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => ApplicationState::class,
            'language' => DraftLanguage::class,
        ];
    }
}
