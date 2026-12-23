<?php

namespace App\Enums;

/**
 * The languages a CV and a letter can be written in. The app itself writes
 * the greeting and the closing, so nobody is addressed by an invented name.
 */
enum DraftLanguage: string
{
    case Portuguese = 'pt';
    case English = 'en';

    /** How the prompt names it. */
    public function promptName(): string
    {
        return match ($this) {
            self::Portuguese => 'European Portuguese (pt-PT)',
            self::English => 'British English',
        };
    }

    public function greeting(): string
    {
        return match ($this) {
            self::Portuguese => 'Exmos. Senhores,',
            self::English => 'Dear Hiring Team,',
        };
    }

    public function closing(): string
    {
        return match ($this) {
            self::Portuguese => 'Com os melhores cumprimentos,',
            self::English => 'Kind regards,',
        };
    }
}
