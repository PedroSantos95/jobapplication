<?php

return [

    /*
    |--------------------------------------------------------------------------
    | LinkedIn Limits
    |--------------------------------------------------------------------------
    |
    | They protect the person's LinkedIn account. Each person chooses how many
    | searches and applications a day, up to `max_per_day`. A day is one in
    | Lisbon. After each LinkedIn task the next one waits `pause_seconds`. A
    | search opens at most `max_pages` pages of results and `max_jobs` jobs.
    |
    */

    'max_per_day' => [
        'search' => 30,
        'application' => 15,
    ],

    'pause_seconds' => 60,

    'search' => [
        'max_pages' => 3,
        'max_jobs' => 25,
    ],

];
