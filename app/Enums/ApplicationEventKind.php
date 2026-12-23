<?php

namespace App\Enums;

enum ApplicationEventKind: string
{
    /** The application moved to another state. */
    case Change = 'change';

    /** Takes the place of an earlier change that was recorded wrongly. */
    case Correction = 'correction';

    /** An earlier change never happened. */
    case Undo = 'undo';

    /** Only a note. The state stays as it is. */
    case Note = 'note';
}
