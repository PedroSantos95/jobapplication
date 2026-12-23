<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Allowed Emails
    |--------------------------------------------------------------------------
    |
    | Only these addresses can register or sign in, whatever the method. The
    | list is separated by commas. While it is empty, nobody can enter.
    |
    */

    'allowed_emails' => explode(',', (string) env('ALLOWED_EMAILS', '')),

];
