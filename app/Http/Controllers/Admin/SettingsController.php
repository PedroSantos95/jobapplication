<?php

namespace App\Http\Controllers\Admin;

use App\Enums\JobSource;
use App\Http\Controllers\Controller;
use App\Models\AppSettingChange;
use App\Models\JobFeed;
use App\Support\LinkedInIntegration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings of the whole installation, for administrators.
 */
class SettingsController extends Controller
{
    public function __construct(private LinkedInIntegration $linkedIn) {}

    public function edit(): Response
    {
        $feed = JobFeed::of(JobSource::ItJobs);

        return Inertia::render('admin/Settings', [
            'linkedIn' => [
                'enabled' => $this->linkedIn->isOn(),
                'last_change' => self::change($this->linkedIn->lastChange()),
            ],
            'itJobs' => [
                'enabled' => $feed->isOn(),
                'last_change' => self::change($feed->lastChange()),
                'configured' => $feed->reader()->isConfigured(),
                'running' => $feed->isRunning(),
                'due' => $feed->isDue(),
                'open_jobs' => $feed->jobs()->whereNull('closed_at')->count(),
                ...$feed->only(['finished_at', 'problem', 'counts', 'next_run_at']),
            ],
        ]);
    }

    public function updateItJobs(Request $request): RedirectResponse
    {
        $request->validate(['enabled' => ['required', 'boolean']]);
        $feed = JobFeed::of(JobSource::ItJobs);
        $on = $request->boolean('enabled');

        if ($on && ! $feed->reader()->isConfigured()) {
            return $this->done('error', 'admin.itjobs_no_key');
        }

        $feed->turn($on, $request->user());

        return $this->done('success', $on ? 'admin.itjobs_turned_on' : 'admin.itjobs_turned_off');
    }

    public function runItJobs(): RedirectResponse
    {
        $feed = JobFeed::of(JobSource::ItJobs);

        if (! $feed->isOn() || ! $feed->reader()->isConfigured()) {
            return $this->done('error', 'admin.itjobs_cannot_run');
        }

        if ($feed->isRunning()) {
            return $this->done('info', 'admin.itjobs_already_running');
        }

        $feed->ask();

        return $this->done('success', 'admin.itjobs_asked');
    }

    public function updateLinkedIn(Request $request): RedirectResponse
    {
        $request->validate(['enabled' => ['required', 'boolean']]);
        $on = $request->boolean('enabled');

        $on ? $this->linkedIn->turnOn($request->user()) : $this->linkedIn->turnOff($request->user());

        return $this->done('success', $on ? 'admin.linkedin_turned_on' : 'admin.linkedin_turned_off');
    }

    /**
     * @return array{enabled: bool, by: string|null, at: mixed}|null
     */
    private static function change(?AppSettingChange $change): ?array
    {
        return $change === null ? null : [
            'enabled' => $change->value === true,
            'by' => $change->author?->name,
            'at' => $change->created_at,
        ];
    }

    private function done(string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => __($message)]);

        return to_route('admin.settings.edit');
    }
}
