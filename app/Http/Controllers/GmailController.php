<?php

namespace App\Http\Controllers;

use App\Actions\GmailAccess;
use App\Exceptions\GmailFailed;
use App\Models\Application;
use App\Models\GmailConnection;
use App\Support\GmailApi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Connecting the person's Gmail, only to send. Signing in with Google is
 * apart, in GoogleController.
 */
class GmailController extends Controller
{
    private const string SESSION_KEY = 'gmail_connect';

    public function __construct(private GmailAccess $access) {}

    public function show(): Response
    {
        Gate::authorize('viewAny', GmailConnection::class);

        return Inertia::render('settings/Gmail', [
            'status' => $this->access->status(),
            'connected_at' => $this->access->connection()?->connected_at,
            'daily_limit' => config('gmail.daily_limit'),
        ]);
    }

    /**
     * To Google. With an `application`, the person comes back to its email.
     */
    public function connect(Request $request, GmailApi $gmail): RedirectResponse
    {
        Gate::authorize('create', GmailConnection::class);
        abort_unless(GmailApi::isConfigured(), 404);

        $application = $request->has('application')
            ? Application::query()->findOrFail($request->integer('application'))
            : null;

        if ($this->access->status() === 'ready') {
            return $this->back($application?->id);
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_KEY, ['state' => $state, 'application' => $application?->id]);

        return redirect()->away($gmail->authorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        Gate::authorize('create', GmailConnection::class);
        abort_unless(GmailApi::isConfigured(), 404);

        $started = $request->session()->pull(self::SESSION_KEY);
        $application = $started['application'] ?? null;
        $code = $request->query('code');

        // Otherwise someone could connect their own Gmail to this account.
        if ($started === null || ! hash_equals($started['state'], (string) $request->string('state')) || ! is_string($code)) {
            $this->toast('error', __('gmail.connect_failed'));

            return $this->back($application);
        }

        try {
            $this->access->connect($code)
                ? $this->toast('success', __('gmail.connected'))
                : $this->toast('error', __('gmail.permission_missing'));
        } catch (GmailFailed $failed) {
            $this->toast('error', __($failed->reason === 'access_lost' ? 'gmail.connect_failed' : "gmail.error.{$failed->reason}"));
        }

        return $this->back($application);
    }

    public function destroy(): RedirectResponse
    {
        $connection = $this->access->connection();

        if ($connection !== null) {
            Gate::authorize('delete', $connection);
            $this->access->disconnect()
                ? $this->toast('success', __('gmail.disconnected'))
                : $this->toast('warning', __('gmail.disconnected_here'));
        }

        return to_route('gmail.show');
    }

    private function back(?int $application): RedirectResponse
    {
        return $application === null ? to_route('gmail.show') : to_route('applications.email', $application);
    }

    private function toast(string $type, string $message): void
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);
    }
}
