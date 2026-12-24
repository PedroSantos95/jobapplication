<?php

namespace App\Http\Controllers\Helper;

use App\Enums\AiProvider;
use App\Enums\HelperCapability;
use App\Enums\HelperTaskState;
use App\HelperTasks\HelperTaskQueue;
use App\Http\Controllers\Controller;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Support\LinkedInIntegration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * What the desktop helper can do with tasks. `contracts/README.md` is the
 * contract. A 409 always means: stop working on this task.
 */
class TaskController extends Controller
{
    /** No plan has a limit longer than a month. */
    private const int MAX_RESUMES_IN = 32 * 86400;

    public function __construct(private HelperTaskQueue $queue, private LinkedInIntegration $linkedIn) {}

    public function next(Request $request): JsonResponse
    {
        $data = $request->validate([
            'capabilities' => ['present', 'array', 'list'],
            'capabilities.*' => ['string'],
            'versions' => ['present', 'array'],
            'versions.*' => ['array', 'list'],
            'versions.*.*' => ['integer'],
            'ai' => ['sometimes', 'array'],
            'ai.*' => ['string'],
            'paused' => ['sometimes', 'boolean'],
        ]);
        $helper = $this->helper($request);
        $helper->is_paused = $data['paused'] ?? false;
        $helper->save();
        $latest = $helper->newerVersion();
        $update = $latest === null ? [] : ['latest_version' => $latest];

        if ($helper->isOutdated()) {
            return response()->json(['error_code' => 'helper_outdated', ...$update], 426);
        }

        // A newer helper may know capabilities this app does not.
        $capabilities = array_values(array_filter(array_map(HelperCapability::tryFrom(...), $data['capabilities'])));
        $ais = isset($data['ai']) ? $helper->reportAi($data['ai']) : [AiProvider::Claude];
        $task = $helper->is_paused ? null : $this->queue->claim($helper, $capabilities, $data['versions'], $ais);

        return response()->json([...$update, 'task' => $task === null ? null : [
            'id' => $task->id,
            'type' => $task->type,
            'version' => $task->version,
            'capability' => $task->capability,
            'ai_provider' => $task->ai_provider,
            'attempt' => $task->attempts,
            'input' => $task->input,
            ...$this->lease($task),
        ]]);
    }

    public function renew(Request $request, HelperTask $task): JsonResponse
    {
        $held = $this->queue->renew($task, $this->helper($request), $this->attempt($request));

        return $held ? response()->json($this->lease($task)) : $this->refused($task);
    }

    public function startSubmission(Request $request, HelperTask $task): JsonResponse
    {
        $held = $this->queue->startSubmission($task, $this->helper($request), $this->attempt($request));

        return $held ? response()->json($this->lease($task)) : $this->refused($task);
    }

    public function keepPart(Request $request, HelperTask $task): JsonResponse
    {
        $attempt = $this->attempt($request);
        $request->validate(['part' => ['present']]);

        // As sent, like a result.
        $part = json_decode($request->getContent())->part ?? null;
        $kept = $this->queue->keepPart($task, $this->helper($request), $attempt, $part);

        return $this->outcome($task, $kept ? 200 : $this->refusal($task));
    }

    public function complete(Request $request, HelperTask $task): JsonResponse
    {
        $attempt = $this->attempt($request);
        $ai = $request->validate([
            'result' => ['present'],
            'provider' => ['nullable', 'string', 'max:32', 'regex:/^[a-z][a-z0-9_-]*$/D'],
            'model' => ['nullable', 'string', 'max:100', 'regex:/^[\w.:@\/\[\]-]+$/D'],
        ]);

        // The body as sent. The request input has blank texts and spaces
        // changed, and does not tell an empty object from an empty list.
        $result = json_decode($request->getContent())->result ?? null;

        if ($this->queue->complete($task, $this->helper($request), $attempt, $result, Arr::only($ai, ['provider', 'model']))) {
            return $this->outcome($task, 200);
        }

        return $this->outcome($task, $this->refusal($task));
    }

    public function stop(Request $request, HelperTask $task): JsonResponse
    {
        $attempt = $this->attempt($request);
        $data = $request->validate([
            'state' => ['required', Rule::in([
                HelperTaskState::Queued->value,
                HelperTaskState::Failed->value,
                HelperTaskState::WaitingForUser->value,
            ])],
            // A code and never a message, which could quote personal data.
            'error_code' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/D'],
            // The two clocks may differ, so it counts from now.
            'resumes_in' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_RESUMES_IN],
        ]);

        $stopped = $this->queue->stop(
            $task,
            $this->helper($request),
            $attempt,
            HelperTaskState::from($data['state']),
            $data['error_code'],
            $data['resumes_in'] ?? null,
        );

        return $stopped ? $this->outcome($task, 200) : $this->refused($task);
    }

    private function helper(Request $request): Helper
    {
        return $request->attributes->get('helper');
    }

    private function attempt(Request $request): int
    {
        return (int) $request->validate(['attempt' => ['required', 'integer', 'min:1']])['attempt'];
    }

    /**
     * @return array{lease_seconds: int, lease_expires_at: string|null, linkedin_enabled: bool}
     */
    private function lease(HelperTask $task): array
    {
        return [
            'lease_seconds' => (int) config('helper.lease_seconds'),
            'lease_expires_at' => $task->lease_expires_at?->toJSON(),
            'linkedin_enabled' => $this->linkedIn->isOn(),
        ];
    }

    private function refused(HelperTask $task): JsonResponse
    {
        return $this->outcome($task, 409);
    }

    private function refusal(HelperTask $task): int
    {
        return $task->error_code === 'invalid_result' ? 422 : 409;
    }

    private function outcome(HelperTask $task, int $status): JsonResponse
    {
        return response()->json(['state' => $task->state, 'error_code' => $task->error_code], $status);
    }
}
