<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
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
        $change = $this->linkedIn->lastChange();

        return Inertia::render('admin/Settings', [
            'linkedIn' => [
                'enabled' => $this->linkedIn->isOn(),
                'last_change' => $change === null ? null : [
                    'enabled' => $change->value === true,
                    'by' => $change->author?->name,
                    'at' => $change->created_at,
                ],
            ],
        ]);
    }

    public function updateLinkedIn(Request $request): RedirectResponse
    {
        $request->validate(['enabled' => ['required', 'boolean']]);
        $on = $request->boolean('enabled');

        $on ? $this->linkedIn->turnOn($request->user()) : $this->linkedIn->turnOff($request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __($on ? 'admin.linkedin_turned_on' : 'admin.linkedin_turned_off'),
        ]);

        return to_route('admin.settings.edit');
    }
}
