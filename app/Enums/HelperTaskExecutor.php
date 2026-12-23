<?php

namespace App\Enums;

/**
 * Who runs a task. Only `Helper` is used. `Server` is reserved for AI included
 * in the product, and a helper never receives those tasks.
 */
enum HelperTaskExecutor: string
{
    case Helper = 'helper';
    case Server = 'server';
}
