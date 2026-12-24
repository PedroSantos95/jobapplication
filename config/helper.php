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
    | and are deleted `keep_data_days` after the last change. The code that
    | links a computer works once, for `link_code_minutes`. When the plan of
    | an AI reaches its limit and nobody says until when, its tasks wait
    | `limit_retry_minutes` before the helper tries again.
    |
    | `latest_version` is the version of this repository's helper. Raise
    | `minimum_version` only when an older one can no longer do its work: it
    | then gets no tasks until it is updated. `download_url` is where people
    | find the installer.
    |
    */

    'lease_seconds' => 120,

    'max_attempts' => 3,

    'keep_data_days' => 14,

    'link_code_minutes' => 10,

    'limit_retry_minutes' => 30,

    'latest_version' => '0.3.0',

    'minimum_version' => '0.1.0',

    'download_url' => env('HELPER_DOWNLOAD_URL'),

];
