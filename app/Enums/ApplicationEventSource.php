<?php

namespace App\Enums;

/**
 * Who or what recorded an event.
 */
enum ApplicationEventSource: string
{
    case User = 'user';
    case Gmail = 'gmail';
    case LinkedIn = 'linkedin';
    case Helper = 'helper';
}
