<?php

namespace App\Enums;

/**
 * What a question of an application form accepts. An answer is always a list
 * of texts, empty when it is left blank.
 */
enum FormQuestionKind: string
{
    case Text = 'text';
    case Number = 'number';

    /** One of the options. */
    case Choice = 'choice';

    /** Several of the options. */
    case Multiple = 'multiple';

    /** A box to tick, such as a declaration. The answer is `yes`. */
    case Agreement = 'agreement';

    /**
     * Whether the answer may be kept for other forms. What one agrees to is
     * read each time.
     */
    public function canBeSaved(): bool
    {
        return $this !== self::Agreement;
    }
}
