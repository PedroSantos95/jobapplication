<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown while applying a result that has the right shape but cannot be used,
 * for example one that names a fact that does not exist. The task fails and
 * everything written so far is undone.
 */
class InvalidHelperTaskResult extends RuntimeException {}
