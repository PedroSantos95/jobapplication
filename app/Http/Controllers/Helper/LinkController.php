<?php

namespace App\Http\Controllers\Helper;

use App\Http\Controllers\Controller;
use App\Models\Helper;
use App\Models\HelperLinkCode;
use App\Support\AllowedEmails;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Swaps a code from the person's settings for the token of a new helper. It
 * is the only part of the helper API that works without a token.
 */
class LinkController extends Controller
{
    public function __invoke(Request $request, AllowedEmails $allowedEmails, CurrentUser $currentUser): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:100'],
            'version' => ['required', 'string', 'max:32', 'regex:'.Helper::VERSION_PATTERN],
        ]);

        $user = HelperLinkCode::redeem($data['code']);

        if ($user === null) {
            return response()->json(['error_code' => 'invalid_code'], 422);
        }

        abort_unless($user->hasVerifiedEmail() && $allowedEmails->allows($user->email), 403);

        [, $token] = $currentUser->run($user, fn () => Helper::link($data['name'], $data['version']));

        return response()->json(['token' => $token], 201);
    }
}
