<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Support\FollowUps;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Início, the home screen.
 */
class DashboardController extends Controller
{
    public function __invoke(FollowUps $followUps): Response
    {
        Gate::authorize('viewAny', Application::class);

        return Inertia::render('Dashboard', [
            'has_applications' => Application::query()->exists(),
            'follow_ups' => $followUps->due(),
            'follow_up_days' => $followUps->days(),
        ]);
    }
}
