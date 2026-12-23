<?php

namespace App\Http\Controllers;

use App\Actions\DecideCareerProposal;
use App\Http\Requests\CareerProfile\CareerProposalRequest;
use App\Models\CareerProposal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The person's decisions about what the AI found in their CV.
 */
class CareerProposalController extends Controller
{
    public function __construct(private DecideCareerProposal $decide) {}

    /**
     * Correct a proposal. It still has to be accepted.
     */
    public function update(CareerProposalRequest $request, CareerProposal $proposal): RedirectResponse
    {
        $proposal->update(['data' => $request->factData(), 'edited' => true]);

        return $this->done('success', __('career_import.edited'));
    }

    public function accept(Request $request, CareerProposal $proposal): RedirectResponse
    {
        Gate::authorize('update', $proposal);
        $choice = $request->validate(['choice' => ['nullable', Rule::in(['replace', 'add'])]])['choice'] ?? null;

        return $this->decide->accept($proposal, $choice)
            ? $this->done('success', __('career_import.accepted'))
            : $this->done('info', __('career_import.not_accepted'));
    }

    public function destroy(CareerProposal $proposal): RedirectResponse
    {
        Gate::authorize('delete', $proposal);
        $this->decide->refuse($proposal);

        return $this->done('success', __('career_import.refused'));
    }

    private function done(string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return to_route('career-imports.show');
    }
}
