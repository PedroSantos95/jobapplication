<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The type of the task is switched off. See HelperTaskType::isAllowed().
 */
class HelperTaskNotAllowed extends RuntimeException {}
