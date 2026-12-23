<?php

namespace App\JobFeeds;

/**
 * Reads every open job of one source that all users share.
 */
interface JobFeedReader
{
    /** Whether it has the settings it needs, such as a key. */
    public function isConfigured(): bool;

    /**
     * Problems of the source are part of the answer and never thrown. No
     * message of the source is kept, because it may repeat the key.
     */
    public function read(): JobFeedRead;
}
