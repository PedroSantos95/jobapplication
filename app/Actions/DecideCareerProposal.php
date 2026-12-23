<?php

namespace App\Actions;

use App\Enums\CareerFactKind;
use App\Models\CareerFact;
use App\Models\CareerImport;
use App\Models\CareerProfile;
use App\Models\CareerProposal;
use App\Support\ProposalReview;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The person's decision about proposals. Only here do they become facts, and
 * then they are confirmed. A decided proposal is deleted.
 */
class DecideCareerProposal
{
    /**
     * False when it cannot be accepted as it is: something is missing, its
     * experience is undecided, or the profile already has a fact about the
     * same thing and the person did not say what to do with it.
     *
     * @param  'replace'|'add'|null  $choice  What to do when the profile has such a fact
     */
    public function accept(CareerProposal $proposal, ?string $choice = null): bool
    {
        return $this->locked(function (CareerProfile $profile) use ($proposal, $choice): bool {
            $review = new ProposalReview(CareerProposal::query()->findOrFail($proposal->id), $profile->facts()->get());

            return $this->apply($profile, $review, $choice);
        });
    }

    public function refuse(CareerProposal $proposal): void
    {
        $this->locked(function (CareerProfile $profile) use ($proposal): void {
            $proposal = CareerProposal::query()->findOrFail($proposal->id);
            $current = (new ProposalReview($proposal, $profile->facts()->get()))->current;

            // Keeping one's own version of a job is no reason to lose what
            // the CV says was achieved there.
            $current === null ? $proposal->delete() : $this->finish($proposal, $current);
        });
    }

    /**
     * Accept what needs no choice in a section. Returns how many were
     * accepted and how many are left.
     *
     * @return array{int, int}
     */
    public function acceptSection(CareerImport $import, CareerFactKind $kind): array
    {
        return $this->locked(function (CareerProfile $profile) use ($import, $kind): array {
            $kinds = $kind === CareerFactKind::Experience ? [$kind, CareerFactKind::Achievement] : [$kind];
            $accepted = 0;

            foreach ($kinds as $each) {
                foreach ($this->proposals($import, $each) as $proposal) {
                    $review = new ProposalReview($proposal, $profile->facts()->where('kind', $each)->get());

                    if ($review->isSimple() && $this->apply($profile, $review, null)) {
                        $accepted++;
                    }
                }
            }

            return [$accepted, $import->proposals()->whereIn('kind', $kinds)->count()];
        });
    }

    /**
     * @return Collection<int, CareerProposal>
     */
    private function proposals(CareerImport $import, CareerFactKind $kind): Collection
    {
        return $import->proposals()->where('kind', $kind)->get();
    }

    private function apply(CareerProfile $profile, ProposalReview $review, ?string $choice): bool
    {
        $proposal = $review->proposal;
        $current = $review->current;

        if ($review->waits || $review->problems !== []) {
            return false;
        }

        if ($current !== null && $choice === 'add' && ! $proposal->kind->isSingle()) {
            $current = null;
        } elseif ($current !== null && ! $review->same && $choice !== 'replace') {
            return false;
        }

        if ($current === null) {
            $current = $profile->addFact($proposal->kind, $review->data, $proposal->parent_fact_id);
        } else {
            $current->update(['data' => $review->data, 'confirmed_at' => $current->confirmed_at ?? now()]);
        }

        $this->finish($proposal, $current);

        return true;
    }

    /**
     * Its achievements now belong to a fact of the profile.
     */
    private function finish(CareerProposal $proposal, CareerFact $fact): void
    {
        if ($proposal->kind === CareerFactKind::Experience) {
            $proposal->children()->update(['parent_id' => null, 'parent_fact_id' => $fact->id]);
        }

        $proposal->delete();
    }

    /**
     * One change to a profile at a time, as in CareerFactController.
     *
     * @template TReturn
     *
     * @param  Closure(CareerProfile): TReturn  $callback
     * @return TReturn
     */
    private function locked(Closure $callback): mixed
    {
        $profile = CareerProfile::current();

        return DB::transaction(fn () => $callback(CareerProfile::query()->lockForUpdate()->findOrFail($profile->id)));
    }
}
