<?php

namespace App\Http\Middleware;

use App\Support\LinkedInIntegration;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For every LinkedIn route: it does not exist while the integration is off.
 */
class EnsureLinkedInIsOn
{
    public function __construct(private LinkedInIntegration $linkedIn) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->linkedIn->isOn(), 404);

        return $next($request);
    }
}
