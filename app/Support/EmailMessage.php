<?php

namespace App\Support;

use App\Models\ApplicationDraft;
use App\Models\ApplicationFile;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\TextPart;

/**
 * The email of one version: what the person sees before sending, and the same
 * as a message for Gmail.
 */
class EmailMessage
{
    /**
     * In one line. A line break could add a header to the email.
     */
    public static function subject(ApplicationDraft $draft): string
    {
        return trim((string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', $draft->content['email']['subject']));
    }

    public static function text(ApplicationDraft $draft): string
    {
        $email = $draft->content['email'];
        $paragraphs = array_map(
            fn (array $sentences) => implode(' ', array_column($sentences, 'text')),
            $email['paragraphs'],
        );

        return implode("\n\n", [$email['greeting'], ...$paragraphs, "{$email['closing']}\n{$email['signature']}"]);
    }

    /**
     * Addresses in the advert, which anyone could have written there. Only to
     * suggest to the person, never to use by themselves.
     *
     * @return list<string>
     */
    public static function addressesIn(string $advert): array
    {
        preg_match_all('/[A-Z0-9][A-Z0-9._%+-]*@[A-Z0-9-]+(?:\.[A-Z0-9-]+)*\.[A-Z]{2,}/i', $advert, $found);
        $addresses = array_filter(
            array_map(Str::lower(...), $found[0]),
            fn (string $address) => filter_var($address, FILTER_VALIDATE_EMAIL) !== false,
        );

        return array_slice(array_values(array_unique($addresses)), 0, 5);
    }

    /**
     * Without a sender: Gmail writes the address of the account that sends,
     * which the app does not know.
     *
     * @param  array<ApplicationFile>  $files
     */
    public static function compose(ApplicationDraft $draft, string $recipient, array $files): string
    {
        $headers = (new Headers)
            ->addMailboxListHeader('To', [$recipient])
            ->addTextHeader('Subject', self::subject($draft))
            ->addDateHeader('Date', now())
            ->addTextHeader('MIME-Version', '1.0');
        $body = new MixedPart(
            new TextPart(self::text($draft)),
            ...array_values(array_map(
                fn (ApplicationFile $file) => new DataPart($file->contents(), $file->name, 'application/pdf'),
                $files,
            )),
        );

        return $headers->toString().$body->toString();
    }
}
