<?php

namespace App\Http\Controllers\Settings;

use App\Actions\DeleteAccount;
use App\Actions\GmailAccess;
use App\Enums\PersonalDataGroup;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\AccountDeletionRequest;
use App\Models\Helper;
use App\Support\LinkedInIntegration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class AccountDeletionController extends Controller
{
    /**
     * What goes, what stays and where.
     */
    public function show(GmailAccess $gmail, LinkedInIntegration $linkedIn): Response
    {
        return Inertia::render('settings/DeleteAccount', [
            // While it is off, no screen names it. What is there is deleted all the same.
            'groups' => array_map(
                fn (PersonalDataGroup $group) => $group === PersonalDataGroup::LinkedIn && ! $linkedIn->isOn() ? 'switched_off' : $group->value,
                PersonalDataGroup::cases(),
            ),
            'gmail_connected' => $gmail->connection()?->refresh_token !== null,
            'helpers' => Helper::query()->orderBy('name')->get()->map(fn (Helper $helper) => [
                ...$helper->only(['id', 'name']),
                'forgets' => $helper->forgets(),
            ]),
        ]);
    }

    public function destroy(AccountDeletionRequest $request, DeleteAccount $delete): RedirectResponse
    {
        $finished = $delete->handle($request->user());

        // Without changing the account, which is no longer there.
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login')->with('status', __($finished ? 'delete_account.done' : 'delete_account.finishing'));
    }
}
