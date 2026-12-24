<?php

namespace App\Enums;

/**
 * What a helper reports about LinkedIn, apart from the result of a task. The
 * error code of the task it stopped is the same word after `linkedin_`.
 */
enum LinkedInEvent: string
{
    case Captcha = 'captcha';
    case SecurityCheck = 'security_check';
    case Warning = 'warning';

    /** The session of the person ended. */
    case SignedOut = 'signed_out';

    /** A sign-in page where no session is used. */
    case SignInPage = 'sign_in_page';

    /** It did not say whether an application was sent. */
    case Unconfirmed = 'unconfirmed';

    /** The person removed the session with the command of the helper. */
    case SessionRemoved = 'session_removed';

    public function pauses(): bool
    {
        return $this !== self::SessionRemoved;
    }

    public function endsSession(): bool
    {
        return $this === self::SignedOut || $this === self::SessionRemoved;
    }
}
