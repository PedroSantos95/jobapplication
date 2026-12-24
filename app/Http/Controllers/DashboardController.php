<?php

namespace App\Http\Controllers;

use App\Actions\PrepareApplication;
use App\Enums\ApplicationState;
use App\Enums\StatsPeriod;
use App\Models\Application;
use App\Support\ApplicationStats;
use App\Support\FollowUps;
use App\Support\JobGroups;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Início, the home screen.
 */
class DashboardController extends Controller
{
    public function __construct(private PrepareApplication $applications, private JobGroups $jobs) {}

    public function __invoke(Request $request, FollowUps $followUps, ApplicationStats $stats): Response
    {
        Gate::authorize('viewAny', Application::class);
        $period = $request->query('period');

        return Inertia::render('Dashboard', [
            'has_applications' => fn () => Application::query()->exists(),
            'follow_ups' => fn () => $followUps->due(),
            'follow_up_days' => fn () => $followUps->days(),
            'next_step' => fn () => $this->nextStep(),
            'stats' => fn () => $stats->summary(is_string($period) ? StatsPeriod::tryFrom($period) ?? StatsPeriod::DEFAULT : StatsPeriod::DEFAULT),
        ]);
    }

    /**
     * What brings the person closer to the first results. Null once something
     * was sent.
     */
    private function nextStep(): ?string
    {
        if (ApplicationStats::hasSent()) {
            return null;
        }

        $states = Application::query()->distinct()->pluck('state');
        $readiness = $this->applications->readiness();

        return match (true) {
            $states->contains(ApplicationState::Approved) => 'send',
            $states->contains(ApplicationState::InReview) => 'review',
            $states->contains(ApplicationState::Draft), $states->contains(ApplicationState::Sending) => 'open',
            $readiness['missing'] !== [] => 'profile',
            $readiness['helper'] === 'none' => 'helper',
            ! $this->jobs->visible()->exists() => 'job',
            default => 'apply',
        };
    }
}
