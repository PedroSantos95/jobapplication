<?php

namespace App\Http\Middleware;

use App\Support\AllowedEmails;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the session of anyone whose email is not, or is no longer, on the
 * allow list, or whose account is being deleted, whatever way they signed in.
 */
class EnsureEmailIsAllowed
{
    public function __construct(private AllowedEmails $allowedEmails) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || (! $user->isBeingDeleted() && $this->allowedEmails->allows($user->email))) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        abort_if($request->expectsJson(), 403, __('access.revoked'));

        return to_route('login')->withErrors(['access' => __('access.revoked')]);
    }
}
