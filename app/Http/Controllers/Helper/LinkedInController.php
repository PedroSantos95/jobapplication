<?php

namespace App\Http\Controllers\Helper;

use App\Enums\LinkedInEvent;
use App\Http\Controllers\Controller;
use App\Models\LinkedInAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What the helper reports about LinkedIn itself. It does not depend on a
 * task, so a pause also gets through after the task was lost.
 */
class LinkedInController extends Controller
{
    public function report(Request $request): JsonResponse
    {
        $data = $request->validate(['event' => ['required', 'string', Rule::enum(LinkedInEvent::class)]]);

        $account = LinkedInAccount::current();
        $account->record(LinkedInEvent::from($data['event']), $request->attributes->get('helper'));

        return response()->json(['paused' => $account->isPaused()]);
    }
}
