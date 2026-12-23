<?php

namespace App\Enums;

/**
 * The files a company gets.
 */
enum ApplicationDocument: string
{
    case Cv = 'cv';
    case Letter = 'letter';
}
