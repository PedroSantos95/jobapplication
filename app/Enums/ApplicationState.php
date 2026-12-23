<?php

namespace App\Enums;

/**
 * Where an application stands, in the order of the board. Only
 * ApplicationStatus writes it.
 */
enum ApplicationState: string
{
    /** Nothing written yet. */
    case Draft = 'draft';

    /** There is a version for the person to check. */
    case InReview = 'in_review';

    case Approved = 'approved';

    /** Something is sending it now, so nothing else may. */
    case Sending = 'sending';

    case Sent = 'sent';
    case Replied = 'replied';
    case Interview = 'interview';
    case Offer = 'offer';
    case Rejected = 'rejected';

    /** The person gave up, before or after sending. */
    case Withdrawn = 'withdrawn';

    /**
     * Whether the texts may still change. A new state may not, unless it is
     * added here.
     */
    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::InReview, self::Approved], true);
    }

    /**
     * What may be recorded next about the application, by the person or by
     * something that reads the answers. The states before these belong to the
     * texts and the approval.
     *
     * @param  bool  $wasSent  Whether it was sent at some point
     * @return list<self>
     */
    public function next(bool $wasSent): array
    {
        $answers = [self::Replied, self::Interview, self::Offer, self::Rejected];

        return match ($this) {
            self::Draft, self::InReview => [self::Withdrawn],
            self::Approved => [self::Sent, self::Withdrawn],
            self::Sending => [],
            self::Withdrawn => $wasSent ? $answers : [],
            // There may be more than one interview.
            default => array_values(array_filter(
                [...$answers, self::Withdrawn],
                fn (self $state) => $state !== $this || $state === self::Interview,
            )),
        };
    }
}
