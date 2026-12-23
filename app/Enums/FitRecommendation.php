<?php

namespace App\Enums;

/**
 * Advice only. Nothing in the app may refuse an application because of it.
 */
enum FitRecommendation: string
{
    case Apply = 'apply';
    case Maybe = 'maybe';
    case Skip = 'skip';
}
