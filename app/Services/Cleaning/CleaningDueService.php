<?php

namespace App\Services\Cleaning;

use App\Models\CleaningCompletion;
use App\Models\CleaningTask;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Computes "what's due for a store on a date" + each item's status
 * (done / pending / overdue) by evaluating the rule and checking completions.
 * Nothing here is stored — it's always current.
 */
class CleaningDueService
{
    public function __construct(private readonly CleaningScheduleService $schedule)
    {
    }

    public function dueForStoreOnDate(int $storeId, CarbonInterface $date): Collection
    {
        $date = $date->copy()->startOfDay();

        $tasks = CleaningTask::query()
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $storeId))
            ->get();

        $due = $tasks
            ->filter(fn (CleaningTask $t) => $this->schedule->isDueOnDate($t, $date))
            ->values();

        // Load every completion these tasks need in TWO queries rather than two
        // per task: one for this period's rows, one for the historical counts.
        // Both are keyed by task id and handed to itemFor().
        $taskIds = $due->pluck('id')->all();
        $periodStarts = $due->mapWithKeys(fn (CleaningTask $t) => [
            $t->id => $this->schedule->periodBounds($t, $date)[0]->toDateString(),
        ])->all();

        $current = $this->currentCompletions($storeId, $taskIds, $periodStarts);
        $counts  = $this->completionCounts($storeId, $taskIds);

        return $due
            ->map(fn (CleaningTask $t) => $this->itemFor(
                $t,
                $date,
                $current[$t->id] ?? null,
                (int) ($counts[$t->id] ?? 0),
            ))
            ->values();
    }

    /**
     * This period's completion for each task, in one query.
     *
     * `period_start` differs per task (a daily task's period is one day, a weekly
     * task's is a Tue–Mon week), so the pairs are OR'd rather than filtered by a
     * single date.
     *
     * @param  int[]  $taskIds
     * @param  array<int, string>  $periodStarts  task id => period start date
     * @return array<int, CleaningCompletion>
     */
    private function currentCompletions(int $storeId, array $taskIds, array $periodStarts): array
    {
        if (empty($taskIds)) {
            return [];
        }

        return CleaningCompletion::query()
            ->with(['employees:id,first_name,middle_name,last_name', 'attachments:id,cleaning_completion_id,path,kind,mime,thumbnail_path,size_bytes,duration_seconds,width,height,status,archived_at'])
            ->where('store_id', $storeId)
            ->whereIn('cleaning_task_id', $taskIds)
            ->where(function ($q) use ($periodStarts) {
                foreach ($periodStarts as $taskId => $start) {
                    $q->orWhere(fn ($w) => $w
                        ->where('cleaning_task_id', $taskId)
                        ->whereDate('period_start', $start));
                }
            })
            ->get()
            ->keyBy('cleaning_task_id')
            ->all();
    }

    /**
     * How many completions each task has ever had, in one grouped query.
     *
     * This is what `has_history` is built from. The client used to call
     * /tasks/{task}/history once per task just to find out whether the history
     * icon should be rendered — N requests, each one deriving a full history
     * payload (completions plus computed overdue periods) to answer a boolean.
     *
     * @param  int[]  $taskIds
     * @return array<int, int>
     */
    private function completionCounts(int $storeId, array $taskIds): array
    {
        if (empty($taskIds)) {
            return [];
        }

        return CleaningCompletion::query()
            ->selectRaw('cleaning_task_id, COUNT(*) as aggregate')
            ->where('store_id', $storeId)
            ->whereIn('cleaning_task_id', $taskIds)
            ->groupBy('cleaning_task_id')
            ->pluck('aggregate', 'cleaning_task_id')
            ->all();
    }

    /**
     * History for one task+store: every real completion (always shown) plus
     * derived "overdue" periods within [from, to]. Ordered newest first.
     */
    public function historyForTask(CleaningTask $task, int $storeId, CarbonInterface $from, CarbonInterface $to): array
    {
        $byPeriod = [];

        // 1) real completions — always included, regardless of date
        $completions = CleaningCompletion::query()
            ->with(['employees:id,first_name,middle_name,last_name', 'attachments:id,cleaning_completion_id,path,kind,mime,thumbnail_path,size_bytes,duration_seconds,width,height,status,archived_at'])
            ->where('cleaning_task_id', $task->id)
            ->where('store_id', $storeId)
            ->get();

        foreach ($completions as $c) {
            $key      = $c->period_start->toDateString();
            $deadline = $this->deadlineFor($task, $c->period_end, $c);
            $status   = $this->status($c, $c->period_end, $task);

            $byPeriod[$key] = [
                'task_id'   => $task->id,
                'label'     => $task->name,
                'frequency' => $task->frequency,
                'period'    => [$key, $c->period_end->toDateString()],
                'status'    => $status,
                'due_time'  => $task->dueTimeShort(),
                'due_at'    => $deadline->toIso8601String(),
                'is_late'   => $status === 'done_late',
                'done_at'   => $c->completed_at?->toIso8601String(),
                'done_by'   => $c->employees->map(fn ($e) => trim("{$e->first_name} {$e->last_name}"))->values(),
                'has_photo' => $c->attachments->isNotEmpty(),
                'photos'    => $this->photoUrls($c),
                'media'     => $this->mediaFor($c),
                'note'      => $c->note,
            ];
        }

        // 2) derive missed (overdue) periods across the range that have no completion
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            if (!$this->schedule->isDueOnDate($task, $d)) {
                continue;
            }
            [$ps, $pe] = $this->schedule->periodBounds($task, $d);
            $key = $ps->toDateString();
            if (isset($byPeriod[$key])) {
                continue;
            }
            // Same deadline the due list uses, so a period cannot read as
            // overdue in one view and pending in the other.
            $deadline = $task->deadlineFor($pe);

            if ($deadline->lt(now())) {
                $byPeriod[$key] = [
                    'task_id'   => $task->id,
                    'label'     => $task->name,
                    'frequency' => $task->frequency,
                    'period'    => [$key, $pe->toDateString()],
                    'status'    => 'overdue',
                    'due_time'  => $task->dueTimeShort(),
                    'due_at'    => $deadline->toIso8601String(),
                    'is_late'   => false,
                    'done_at'   => null,
                    'done_by'   => [],
                    'has_photo' => false,
                    'photos'    => [],
                    'media'     => [],
                    'note'      => null,
                ];
            }
        }

        return collect($byPeriod)
            ->sortByDesc(fn ($i) => $i['period'][0])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{date:string, items:array}>
     */
    public function dueRange(int $storeId, CarbonInterface $from, CarbonInterface $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();

        $days = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $days[] = [
                'date'  => $d->toDateString(),
                'items' => $this->dueForStoreOnDate($storeId, $d)->all(),
            ];
        }

        return $days;
    }

    /**
     * One row of the due list. Both completion lookups are passed in already
     * loaded — this method runs no queries, so the list costs a fixed number of
     * queries regardless of how many tasks a store has.
     */
    private function itemFor(
        CleaningTask $task,
        Carbon $date,
        ?CleaningCompletion $completion,
        int $completionsCount,
    ): array {
        [$periodStart, $periodEnd] = $this->schedule->periodBounds($task, $date);

        $status   = $this->status($completion, $periodEnd, $task);
        $deadline = $this->deadlineFor($task, $periodEnd, $completion);

        return [
            'task_id'        => $task->id,
            'label'          => $task->name,
            'description'    => $task->description,
            'frequency'      => $task->frequency,
            'weight'         => $task->weight,
            'photo_required' => (bool) $task->photo_required,
            'period'         => [$periodStart->toDateString(), $periodEnd->toDateString()],
            'status'         => $status,

            // The clock side of the task. `due_time` is what the client set on
            // the task (null = none); `due_at` is the actual moment this
            // period's work stops being on time; `is_late` saves the client
            // from comparing two timestamps to colour one badge.
            'due_time'       => $task->dueTimeShort(),
            'due_at'         => $deadline->toIso8601String(),
            'is_late'        => $status === 'done_late',
            'completion_id'  => $completion?->id,
            'done_at'        => $completion?->completed_at?->toIso8601String(),
            'done_by'        => $completion
                ? $completion->employees->map(fn ($e) => trim("{$e->first_name} {$e->last_name}"))->values()
                : [],
            'has_photo'      => $completion ? $completion->attachments->isNotEmpty() : false,
            'photos'         => $completion ? $this->photoUrls($completion) : [],
            'media'          => $completion ? $this->mediaFor($completion) : [],
            'note'           => $completion?->note,

            // Lets the client decide whether to offer the history view WITHOUT
            // calling /tasks/{task}/history for every task just to find out.
            //
            // NOTE the precise meaning: this counts recorded completions. The
            // history endpoint additionally derives "overdue" periods, which have
            // no row anywhere — so a task never completed but overdue for weeks
            // reports has_history = false while /history would still return
            // entries for it. `started_at_or_before_period` is included so a
            // client that wants "is there anything to look at" can widen the test
            // without another request.
            'has_history'                => $completionsCount > 0,
            'completions_count'          => $completionsCount,
            'started_at_or_before_period' => $task->starts_at
                ? $task->starts_at->copy()->startOfDay()->lte($periodStart)
                : false,
        ];
    }

    /**
     * Relative public URLs for a completion's photos. Relative (not absolute) so
     * the browser resolves them against the serving origin (works on any port /
     * host without depending on APP_URL).
     */
    private function photoUrls(CleaningCompletion $c): array
    {
        return $c->attachments
            ->map(fn ($a) => '/storage/' . ltrim((string) $a->path, '/'))
            ->values()
            ->all();
    }

    /**
     * The same attachments with everything a client needs to render them —
     * image or video, ready or still compressing, archived or not.
     *
     * `photos` above is kept beside this one on purpose: it is what the current
     * frontend reads, and silently changing an array of strings into an array
     * of objects would break it on deploy. New screens read `media`.
     *
     * @return array<int, array<string,mixed>>
     */
    private function mediaFor(CleaningCompletion $c): array
    {
        return $c->attachments->map(fn ($a) => $a->toApiArray())->values()->all();
    }

    /**
     * done · done_late · pending · overdue
     *
     * The deadline is the task's own (CleaningTask::deadlineFor) — the due_time
     * when it has one, the end of the period's last day when it does not. A
     * task due "by 10:00" is therefore overdue at 10:01 that morning, not after
     * midnight, which is the whole point: a warning that arrives once the shift
     * has gone home warns nobody.
     *
     * `done_late` is still DONE. Refusing or hiding a late completion would
     * record "not cleaned" for a store that cleaned, so it is reported, not
     * punished — the same rule CleaningCompletionLookup::anyLate() follows.
     */
    private function status(?CleaningCompletion $completion, Carbon $periodEnd, CleaningTask $task): string
    {
        $deadline = $this->deadlineFor($task, $periodEnd, $completion);

        if ($completion) {
            return $completion->completed_at && $completion->completed_at->gt($deadline)
                ? 'done_late'
                : 'done';
        }

        return $deadline->lt(now()) ? 'overdue' : 'pending';
    }

    /**
     * The deadline to judge one period by.
     *
     * For a completion already on record, the frozen `due_at` wins: it is the
     * deadline that actually applied when the work was logged. Changing the
     * task's due_time afterwards must never turn yesterday's on-time work into
     * a late entry in a report the store has already been given.
     */
    private function deadlineFor(CleaningTask $task, Carbon $periodEnd, ?CleaningCompletion $completion = null): Carbon
    {
        if ($completion?->due_at) {
            return $completion->due_at->copy();
        }

        return $task->deadlineFor($periodEnd);
    }
}
