<?php

namespace App\Http\Controllers;

use App\Actions\SubmitOnLinkedIn;
use App\Exceptions\ApplicationRefused;
use App\Http\Requests\LinkedInAnswersRequest;
use App\Models\Application;
use App\Models\HelperTask;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Sending an approved application through LinkedIn, from its page.
 */
class LinkedInSubmissionController extends Controller
{
    public function __construct(private SubmitOnLinkedIn $submissions) {}

    public function store(Application $application): RedirectResponse
    {
        return $this->attempt($application, fn () => $this->submissions->start($application));
    }

    public function answer(LinkedInAnswersRequest $request, Application $application): RedirectResponse
    {
        return $this->attempt($application, fn () => $this->submissions->answer($application, $request->string('visit')->value(), $request->answers()));
    }

    public function confirm(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('update', $application);
        $data = $request->validate(['form_hash' => ['required', 'string', 'size:64']]);

        return $this->attempt($application, fn () => $this->submissions->confirm($application, $data['form_hash']));
    }

    public function destroy(Application $application): RedirectResponse
    {
        return $this->attempt($application, fn () => $this->submissions->cancel($application));
    }

    /**
     * @param  Closure(): void  $change
     */
    private function attempt(Application $application, Closure $change): RedirectResponse
    {
        Gate::authorize('update', $application);
        Gate::authorize('create', HelperTask::class);

        try {
            $change();
        } catch (ApplicationRefused $refused) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __("applications.refused.{$refused->reason}")]);
        }

        return to_route('applications.show', $application);
    }
}
