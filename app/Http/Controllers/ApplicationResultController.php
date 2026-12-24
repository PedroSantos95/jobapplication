<?php

namespace App\Http\Controllers;

use App\Enums\StatsDimension;
use App\Enums\StatsMeasure;
use App\Enums\StatsPeriod;
use App\Models\Application;
use App\Support\ApplicationStats;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The applications behind one number of the statistics on Início.
 */
class ApplicationResultController extends Controller
{
    public function __invoke(Request $request, ApplicationStats $stats): Response
    {
        Gate::authorize('viewAny', Application::class);

        $dimension = $request->query('by');
        $dimension = is_string($dimension) ? StatsDimension::tryFrom($dimension) : null;
        $validator = Validator::make($request->query(), [
            'period' => ['required', Rule::enum(StatsPeriod::class)],
            'measure' => ['required', Rule::enum(StatsMeasure::class)],
            'by' => ['required_with:group', Rule::enum(StatsDimension::class)],
            'group' => ['required_with:by', Rule::in($dimension?->groups() ?? [])],
            // The chart counts only these two by week.
            'week' => ['date_format:Y-m-d', Rule::prohibitedIf(! in_array($request->query('measure'), ['sent', 'replied'], true))],
        ]);

        // Only a changed address gets here.
        abort_if($validator->fails(), 404);
        $data = $validator->validated();
        $period = StatsPeriod::from($data['period']);
        $measure = StatsMeasure::from($data['measure']);
        $group = $dimension === null ? null : [$dimension, $data['group']];
        $week = $data['week'] ?? null;

        return Inertia::render('applications/Results', [
            'period' => $period,
            'measure' => $measure,
            'by' => $dimension,
            'group' => $data['group'] ?? null,
            'week' => $week,
            'applications' => array_map(fn (array $row) => [
                ...$row['application']->only(['id', 'job_title', 'job_company', 'state']),
                'sent_at' => $row['sent_at'],
                'replied_at' => $row['replied_at'],
            ], $stats->behind($period, $measure, $group, $week)),
        ]);
    }
}
