<?php

namespace App\Http\Controllers;

use App\Models\SavedAnswer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The answers the person keeps for application forms. A new answer to the same
 * question, with the box to save it ticked, replaces the old one.
 */
class SavedAnswerController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', SavedAnswer::class);

        return Inertia::render('answers/Index', [
            'answers' => SavedAnswer::query()->latest('updated_at')->latest('id')->get()
                ->map(fn (SavedAnswer $answer) => $answer->only(['id', 'question', 'kind', 'values', 'updated_at'])),
        ]);
    }

    public function destroy(SavedAnswer $answer): RedirectResponse
    {
        Gate::authorize('delete', $answer);
        $answer->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('saved_answers.deleted')]);

        return to_route('saved-answers.index');
    }
}
