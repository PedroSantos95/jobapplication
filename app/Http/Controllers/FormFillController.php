<?php

namespace App\Http\Controllers;

use App\Actions\FillApplicationForm;
use App\Exceptions\ApplicationRefused;
use App\Models\Application;
use App\Models\HelperTask;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Filling in the form of a company with the helper, from the page of the
 * application.
 */
class FormFillController extends Controller
{
    public function __construct(private FillApplicationForm $forms) {}

    public function store(Application $application): RedirectResponse
    {
        return $this->attempt($application, fn () => $this->forms->start($application));
    }

    public function destroy(Application $application): RedirectResponse
    {
        return $this->attempt($application, fn () => $this->forms->cancel($application));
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
