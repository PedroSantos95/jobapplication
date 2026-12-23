<?php

namespace App\Actions;

use App\Enums\ApplicationEventSource;
use App\Enums\EmailOutcome;
use App\Enums\SentVia;
use App\Exceptions\ApplicationRefused;
use App\Exceptions\GmailFailed;
use App\Exceptions\GmailOutcomeUnknown;
use App\Models\Application;
use App\Models\ApplicationEmail;
use App\Models\ApplicationFile;
use App\Models\GmailConnection;
use App\Support\EmailMessage;
use App\Support\GmailApi;
use Illuminate\Support\Facades\DB;

/**
 * Sends an approved application from the person's own Gmail, at most once.
 *
 * The application moves to `sending`, and the attempt is saved, before
 * anything goes to Google. From there it only goes back to `approved` when it
 * is certain that nothing was sent. In any doubt it stays, and settle() takes
 * the answer of the person.
 */
class SendApplicationEmail
{
    public function __construct(
        private TrackApplication $tracking,
        private ApplicationApprovals $approvals,
        private ApplicationFiles $files,
        private GmailAccess $access,
        private GmailApi $gmail,
    ) {}

    /**
     * @param  int  $version  The one the person saw when they confirmed
     * @return ApplicationEmail Sent, or unknown
     *
     * @throws ApplicationRefused
     * @throws GmailFailed when nothing was sent
     */
    public function handle(Application $application, int $version, string $recipient): ApplicationEmail
    {
        // Closing the page or the time limit of PHP must not cut it in half.
        ignore_user_abort(true);

        if ((int) ini_get('max_execution_time') > 0) {
            set_time_limit(config()->integer('gmail.time_limit'));
        }

        // Before asking Google for anything. start() checks it all again.
        if ($this->approvals->approvedDraft($application->lockForChange()) === null) {
            throw ApplicationRefused::notApproved();
        }

        $token = $this->access->token();
        [$email, $message] = $this->start($application, $version, $recipient);

        try {
            $messageId = $this->deliver($token, $message);
        } catch (GmailFailed $failed) {
            DB::transaction(function () use ($application, $email): void {
                $this->close($email, EmailOutcome::NotSent);
                $this->tracking->stopSending($application, ApplicationEventSource::Gmail);
            });

            throw $failed;
        } catch (GmailOutcomeUnknown) {
            $email->update(['outcome' => EmailOutcome::Unknown]);

            return $email;
        }

        DB::transaction(function () use ($application, $email, $messageId): void {
            $this->close($email, EmailOutcome::Sent, $messageId);
            $this->tracking->finishSending($application, ApplicationEventSource::Gmail, ['sent_via' => SentVia::Email]);
        });

        return $email;
    }

    /**
     * The person looked in their Sent folder.
     *
     * @throws ApplicationRefused when there is no doubt to settle
     */
    public function settle(Application $application, bool $sent): void
    {
        DB::transaction(function () use ($application, $sent): void {
            $email = $this->latest($application, lock: true);

            if ($email === null || ! $email->needsCheck()) {
                throw ApplicationRefused::notAllowed();
            }

            $this->close($email, $sent ? EmailOutcome::Sent : EmailOutcome::NotSent);

            if ($sent) {
                $this->tracking->finishSending($application, ApplicationEventSource::User, [
                    'occurred_at' => $email->started_at,
                    'sent_via' => SentVia::Email,
                ]);
            } else {
                $this->tracking->stopSending($application, ApplicationEventSource::User);
            }
        });
    }

    public function latest(Application $application, bool $lock = false): ?ApplicationEmail
    {
        return ApplicationEmail::query()
            ->where('application_id', $application->id)
            ->latest('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * How many count for the limit of today, also those in doubt.
     */
    public function sentToday(): int
    {
        return ApplicationEmail::query()
            ->where('started_at', '>=', now('Europe/Lisbon')->startOfDay()->utc())
            ->where('outcome', '!=', EmailOutcome::NotSent)
            ->count();
    }

    /**
     * @return array{ApplicationEmail, string}
     */
    private function start(Application $application, int $version, string $recipient): array
    {
        return DB::transaction(function () use ($application, $version, $recipient): array {
            // Two applications at once take turns, so both count for the limit.
            GmailConnection::query()->lockForUpdate()->first() ?? throw GmailFailed::notConnected();
            $draft = $this->tracking->startSending($application, ApplicationEventSource::Gmail);

            if ($draft->version !== $version) {
                throw ApplicationRefused::newerVersion();
            }

            if ($this->sentToday() >= config()->integer('gmail.daily_limit')) {
                throw GmailFailed::dailyLimit();
            }

            $files = $this->files->forApproved($draft);
            $email = ApplicationEmail::create([
                'application_id' => $application->id,
                'application_draft_id' => $draft->id,
                'recipient' => $recipient,
                'files' => array_values(array_map(
                    fn (ApplicationFile $file) => ['document' => $file->document->value, 'name' => $file->name],
                    $files,
                )),
                'outcome' => EmailOutcome::Sending,
                'started_at' => now(),
            ]);

            return [$email, EmailMessage::compose($draft, $recipient, $files)];
        });
    }

    /**
     * @throws GmailFailed
     * @throws GmailOutcomeUnknown
     */
    private function deliver(string $token, string $message): string
    {
        try {
            return $this->gmail->send($token, $message);
        } catch (GmailFailed $failed) {
            if ($failed->reason !== 'access_lost') {
                throw $failed;
            }
        }

        // Refused, so nothing was sent. The token may just have ended early.
        $token = $this->access->token(renew: true);

        try {
            return $this->gmail->send($token, $message);
        } catch (GmailFailed $failed) {
            if ($failed->reason === 'access_lost') {
                $this->access->lose();
            }

            throw $failed;
        }
    }

    /**
     * Only an attempt that is still open, so an answer that came late does not
     * replace what the person said.
     *
     * @throws ApplicationRefused
     */
    private function close(ApplicationEmail $email, EmailOutcome $outcome, ?string $messageId = null): void
    {
        $closed = ApplicationEmail::query()
            ->whereKey($email->id)
            ->whereIn('outcome', [EmailOutcome::Sending, EmailOutcome::Unknown])
            ->update(['outcome' => $outcome, 'gmail_message_id' => $messageId, 'finished_at' => now()]);

        if ($closed === 0) {
            throw ApplicationRefused::changed();
        }

        $email->refresh();
    }
}
