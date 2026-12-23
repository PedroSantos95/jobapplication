<?php

namespace App\Http\Middleware;

use Illuminate\Auth\Middleware\RequirePassword;

/**
 * Asks for a recent confirmation where a form normally asks for the current
 * password, which an account created with Google does not have.
 */
class ConfirmWhenPasswordless extends RequirePassword
{
    protected function shouldConfirmPassword($request, $passwordTimeoutSeconds = null): bool
    {
        return ! $request->user()->hasPassword()
            && parent::shouldConfirmPassword($request, $passwordTimeoutSeconds);
    }
}
