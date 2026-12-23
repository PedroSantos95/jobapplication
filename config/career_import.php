<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Filling The Career Profile From A CV
    |--------------------------------------------------------------------------
    |
    | Limits for the file a person uploads. It is untrusted, so it is read in
    | a process of its own, which is stopped after `read_seconds` or when it
    | needs more than `read_memory`. `max_unpacked_bytes` limits what is read
    | from inside a Word file. PHP's own `upload_max_filesize` and
    | `post_max_size` also apply when they are lower than `max_kilobytes`.
    |
    */

    'max_kilobytes' => 5120,

    'max_pages' => 30,

    'max_characters' => 60000,

    'max_unpacked_bytes' => 20 * 1024 * 1024,

    'read_seconds' => 20,

    'read_memory' => '256M',

];
