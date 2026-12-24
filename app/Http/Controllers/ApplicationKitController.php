<?php

namespace App\Http\Controllers;

use App\Actions\ApplicationApprovals;
use App\Actions\FillApplicationForm;
use App\Actions\SaveJobPosting;
use App\Enums\ApplicationState;
use App\Enums\SentVia;
use App\Exceptions\ApplicationRefused;
use App\Models\Application;
use App\Models\SavedAnswer;
use App\Support\FormFacts;
use App\Support\JobLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Everything the person needs to fill in the form of a job by themselves. It
 * works without the helper.
 */
class ApplicationKitController extends Controller
{
    public function show(Request $request, Application $application, ApplicationApprovals $approvals): Response|RedirectResponse
    {
        Gate::authorize('view', $application);
        $draft = $application->state === ApplicationState::Approved ? $approvals->approvedDraft($application) : null;

        if ($draft === null) {
            return to_route('applications.show', $application);
        }

        $link = $application->formLink();

        return Inertia::render('applications/Kit', [
            'application' => [
                ...$application->only(['id', 'job_title', 'job_company']),
                'form_url' => $link?->url(),
                'last_change' => $application->lastChangeId(),
            ],
            // The form was opened, so ask whether it was sent.
            'opened' => $link !== null && $request->boolean('opened'),
            'sent_via' => $link?->isLinkedIn() ? SentVia::LinkedIn : SentVia::Website,
            'version' => $draft->version,
            'letter' => $draft->messageText('letter'),
            'facts' => FormFacts::of($draft),
            'answers' => SavedAnswer::listed(),
        ]);
    }

    /**
     * Where the person applies, when the advert does not say it or is wrong.
     * It changes only this application, because the job may be shared.
     */
    public function updateLink(Request $request, Application $application, FillApplicationForm $forms): RedirectResponse
    {
        Gate::authorize('update', $application);
        $data = $request->validate(
            ['url' => ['required', ...SaveJobPosting::rules()['url']]],
            attributes: ['url' => __('jobs.field.url')],
        );

        try {
            DB::transaction(function () use ($application, $forms, $data): void {
                $application->lockForChange()->update(['form_url' => JobLink::parse($data['url'])?->url()]);
                // The helper would open the other one.
                $forms->cancel($application);
            });
        } catch (ApplicationRefused $refused) {
            throw ValidationException::withMessages(['url' => __("applications.refused.{$refused->reason}")]);
        }

        return to_route('applications.kit', $application);
    }
}
