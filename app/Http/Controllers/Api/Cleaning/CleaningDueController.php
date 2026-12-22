<?php

namespace App\Http\Controllers\Api\Cleaning;

use App\Http\Controllers\Controller;
use App\Models\CleaningCompletion;
use App\Models\CleaningTask;
use App\Models\Employee;
use App\Models\Store;
use App\Services\Cleaning\CleaningCompletionService;
use App\Services\Cleaning\CleaningDueService;
use App\Services\Media\AttachmentUploader;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CleaningDueController extends Controller
{
    public function __construct(
        private readonly CleaningDueService $due,
        private readonly CleaningCompletionService $completion,
    ) {
    }

    /** GET /cleaning/stores/{store_id}/dates/{date}/due */
    public function dueOnDate(Request $request, string $store_id, string $date): JsonResponse
    {
        $storeId = $this->resolveStore($request, $store_id);

        return response()->json([
            'store_id'  => $storeId,
            'date'      => $date,
            'items'     => $this->due->dueForStoreOnDate($storeId, Carbon::parse($date)),
            'employees' => $this->employees($storeId),
        ]);
    }

    /** GET /cleaning/stores/{store_id}/due-range?from=&to= */
    public function dueRange(Request $request, string $store_id): JsonResponse
    {
        $storeId = $this->resolveStore($request, $store_id);
        $v = $request->validate([
            'from' => ['required', 'date'],
            'to'   => ['required', 'date', 'after_or_equal:from'],
        ]);

        return response()->json([
            'store_id' => $storeId,
            'from'     => $v['from'],
            'to'       => $v['to'],
            'days'     => $this->due->dueRange($storeId, Carbon::parse($v['from']), Carbon::parse($v['to'])),
        ]);
    }

    /** POST /cleaning/stores/{store_id}/tasks/{task}/complete */
    public function complete(Request $request, string $store_id, CleaningTask $task): JsonResponse
    {
        $storeId = $this->resolveStore($request, $store_id);
        $this->assertTaskInStore($task, $storeId);

        $v = $request->validate([
            'date'           => ['nullable', 'date'],
            'employee_ids'   => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', 'exists:employees,id'],
            'note'           => ['nullable', 'string'],
            // Photos AND videos now. The ceiling comes from the runtime
            // settings, so the client raises or lowers it himself.
            'photos'         => ['nullable', 'array'],
            'photos.*'       => AttachmentUploader::fileRules(),
        ]);

        $completion = $this->completion->complete(
            $task,
            $storeId,
            isset($v['date']) ? Carbon::parse($v['date']) : now(),
            $v['employee_ids'],
            $v['note'] ?? null,
            $request->file('photos') ?? [],
            $request->user()?->id,
        );

        return response()->json(['data' => $completion]);
    }

    /**
     * POST /cleaning/stores/{store_id}/tasks/{task}/not-done
     *
     * The manager declares that this task will not be done this period, and why.
     * Available while the task is still open — the client asked for that: a
     * manager who knows on Monday that the oven is out should not have to wait
     * for the deadline to say so.
     */
    public function notDone(Request $request, string $store_id, CleaningTask $task): JsonResponse
    {
        $storeId = $this->resolveStore($request, $store_id);
        $this->assertTaskInStore($task, $storeId);

        $v = $request->validate([
            'date'        => ['nullable', 'date'],
            'reason_code' => ['required', 'string', Rule::in(CleaningCompletion::REASONS)],
            'reason_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $completion = $this->completion->declareNotDone(
            $task,
            $storeId,
            isset($v['date']) ? Carbon::parse($v['date']) : now(),
            $v['reason_code'],
            $v['reason_note'] ?? null,
            $request->user()?->id,
        );

        return response()->json(['data' => $completion]);
    }

    /** POST /cleaning/stores/{store_id}/tasks/{task}/uncomplete */
    public function uncomplete(Request $request, string $store_id, CleaningTask $task): JsonResponse
    {
        $storeId = $this->resolveStore($request, $store_id);
        $this->assertTaskInStore($task, $storeId);

        $v = $request->validate(['date' => ['nullable', 'date']]);
        $this->completion->uncomplete($task, $storeId, isset($v['date']) ? Carbon::parse($v['date']) : now());

        return response()->json(['uncompleted' => true]);
    }

    /** GET /cleaning/stores/{store_id}/tasks/{task}/history?from=&to= */
    /**
     * GET /cleaning/stores/{store_id}/tasks/{task}
     *
     * The whole task record for a store that runs it: what the due row shows,
     * plus the schedule rule and the reference link. The store-scoped twin of
     * CleaningTaskController@show, which is head office's.
     *
     * Two guards, and neither is ours to argue with: resolveStore() refuses a
     * store this user does not hold, and assertTaskInStore() refuses a task
     * that does not run there. A manager cannot read another store's catalog
     * by guessing an id.
     */
    public function showForStore(Request $request, string $store_id, CleaningTask $task): JsonResponse
    {
        $storeId = $this->resolveStore($request, $store_id);
        $this->assertTaskInStore($task, $storeId);

        return response()->json([
            'data' => $task,
            'last_completion' => $this->lastCompletionFor($task, $storeId),
        ]);
    }

    /**
     * The most recent thing logged against this task AT THIS STORE — done or
     * "can't do" — so the details panel can answer "who pressed the button?".
     *
     * Scoped to the store on purpose: the same task runs at many stores, and a
     * manager must not see another store's record. Null when nothing is logged.
     *
     * @return array<string, mixed>|null
     */
    private function lastCompletionFor(CleaningTask $task, int $storeId): ?array
    {
        $c = CleaningCompletion::query()
            ->with(['completedBy:id,name', 'employees:id,first_name,last_name'])
            ->where('cleaning_task_id', $task->id)
            ->where('store_id', $storeId)
            // period_start, not created_at: re-logging an old period must not
            // jump ahead of a newer one.
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->first();

        if (! $c) {
            return null;
        }

        $isDone = $c->state === 'done';

        return [
            'state'        => $c->state,
            'period'       => [$c->period_start->toDateString(), $c->period_end->toDateString()],
            'done_at'      => $isDone ? $c->completed_at?->toIso8601String() : null,
            'done_by'      => $isDone
                ? $c->employees->map(fn ($e) => trim("{$e->first_name} {$e->last_name}"))->values()
                : collect(),
            'recorded_by'  => $c->completedBy
                ? ['id' => $c->completedBy->id, 'name' => $c->completedBy->name]
                : null,
            'note'         => $isDone ? $c->note : null,
            'reason_code'  => $isDone ? null : $c->reason_code,
            'reason_note'  => $isDone ? null : $c->reason_note,
        ];
    }

    public function history(Request $request, string $store_id, CleaningTask $task): JsonResponse
    {
        $storeId = $this->resolveStore($request, $store_id);
        $this->assertTaskInStore($task, $storeId);

        $to = $request->query('to') ? Carbon::parse($request->query('to')) : now();
        // Default the start to the task's anchor so all past periods are covered.
        $from = $request->query('from')
            ? Carbon::parse($request->query('from'))
            : ($task->starts_at ? $task->starts_at->copy() : $to->copy()->subDays(60));

        return response()->json([
            'data' => $this->due->historyForTask($task, $storeId, $from, $to),
        ]);
    }

    // ── helpers ──

    private function resolveStore(Request $request, string $store_id): int
    {
        $realStoreId = Store::idFromNumber($store_id);
        abort_if($realStoreId === null, 404, 'Store not found.');

        $user = $request->user();
        if ($user && !$user->canAccessStoreId($realStoreId)) {
            abort(403, 'You cannot access this store.');
        }

        return $realStoreId;
    }

    private function assertTaskInStore(CleaningTask $task, int $storeId): void
    {
        abort_unless($task->stores()->where('stores.id', $storeId)->exists(), 404, 'Task not assigned to this store.');
    }

    private function employees(int $storeId): \Illuminate\Support\Collection
    {
        return Employee::query()
            ->where('store_id', $storeId)
            ->where('active', true)
            ->get()
            ->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->full_name])
            ->values();
    }
}
