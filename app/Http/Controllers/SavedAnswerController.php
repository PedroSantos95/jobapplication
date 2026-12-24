<?php

namespace App\Http\Controllers;

use App\Http\Requests\SavedAnswerRequest;
use App\Models\SavedAnswer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The answers the person keeps for application forms. They change on their own
 * page and in the kit of an application, so each change goes back to where it
 * was made.
 */
class SavedAnswerController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', SavedAnswer::class);

        return Inertia::render('answers/Index', ['answers' => SavedAnswer::listed()]);
    }

    public function store(SavedAnswerRequest $request): RedirectResponse
    {
        $request->save(new SavedAnswer);

        return $this->back('saved');
    }

    public function update(SavedAnswerRequest $request, SavedAnswer $answer): RedirectResponse
    {
        $request->save($answer);

        return $this->back('saved');
    }

    public function destroy(SavedAnswer $answer): RedirectResponse
    {
        Gate::authorize('delete', $answer);
        $answer->delete();

        return $this->back('deleted');
    }

    private function back(string $done): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __("saved_answers.{$done}")]);

        return back(fallback: route('saved-answers.index'));
    }
}
