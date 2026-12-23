<?php

namespace App\Enums;

/**
 * What a helper must be able to use to run a task.
 */
enum HelperCapability: string
{
    case Ai = 'ai';
    case Browser = 'browser';
}
