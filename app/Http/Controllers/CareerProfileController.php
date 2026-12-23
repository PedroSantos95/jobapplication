<?php

namespace App\Http\Controllers;

use App\Models\CareerFact;
use App\Models\CareerImport;
use App\Models\CareerProfile;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CareerProfileController extends Controller
{
    public function show(): Response
    {
        $profile = CareerProfile::current();
        Gate::authorize('view', $profile);

        return Inertia::render('career-profile/Show', [
            'facts' => $profile->facts()->get()->map(fn (CareerFact $fact) => $fact->forPage()),
            'missing' => $profile->missing(),
            'importing' => CareerImport::query()->exists(),
        ]);
    }
}
