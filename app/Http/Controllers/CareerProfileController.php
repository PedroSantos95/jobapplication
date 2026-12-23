<?php

namespace App\Http\Controllers;

use App\Models\CareerFact;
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
            'facts' => $profile->facts()->get()->map(fn (CareerFact $fact) => [
                'id' => $fact->id,
                'kind' => $fact->kind,
                'parent_id' => $fact->parent_id,
                'confirmed' => $fact->confirmed_at !== null,
                'data' => $fact->data,
            ]),
            'missing' => $profile->missing(),
        ]);
    }
}
