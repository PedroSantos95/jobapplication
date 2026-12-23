<?php

namespace App\Http\Controllers;

use App\Actions\DecideCareerProposal;
use App\Actions\StartCareerImport;
use App\Enums\AiProvider;
use App\Enums\CareerFactKind;
use App\Exceptions\UnreadableCv;
use App\HelperTasks\HelperTaskQueue;
use App\Http\Requests\CareerProfile\CareerImportRequest;
use App\Models\CareerFact;
use App\Models\CareerImport;
use App\Models\CareerProfile;
use App\Models\CareerProposal;
use App\Models\Helper;
use App\Support\AiChoice;
use App\Support\ProposalReview;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fills the career profile from a CV. A person has one import at a time.
 */
class CareerImportController extends Controller
{
    public function __construct(private HelperTaskQueue $queue) {}

    public function show(AiChoice $ai): Response
    {
        Gate::authorize('viewAny', CareerImport::class);

        // So the task does not look like it is going after its helper is gone.
        $this->queue->releaseExpired();

        $import = CareerImport::query()->first();
        $facts = CareerProfile::current()->facts()->get();
        $task = $import?->helperTask;

        return Inertia::render('career-profile/Import', [
            'import' => $import === null ? null : [
                'id' => $import->id,
                'file_name' => $import->file_name,
                'read' => $import->read_at !== null,
                'created_at' => $import->created_at,
                'task' => $task === null ? null : [
                    ...$task->only(['id', 'state', 'error_code']),
                    ...$ai->forTask($task),
                    'can_retry' => $task->canRetry(),
                ],
            ],
            'proposals' => $import === null ? [] : $import->proposals()->get()->map(function (CareerProposal $proposal) use ($facts): array {
                $review = new ProposalReview($proposal, $facts);

                return [
                    ...$proposal->only(['id', 'kind', 'parent_id', 'parent_fact_id', 'quote', 'edited']),
                    'data' => $review->data,
                    'current' => $review->current?->forPage(),
                    'same' => $review->same,
                    'problems' => $review->problems,
                ];
            }),
            'facts' => $facts->map(fn (CareerFact $fact) => $fact->forPage()),
            'helper' => Helper::availability(),
            'ai' => $ai->forPage(),
            'maxKilobytes' => CareerImportRequest::maxKilobytes(),
            'maxMegabytes' => CareerImportRequest::maxMegabytes(),
        ]);
    }

    public function store(CareerImportRequest $request, StartCareerImport $start): RedirectResponse
    {
        if (CareerImport::query()->exists()) {
            return $this->done('info', __('career_import.one_at_a_time'));
        }

        if (Helper::availability() === 'none') {
            return $this->done('error', __('applications.no_helper_title'));
        }

        $file = $request->file('cv');
        $ai = $request->enum('ai', AiProvider::class);

        try {
            $file instanceof UploadedFile
                ? $start->fromFile($file, $ai)
                : $start->fromText((string) $request->validated('text'), $ai);
        } catch (UnreadableCv $exception) {
            throw ValidationException::withMessages(['cv' => __("career_import.unreadable.{$exception->reason}", [
                'pages' => (int) config('career_import.max_pages'),
            ])]);
        } catch (UniqueConstraintViolationException) {
            // Another tab was faster.
            return $this->done('info', __('career_import.one_at_a_time'));
        }

        return to_route('career-imports.show');
    }

    /**
     * Always a download, so nothing inside the file runs on this site.
     */
    public function file(CareerImport $import): StreamedResponse
    {
        Gate::authorize('view', $import);
        abort_if($import->file_path === null || ! CareerImport::disk()->exists($import->file_path), 404);

        return CareerImport::disk()->download($import->file_path, $import->file_name, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroyFile(CareerImport $import): RedirectResponse
    {
        Gate::authorize('update', $import);
        $import->deleteFile();

        return $this->done('success', __('career_import.file_deleted'));
    }

    public function retry(CareerImport $import): RedirectResponse
    {
        Gate::authorize('update', $import);
        $task = $import->helperTask;

        return $task !== null && $this->queue->retry($task)
            ? to_route('career-imports.show')
            : $this->done('info', __('helper_tasks.changed'));
    }

    public function acceptSection(Request $request, CareerImport $import, DecideCareerProposal $decide): RedirectResponse
    {
        Gate::authorize('update', $import);
        $kind = CareerFactKind::from($request->validate(['kind' => ['required', Rule::enum(CareerFactKind::class)]])['kind']);
        [$accepted, $left] = $decide->acceptSection($import, $kind);

        return $this->done(
            $left === 0 ? 'success' : 'info',
            __($left === 0 ? 'career_import.section_accepted' : 'career_import.section_left', ['accepted' => $accepted, 'left' => $left]),
        );
    }

    /**
     * Ends the import: the file and what was not accepted are deleted. The
     * profile stays as it is.
     */
    public function destroy(CareerImport $import): RedirectResponse
    {
        Gate::authorize('delete', $import);

        DB::transaction(function () use ($import): void {
            if ($import->helperTask?->canCancel()) {
                $this->queue->cancel($import->helperTask);
            }

            $import->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('career_import.ended')]);

        return to_route('career-profile.show');
    }

    private function done(string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return to_route('career-imports.show');
    }
}
