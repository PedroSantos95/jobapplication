<?php

namespace App\Http\Controllers;

use App\Actions\ApplicationApprovals;
use App\Actions\ApplicationFiles;
use App\Actions\GmailAccess;
use App\Actions\SendApplicationEmail;
use App\Enums\EmailOutcome;
use App\Exceptions\ApplicationRefused;
use App\Exceptions\GmailFailed;
use App\Models\Application;
use App\Models\ApplicationFile;
use App\Support\EmailMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sending an application by email, from the person's Gmail.
 */
class ApplicationEmailController extends Controller
{
    public function __construct(private SendApplicationEmail $emails) {}

    public function show(Application $application, ApplicationApprovals $approvals, ApplicationFiles $files, GmailAccess $access): Response|RedirectResponse
    {
        Gate::authorize('view', $application);
        $draft = $application->state->isEditable() ? $approvals->approvedDraft($application) : null;

        if ($draft === null) {
            return to_route('applications.show', $application);
        }

        return Inertia::render('applications/Email', [
            'application' => $application->only(['id', 'job_title', 'job_company']),
            'version' => $draft->version,
            'subject' => EmailMessage::subject($draft),
            'message' => EmailMessage::text($draft),
            'files' => array_values(array_map(
                fn (ApplicationFile $file) => $file->only(['document', 'name']),
                $files->forApproved($draft),
            )),
            'suggestions' => EmailMessage::addressesIn($application->job_description),
            'gmail' => $access->status(),
            'left_today' => max(0, config()->integer('gmail.daily_limit') - $this->emails->sentToday()),
            'daily_limit' => config()->integer('gmail.daily_limit'),
        ]);
    }

    public function send(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('update', $application);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'recipient' => ['required', 'string', 'max:254', 'email:rfc,filter'],
            'confirmed' => ['accepted'],
        ], [
            'confirmed.accepted' => __('applications.email.confirm_first'),
        ], [
            'recipient' => __('applications.email.recipient'),
        ]);

        try {
            $email = $this->emails->handle($application, (int) $data['version'], $data['recipient']);
        } catch (GmailFailed $failed) {
            // As an error of the form, so what was typed stays on the screen.
            throw ValidationException::withMessages(['send' => __("gmail.error.{$failed->reason}", ['limit' => config('gmail.daily_limit')])]);
        } catch (ApplicationRefused $refused) {
            $this->toast('error', __($refused->reason === 'not_approved'
                ? 'applications.email.not_approved'
                : "applications.refused.{$refused->reason}"));

            return to_route('applications.show', $application);
        }

        if ($email->outcome === EmailOutcome::Sent) {
            $this->toast('success', __('applications.email.sent_toast'));
        }

        return to_route('applications.show', $application);
    }

    public function settle(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('update', $application);
        $request->validate(['sent' => ['required', 'boolean']]);

        try {
            $this->emails->settle($application, $request->boolean('sent'));
        } catch (ApplicationRefused $refused) {
            $this->toast('error', __("applications.refused.{$refused->reason}"));
        }

        return to_route('applications.show', $application);
    }

    private function toast(string $type, string $message): void
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);
    }
}
