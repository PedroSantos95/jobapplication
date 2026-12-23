<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Something is missing before an application can be written: facts in the
 * profile, or a linked helper. See PrepareApplication::readiness().
 */
class ApplicationNotReady extends RuntimeException {}
