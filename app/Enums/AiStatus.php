<?php

namespace App\Enums;

/**
 * What a helper says about an AI on its computer, the best first.
 */
enum AiStatus: string
{
    case Ready = 'ready';

    /** Installed and signed in, but left alone for a while, such as after a limit. */
    case Paused = 'paused';
    case SignedOut = 'signed_out';
    case Missing = 'missing';
}
