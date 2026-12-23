<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sending from Gmail
    |--------------------------------------------------------------------------
    |
    | Each person may send `daily_limit` applications a day, counted in Lisbon.
    | It is far below what Google allows, so a mistake does not get their
    | account blocked. An email still marked as being sent `unknown_after`
    | seconds later was interrupted, and only the person can tell whether it
    | left. That must be longer than `time_limit`, the most one request takes.
    |
    */

    'daily_limit' => 20,

    'time_limit' => 180,

    'unknown_after' => 300,

];
