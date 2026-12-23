<?php

namespace App\Actions;

use App\Enums\ApplicationEventSource;
use App\Enums\ApplicationState;
use App\Exceptions\ApplicationRefused;
use App\Models\Application;
use App\Models\ApplicationApproval;
use App\Models\ApplicationDraft;
use Illuminate\Support\Facades\DB;

/**
 * The only place that records, removes and checks the person's approval.
 *
 * Whatever sends an application calls approvedDraft() at the moment of
 * sending, and sends exactly the version it returns, with its files from
 * ApplicationFiles::forApproved().
 */
class ApplicationApprovals
{
    public function __construct(private ApplicationStatus $status, private ApplicationFiles $files) {}

    /**
     * The version that may be sent, or null. It is the newest one, and its
     * content is still what the person approved. Reads the database each time.
     */
    public function approvedDraft(Application $application): ?ApplicationDraft
    {
        $approval = ApplicationApproval::query()->where('application_id', $application->id)->first();
        $latest = $application->drafts()->first();

        return $approval !== null
            && $latest !== null
            && $approval->application_draft_id === $latest->id
            && hash_equals($approval->content_hash, $latest->contentHash()) ? $latest : null;
    }

    /**
     * @param  int  $version  The one the person read
     *
     * @throws ApplicationRefused
     */
    public function approve(Application $application, int $version): void
    {
        DB::transaction(function () use ($application, $version): void {
            $application = $application->lockForChange();
            $latest = $application->drafts()->first();

            if ($latest?->version !== $version) {
                throw ApplicationRefused::newerVersion();
            }

            // Otherwise the answer would undo the approval without warning.
            if ($application->isBeingWritten()) {
                throw ApplicationRefused::beingWritten();
            }

            if ($this->approvedDraft($application) !== null) {
                return;
            }

            ApplicationApproval::query()->updateOrCreate(['application_id' => $application->id], [
                'application_draft_id' => $latest->id,
                'content_hash' => $latest->contentHash(),
                'approved_at' => now(),
            ]);
            // Together with the approval, so there is never one without files.
            $this->files->forApproved($latest);
            $this->status->move($application, ApplicationState::Approved);
        });
    }

    /**
     * Put the application back in review.
     *
     * @throws ApplicationRefused
     */
    public function remove(Application $application, ApplicationEventSource $source = ApplicationEventSource::User): void
    {
        DB::transaction(function () use ($application, $source): void {
            $application = $application->lockForChange();
            ApplicationApproval::query()->where('application_id', $application->id)->delete();

            if ($application->state === ApplicationState::Approved) {
                $this->status->move($application, ApplicationState::InReview, $source);
            }
        });
    }
}
