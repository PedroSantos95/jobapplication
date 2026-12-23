<?php

namespace App\Http\Controllers;

use App\Actions\RequestFitAssessments;
use App\Enums\AiProvider;
use App\Exceptions\ApplicationNotReady;
use App\Models\FitAssessment;
use App\Models\JobPosting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class FitAssessmentController extends Controller
{
    public function store(Request $request, RequestFitAssessments $assessments): RedirectResponse
    {
        Gate::authorize('create', FitAssessment::class);
        $data = $request->validate(
            [
                'jobs' => ['required', 'list', 'max:'.RequestFitAssessments::MAX_JOBS],
                'jobs.*' => ['integer', 'distinct'],
                'ai' => ['nullable', Rule::enum(AiProvider::class)],
            ],
            ['jobs.max' => __('jobs.fit.too_many', ['max' => RequestFitAssessments::MAX_JOBS])],
            ['ai' => __('ai.field')],
        );
        $jobs = JobPosting::query()->whereKey($data['jobs'])->orderBy('id')->get();
        abort_if($jobs->count() !== count($data['jobs']), 404);

        try {
            $asked = $assessments->handle($jobs, $request->enum('ai', AiProvider::class));
            Inertia::flash('toast', $asked === 0
                ? ['type' => 'info', 'message' => __('jobs.fit.already_asked')]
                : ['type' => 'success', 'message' => $asked === 1 ? __('jobs.fit.asked_one') : __('jobs.fit.asked', ['count' => $asked])]);
        } catch (ApplicationNotReady) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('jobs.fit.not_ready')]);
        }

        return back();
    }
}
