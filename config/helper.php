<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Desktop Helper Tasks
    |--------------------------------------------------------------------------
    |
    | A helper holds a task for `lease_seconds` and must renew before they
    | end. A task is handed out up to `max_attempts` times, and again as many
    | when the person retries it. Task inputs and results hold personal data
    | and are deleted `keep_data_days` after the last change.
    |
    */

    'lease_seconds' => 120,

    'max_attempts' => 3,

    'keep_data_days' => 14,

];
