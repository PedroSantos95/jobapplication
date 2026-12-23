<?php

namespace App\Http\Controllers;

use App\Http\Requests\CareerProfile\CareerFactRequest;
use App\Models\CareerFact;
use App\Models\CareerProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Changes made by the person. What they type or confirm is confirmed.
 */
class CareerFactController extends Controller
{
    public function store(CareerFactRequest $request): RedirectResponse
    {
        $profile = CareerProfile::current();

        DB::transaction(function () use ($request, $profile): void {
            // One change at a time, so two tabs cannot add a second contact.
            CareerProfile::query()->lockForUpdate()->findOrFail($profile->id);

            $kind = $request->kind();
            $values = ['data' => $request->factData(), 'confirmed_at' => now()];
            $existing = $kind?->isSingle() ? $profile->facts()->where('kind', $kind)->first() : null;

            if ($existing !== null) {
                $existing->update($values);

                return;
            }

            $fact = $profile->facts()->make([
                ...$values,
                'kind' => $kind,
                'parent_id' => $request->validated('parent_id'),
            ]);
            $fact->position = (int) $fact->siblings()->max('position') + 1;
            $fact->save();
        });

        return $this->done(__('career_profile.saved'));
    }

    public function update(CareerFactRequest $request, CareerFact $fact): RedirectResponse
    {
        $fact->update([
            'data' => $request->factData(),
            'confirmed_at' => $fact->confirmed_at ?? now(),
        ]);

        return $this->done(__('career_profile.saved'));
    }

    public function confirm(CareerFact $fact): RedirectResponse
    {
        Gate::authorize('update', $fact);

        $fact->update(['confirmed_at' => $fact->confirmed_at ?? now()]);

        return $this->done(__('career_profile.confirmed'));
    }

    /**
     * Swap the fact with the one before or after it. At the end of the list
     * nothing happens.
     */
    public function move(Request $request, CareerFact $fact): RedirectResponse
    {
        Gate::authorize('update', $fact);

        $direction = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];

        DB::transaction(function () use ($fact, $direction): void {
            $facts = $fact->siblings()->lockForUpdate()->get()->all();
            $from = array_search($fact->id, array_column($facts, 'id'), true);
            $to = $direction === 'up' ? $from - 1 : $from + 1;

            if ($from === false || ! isset($facts[$to])) {
                return;
            }

            [$facts[$from], $facts[$to]] = [$facts[$to], $facts[$from]];

            foreach ($facts as $index => $sibling) {
                $sibling->update(['position' => $index + 1]);
            }
        });

        return to_route('career-profile.show');
    }

    public function destroy(CareerFact $fact): RedirectResponse
    {
        Gate::authorize('delete', $fact);

        $fact->delete();

        return $this->done(__('career_profile.removed'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('career-profile.show');
    }
}
