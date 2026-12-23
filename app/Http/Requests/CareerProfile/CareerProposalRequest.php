<?php

namespace App\Http\Requests\CareerProfile;

use App\Enums\CareerFactKind;
use App\Models\CareerProposal;
use Illuminate\Support\Facades\Gate;

/**
 * Changes a proposed fact. It has to fit the profile, like any other fact.
 */
class CareerProposalRequest extends CareerFactRequest
{
    public function authorize(): bool
    {
        Gate::authorize('update', $this->proposal());

        return true;
    }

    public function rules(): array
    {
        return $this->careerFactRules($this->proposal()->kind, $this->all());
    }

    public function kind(): CareerFactKind
    {
        return $this->proposal()->kind;
    }

    private function proposal(): CareerProposal
    {
        $proposal = $this->route('proposal');

        return $proposal instanceof CareerProposal ? $proposal : abort(404);
    }
}
