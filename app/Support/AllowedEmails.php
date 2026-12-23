<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The emails that may use this installation, from `config/access.php`.
 */
class AllowedEmails
{
    public function allows(string $email): bool
    {
        $email = $this->normalize($email);

        /** @var list<string> $allowed */
        $allowed = config('access.allowed_emails');

        return $email !== '' && in_array($email, array_map($this->normalize(...), $allowed), true);
    }

    private function normalize(string $email): string
    {
        return Str::lower(trim($email));
    }
}
