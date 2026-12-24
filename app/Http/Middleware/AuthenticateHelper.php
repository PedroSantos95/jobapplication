<?php

namespace App\Http\Middleware;

use App\Models\Helper;
use App\Support\AllowedEmails;
use App\Support\CurrentUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a linked helper in by its token and works as the person it belongs to.
 * It does not sign that person in, so the token opens nothing else.
 */
class AuthenticateHelper
{
    public function __construct(private AllowedEmails $allowedEmails, private CurrentUser $currentUser) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $helper = Helper::findByToken((string) $request->bearerToken());

        abort_if($helper === null || $helper->user->isBeingDeleted(), 401);
        abort_unless($helper->user->hasVerifiedEmail() && $this->allowedEmails->allows($helper->user->email), 403);

        $request->attributes->set('helper', $helper);

        return $this->currentUser->run($helper->user, function () use ($helper, $request, $next): Response {
            $helper->seen($request->header('X-Helper-Version'));

            return $next($request);
        });
    }
}
