<?php

namespace App\Enums;

enum CareerFactKind: string
{
    case Contact = 'contact';
    case Summary = 'summary';
    case Experience = 'experience';
    case Achievement = 'achievement';
    case Education = 'education';
    case Skill = 'skill';
    case Language = 'language';
    case Certification = 'certification';
    case Project = 'project';
    case Link = 'link';
    case Preferences = 'preferences';

    /**
     * A profile has at most one fact of these kinds.
     */
    public function isSingle(): bool
    {
        return in_array($this, [self::Contact, self::Summary, self::Preferences], true);
    }
}
