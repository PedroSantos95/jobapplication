<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The message went to Gmail and no clear answer came back. It may have been
 * sent, so never try again without asking the person.
 */
class GmailOutcomeUnknown extends RuntimeException {}
