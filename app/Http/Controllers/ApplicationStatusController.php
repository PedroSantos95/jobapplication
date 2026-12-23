<?php

namespace App\Http\Controllers;

use App\Actions\TrackApplication;
use App\Enums\ApplicationState;
use App\Exceptions\ApplicationRefused;
use App\Http\Requests\ApplicationStatusRequest;
use App\Models\Application;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Changes from the board and from the page of an application. Each one goes
 * back to where it was made.
 */
class ApplicationStatusController extends Controller
{
    public function __construct(private TrackApplication $tracking) {}

    public function store(ApplicationStatusRequest $request, Application $application): RedirectResponse
    {
        return $this->attempt(fn () => $this->tracking->change(
            $application,
            $request->state() ?? ApplicationState::Draft,
            $request->integer('seen'),
            $request->details(),
        ));
    }

    public function correct(ApplicationStatusRequest $request, Application $application): RedirectResponse
    {
        $wrong = $this->tracking->correction($application)['event'] ?? null;

        return $this->attempt(fn () => $this->tracking->correct(
            $application,
            $request->state(),
            $request->integer('seen'),
            $request->details($wrong?->occurred_at),
        ));
    }

    /**
     * The person checked whether the form of a site was really sent. It is not
     * behind the switch of the site, so that no doubt is left when it goes off.
     */
    public function formOutcome(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('update', $application);
        $data = $request->validate(['sent' => ['required', 'boolean']]);

        return $this->attempt(fn () => $this->tracking->settleSending($application, (bool) $data['sent']));
    }

    public function note(Request $request, Application $application): RedirectResponse
    {
        Gate::authorize('update', $application);
        $data = $request->validate(
            ['note' => ['required', 'string', 'max:2000']],
            attributes: ['note' => __('applications.status.field.note')],
        );

        return $this->attempt(fn () => $this->tracking->note($application, $data['note']));
    }

    /**
     * @param  Closure(): void  $change
     */
    private function attempt(Closure $change): RedirectResponse
    {
        try {
            $change();
        } catch (ApplicationRefused $refused) {
            // As an error of the form, so what was typed stays on the screen.
            throw ValidationException::withMessages([
                $refused->reason === 'before_sent' ? 'day' : 'state' => __("applications.refused.{$refused->reason}"),
            ]);
        }

        return back();
    }
}
