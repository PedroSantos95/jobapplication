<?php

namespace App\Http\Controllers;

use App\Actions\ApplicationApprovals;
use App\Actions\PrepareApplication;
use App\Actions\ReviewBatch;
use App\Actions\SaveApplicationDraft;
use App\Actions\SendApplicationEmail;
use App\Actions\SubmitOnLinkedIn;
use App\Actions\TrackApplication;
use App\Enums\AiProvider;
use App\Enums\ApplicationState;
use App\Enums\BatchItemState;
use App\Enums\DraftLanguage;
use App\Exceptions\ApplicationNotReady;
use App\Exceptions\ApplicationRefused;
use App\HelperTasks\HelperTaskQueue;
use App\Http\Requests\ApplicationEditRequest;
use App\Models\Application;
use App\Models\ApplicationBatch;
use App\Models\ApplicationBatchItem;
use App\Models\ApplicationDraft;
use App\Models\ApplicationEmail;
use App\Models\ApplicationEvent;
use App\Models\JobPosting;
use App\Support\AiChoice;
use App\Support\DraftChecks;
use App\Support\EmailMessage;
use App\Support\GmailApi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ApplicationController extends Controller
{
    /** How many of the last batches to look at. */
    private const int BATCHES = 20;

    public function __construct(
        private PrepareApplication $applications,
        private TrackApplication $tracking,
        private ReviewBatch $review,
    ) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Application::class);

        return Inertia::render('applications/Index', [
            'applications' => Application::query()
                ->select(['id', 'user_id', 'job_title', 'job_company', 'state', 'created_at'])
                ->with('events')
                ->latest()
                ->latest('id')
                ->get()
                ->map(fn (Application $application) => [
                    ...$application->only(['id', 'job_title', 'job_company', 'state', 'created_at']),
                    ...$this->tracking($application),
                ]),
            'batches' => $this->unfinishedBatches(),
        ]);
    }

    public function show(Request $request, Application $application, HelperTaskQueue $queue, ApplicationApprovals $approvals, SendApplicationEmail $emails, SubmitOnLinkedIn $linkedIn, AiChoice $ai): Response
    {
        Gate::authorize('view', $application);

        // So the request does not look like it is going after its helper is gone.
        $queue->releaseExpired();

        $drafts = $application->drafts()->select(['id', 'application_id', 'user_id', 'version', 'language', 'edited_from', 'request', 'created_at'])->get();
        $wanted = $request->query('version');
        $shown = $wanted === null ? $drafts->first() : $drafts->firstWhere('version', (int) $wanted) ?? abort(404);
        $draft = $shown === null ? null : ApplicationDraft::query()->findOrFail($shown->id);
        $draft?->setRelation('application', $application);
        $approved = $approvals->approvedDraft($application);
        $task = $application->helperTask;
        $batch = $this->batch($request, $application);

        return Inertia::render('applications/Show', [
            'application' => [
                ...$application->only([
                    'id', 'job_posting_id', 'language', 'job_title', 'job_company', 'job_url', 'job_description', 'created_at',
                ]),
                // An approval that no longer fits the content does not count.
                'state' => $application->state === ApplicationState::Approved && $approved === null
                    ? ApplicationState::InReview
                    : $application->state,
                'editable' => $application->state->isEditable(),
                'form_url' => $application->formLink()?->url(),
                ...$this->tracking($application),
            ],
            // Only while going through a batch.
            'review' => $batch === null ? null : ['batch' => $batch->id, 'remaining' => $this->review->remaining($batch)],
            'history' => $this->history($application),
            'approval' => $approved === null ? null : [
                'version' => $approved->version,
                'approved_at' => $application->approval?->approved_at,
                'approved_by' => $application->approval?->user->name,
            ],
            'can_email' => GmailApi::isConfigured() && $application->state->isEditable(),
            'email' => $this->email($emails->latest($application)),
            'task' => $task === null ? null : [...$task->only(['id', 'state', 'error_code']), ...$ai->forTask($task)],
            'versions' => $drafts->map(fn (ApplicationDraft $draft) => $draft->only(['version', 'language', 'edited_from', 'request', 'created_at'])),
            'draft' => $draft === null ? null : [
                'version' => $draft->version,
                'content' => $draft->content,
                'facts' => $draft->facts,
                'checks' => DraftChecks::of($draft),
            ],
            'readiness' => $this->applications->readiness(),
            'ai' => $ai->forPage(),
            'linkedin' => $linkedIn->describe($application),
            // Null unless a form is being sent. When nobody is doing it any more, only the person can find out.
            'form_sending' => $application->linkedInSubmission?->isUnsettled() !== true ? null
                : ($application->linkedInSubmission->isWorking() ? 'now' : 'unknown'),
            'submitted_form' => $this->submittedForm($application),
        ]);
    }

    public function store(Request $request, JobPosting $job): RedirectResponse
    {
        Gate::authorize('view', $job);
        Gate::authorize('create', Application::class);
        $language = $this->language($request);

        try {
            return to_route('applications.show', $this->applications->handle($job, $language, $this->ai($request)));
        } catch (ApplicationNotReady) {
            $this->toast('error', __('applications.not_ready'));

            return to_route('jobs.show', $job);
        }
    }

    public function again(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('update', $application);
        $language = $this->language($request);
        $data = $request->validate(
            ['request' => ['nullable', 'string', 'max:300']],
            attributes: ['request' => __('applications.field.request')],
        );
        $wanted = Str::squish($data['request'] ?? '');

        try {
            if (! $this->applications->again($application, $language, $wanted === '' ? null : $wanted, $this->ai($request))) {
                $this->toast('info', __('applications.already_asked'));
            }
        } catch (ApplicationNotReady) {
            $this->toast('error', __('applications.not_ready'));
        } catch (ApplicationRefused $refused) {
            $this->toast('error', __("applications.refused.{$refused->reason}"));
        }

        // Without the version in the address, so the new one shows up.
        return $this->page($application, $this->batch($request, $application));
    }

    public function edit(ApplicationEditRequest $request, Application $application, SaveApplicationDraft $drafts): RedirectResponse
    {
        $changes = $request->validated();
        $batch = $this->batch($request, $application);

        try {
            $draft = $drafts->edit($application, (int) $changes['version'], (int) $changes['latest'], Arr::only($changes, ['cv', 'letter', 'email']));
        } catch (ApplicationRefused $refused) {
            // As an error of the form, so what was typed stays on the screen.
            throw ValidationException::withMessages(['version' => __("applications.refused.{$refused->reason}")]);
        }

        $next = $batch === null ? $application : $this->review->edited($batch, $application);
        $this->toast('success', $next->is($application)
            ? __('applications.saved', ['version' => $draft->version])
            : __('batches.edited', ['version' => $draft->version, 'title' => $application->job_title]));

        return $this->page($next, $batch);
    }

    /**
     * Make an older version the newest one again.
     */
    public function restore(Request $request, Application $application, SaveApplicationDraft $drafts): RedirectResponse
    {
        Gate::authorize('update', $application);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'latest' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $drafts->edit($application, (int) $data['version'], (int) $data['latest']);
        } catch (ApplicationRefused $refused) {
            $this->toast('error', __("applications.refused.{$refused->reason}"));
        }

        return $this->page($application, $this->batch($request, $application));
    }

    public function approve(Request $request, Application $application, ApplicationApprovals $approvals): RedirectResponse
    {
        Gate::authorize('update', $application);
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $batch = $this->batch($request, $application);

        try {
            $approvals->approve($application, (int) $data['version']);
        } catch (ApplicationRefused $refused) {
            $this->toast('error', __("applications.refused.{$refused->reason}"));

            return $this->page($application, $batch);
        }

        if ($batch === null) {
            return $this->page($application);
        }

        $this->toast('success', __('batches.approved', ['title' => $application->job_title]));
        $next = $this->review->next($batch);

        return $next === null ? to_route('batches.show', $batch) : $this->page($next, $batch);
    }

    public function reopen(Request $request, Application $application, ApplicationApprovals $approvals): RedirectResponse
    {
        Gate::authorize('update', $application);

        try {
            $approvals->remove($application);
        } catch (ApplicationRefused $refused) {
            $this->toast('error', __("applications.refused.{$refused->reason}"));
        }

        return $this->page($application, $this->batch($request, $application));
    }

    /**
     * The batch the person is going through, when the request names one.
     */
    private function batch(Request $request, Application $application): ?ApplicationBatch
    {
        if (! $request->filled('batch')) {
            return null;
        }

        return ApplicationBatch::query()
            ->whereHas('items', fn (Builder $items) => $items->where('application_id', $application->id)->whereNull('left_out'))
            ->findOrFail($request->integer('batch'));
    }

    private function page(Application $application, ?ApplicationBatch $batch = null): RedirectResponse
    {
        return to_route('applications.show', [$application, ...($batch === null ? [] : ['batch' => $batch->id])]);
    }

    /**
     * The newest batches that still go on or need the person, with how many
     * jobs are in each state.
     *
     * @return list<array<string, mixed>>
     */
    private function unfinishedBatches(): array
    {
        $unfinished = [BatchItemState::Waiting, BatchItemState::Writing, BatchItemState::Stopped, BatchItemState::ToReview];

        $batches = ApplicationBatch::query()
            ->with(['items.application:id,user_id,state,helper_task_id', 'items.application.helperTask:id,user_id,state'])
            ->latest('id')
            ->limit(self::BATCHES)
            ->get()
            ->map(fn (ApplicationBatch $batch) => [
                ...$batch->only(['id', 'created_at']),
                'counts' => $batch->items->countBy(fn (ApplicationBatchItem $item) => $item->state()->value)->all(),
            ])
            ->filter(fn (array $batch) => array_any($unfinished, fn (BatchItemState $state) => isset($batch['counts'][$state->value])))
            ->all();

        return array_values($batches);
    }

    /**
     * What the dialog that changes the state needs.
     *
     * @return array<string, mixed>
     */
    private function tracking(Application $application): array
    {
        $current = collect($application->standingEvents())->last();

        return [
            'since' => $current?->occurred_at,
            'interview_at' => $current?->interview_at,
            'next_states' => $this->tracking->next($application),
            'last_change' => $application->lastChangeId(),
        ];
    }

    /**
     * What went, or may have gone, in the form of a site. It stays after the
     * integration is switched off.
     *
     * @return array<string, mixed>|null
     */
    private function submittedForm(Application $application): ?array
    {
        $submission = $application->linkedInSubmission;

        return $submission?->permitted_at === null ? null : [
            'form' => $submission->form,
            'at' => $submission->submitted_at ?? $submission->permitted_at,
            'version' => ApplicationDraft::query()->whereKey($submission->file->application_draft_id)->value('version'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function history(Application $application): array
    {
        $correction = $this->tracking->correction($application);
        $corrected = $application->events->pluck('corrects_id')->filter();

        return [
            'events' => $application->events->reverse()->values()->map(fn (ApplicationEvent $event) => [
                ...$event->only([
                    'id', 'kind', 'from_state', 'to_state', 'source', 'sent_via', 'interview_at', 'note', 'occurred_at', 'recorded_at',
                ]),
                'corrected' => $corrected->contains($event->id),
            ]),
            'correction' => $correction === null ? null : [
                'event_id' => $correction['event']->id,
                'back_to' => $correction['back_to'],
                'states' => $correction['states'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function email(?ApplicationEmail $email): ?array
    {
        return $email === null ? null : [
            ...$email->only(['recipient', 'files', 'outcome', 'started_at']),
            'version' => $email->draft->version,
            'subject' => EmailMessage::subject($email->draft),
            'needs_check' => $email->needsCheck(),
        ];
    }

    private function language(Request $request): DraftLanguage
    {
        $data = $request->validate(
            ['language' => ['required', Rule::enum(DraftLanguage::class)]],
            attributes: ['language' => __('applications.field.language')],
        );

        return DraftLanguage::from($data['language']);
    }

    /**
     * The AI for this request, or null for the default of the person.
     */
    private function ai(Request $request): ?AiProvider
    {
        $request->validate(
            ['ai' => ['nullable', Rule::enum(AiProvider::class)]],
            attributes: ['ai' => __('ai.field')],
        );

        return $request->enum('ai', AiProvider::class);
    }

    private function toast(string $type, string $message): void
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);
    }
}
