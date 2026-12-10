<?php

namespace App\Services\Cleaning;

use App\Models\CleaningAssignment;
use App\Models\CleaningTask;
use App\Models\Employee;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The store manager's plan: who is supposed to do which task this period.
 *
 * Advisory by design. Nothing here is ever consulted before allowing a task to
 * be completed — the grid says "you were meant to", not "only you may". That is
 * what lets the difference between the plan and what happened stay visible
 * instead of being argued with at the moment of work.
 *
 * The grid is one screen for every frequency. The client's spreadsheet split
 * daily, weekly and monthly across three sheets because a sheet cannot work out
 * which period a row belongs to; this module always could, so the split would
 * be copying a workaround rather than a requirement.
 */
class CleaningAssignmentService
{
    public function __construct(private readonly CleaningScheduleService $schedule)
    {
    }

    /**
     * The whole grid for a date: the tasks due, the store's employees, and who
     * is against what.
     *
     * When a task has no assignment saved for its period yet, the previous
     * period's is offered as a SUGGESTION — returned, not written. A manager
     * filling 16 tasks against 12 employees from scratch every evening would go
     * back to the spreadsheet by the second week; one who edits three cells
     * will not. Nothing is stored until he saves, so an untouched suggestion
     * never becomes a record of a plan that was never made.
     *
     * @return array{date:string, store_id:int, employees:array, tasks:array}
     */
    public function grid(int $storeId, CarbonInterface $date): array
    {
        $date  = $date->copy()->startOfDay();
        $tasks = $this->dueTasks($storeId, $date);

        $saved    = $this->savedFor($storeId, $tasks, $date);
        $previous = $this->previousFor($storeId, $tasks, $date);

        $rows = $tasks->map(function (CleaningTask $task) use ($date, $saved, $previous) {
            [$start, $end] = $this->schedule->periodBounds($task, $date);

            $own      = $saved[$task->id] ?? [];
            $isCopy   = empty($own) && ! empty($previous[$task->id]['ids'] ?? []);
            $employees = $isCopy ? $previous[$task->id]['ids'] : $own;

            return [
                'task_id'      => $task->id,
                'name'         => $task->name,
                'frequency'    => $task->frequency,
                'weight'       => $task->weight,
                'period'       => [$start->toDateString(), $end->toDateString()],
                'employee_ids' => array_values($employees),
                // So the client can say "copied from <date> — edit what changed"
                // and the manager knows he is looking at a suggestion.
                'copied_from'  => $isCopy ? $previous[$task->id]['from'] : null,
            ];
        })->values()->all();

        return [
            'date'      => $date->toDateString(),
            'store_id'  => $storeId,
            'employees' => $this->employees($storeId),
            'tasks'     => $rows,
        ];
    }

    /**
     * Save the grid: the given employees become the assignment for each task's
     * period, replacing whatever was there.
     *
     * A task left out of the payload is left alone. Clearing one is done by
     * sending it with an empty list, which is a different act from not
     * mentioning it — the client's "Clear all" sends every task explicitly.
     *
     * @param  array<int, int[]>  $byTask  task id => employee ids
     */
    public function save(int $storeId, CarbonInterface $date, array $byTask, ?int $userId): void
    {
        $date  = $date->copy()->startOfDay();
        $tasks = $this->dueTasks($storeId, $date)->keyBy('id');

        $valid = Employee::query()
            ->where('store_id', $storeId)
            ->pluck('id')
            ->all();

        DB::transaction(function () use ($byTask, $tasks, $storeId, $date, $userId, $valid) {
            foreach ($byTask as $taskId => $employeeIds) {
                $task = $tasks->get((int) $taskId);
                if (! $task) {
                    continue;   // not due on this date for this store
                }

                [$start] = $this->schedule->periodBounds($task, $date);

                // Only this store's own people. An id from elsewhere is dropped
                // rather than refused: the grid is a plan, and failing the whole
                // save over one stale row would lose the rest of the evening's
                // work.
                $employeeIds = array_values(array_unique(array_intersect(
                    array_map('intval', (array) $employeeIds),
                    $valid
                )));

                CleaningAssignment::query()
                    ->where('cleaning_task_id', $task->id)
                    ->where('store_id', $storeId)
                    ->whereDate('period_start', $start->toDateString())
                    ->delete();

                foreach ($employeeIds as $employeeId) {
                    CleaningAssignment::create([
                        'cleaning_task_id'    => $task->id,
                        'store_id'            => $storeId,
                        'period_start'        => $start->toDateString(),
                        'employee_id'         => $employeeId,
                        'assigned_by_user_id' => $userId,
                    ]);
                }
            }
        });
    }

    /**
     * The grid as CSV rows, shaped like the sheet the client already sends his
     * shift: tasks down, employees across, an X where the dot was.
     *
     * One column the spreadsheet does not have — Frequency — because the three
     * sheets became one screen and something has to tell them apart.
     *
     * @return array<int, array<int, string>>
     */
    public function csvRows(int $storeId, CarbonInterface $date): array
    {
        $grid      = $this->grid($storeId, $date);
        $employees = $grid['employees'];

        $rows = [[
            'Cleaning Assignments - ' . $grid['date'],
        ], []];

        $rows[] = array_merge(
            ['Task', 'Frequency'],
            array_map(fn ($e) => $e['name'], $employees)
        );

        foreach ($grid['tasks'] as $task) {
            $rows[] = array_merge(
                [$task['name'], ucfirst($task['frequency'])],
                array_map(
                    fn ($e) => in_array($e['id'], $task['employee_ids'], true) ? 'X' : '',
                    $employees
                )
            );
        }

        return $rows;
    }

    // ── internals ──

    /** @return Collection<int, CleaningTask> */
    private function dueTasks(int $storeId, CarbonInterface $date): Collection
    {
        return CleaningTask::query()
            ->whereHas('stores', fn ($q) => $q->where('stores.id', $storeId))
            ->get()
            ->filter(fn (CleaningTask $t) => $this->schedule->isDueOnDate($t, $date))
            ->values();
    }

    /** @return array<int, array{id:int, name:string}> */
    private function employees(int $storeId): array
    {
        return Employee::query()
            ->where('store_id', $storeId)
            ->where('active', true)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->map(fn (Employee $e) => ['id' => (int) $e->id, 'name' => $e->full_name])
            ->values()
            ->all();
    }

    /**
     * What is already saved for each task's own period.
     *
     * @param  Collection<int, CleaningTask>  $tasks
     * @return array<int, int[]>
     */
    private function savedFor(int $storeId, Collection $tasks, CarbonInterface $date): array
    {
        if ($tasks->isEmpty()) {
            return [];
        }

        $starts = $tasks->mapWithKeys(fn (CleaningTask $t) => [
            $t->id => $this->schedule->periodBounds($t, $date)[0]->toDateString(),
        ])->all();

        return $this->fetch($storeId, $starts);
    }

    /**
     * The same, one period back — a daily task looks at yesterday, a weekly one
     * at last week, a monthly one at last month. Each frequency copies from its
     * own previous period, not from "yesterday" for everything.
     *
     * @param  Collection<int, CleaningTask>  $tasks
     * @return array<int, array{ids:int[], from:string}>
     */
    private function previousFor(int $storeId, Collection $tasks, CarbonInterface $date): array
    {
        if ($tasks->isEmpty()) {
            return [];
        }

        $starts = [];
        foreach ($tasks as $task) {
            [$start] = $this->schedule->periodBounds($task, $date);
            // One day before this period begins falls inside the previous one,
            // whatever its length.
            [$prevStart] = $this->schedule->periodBounds($task, $start->copy()->subDay());
            $starts[$task->id] = $prevStart->toDateString();
        }

        $found = $this->fetch($storeId, $starts);

        $out = [];
        foreach ($starts as $taskId => $from) {
            if (! empty($found[$taskId])) {
                $out[$taskId] = ['ids' => $found[$taskId], 'from' => $from];
            }
        }

        return $out;
    }

    /**
     * One query for a set of (task, period start) pairs.
     *
     * @param  array<int, string>  $starts  task id => period start
     * @return array<int, int[]>
     */
    private function fetch(int $storeId, array $starts): array
    {
        if (empty($starts)) {
            return [];
        }

        $rows = CleaningAssignment::query()
            ->where('store_id', $storeId)
            ->where(function ($q) use ($starts) {
                foreach ($starts as $taskId => $start) {
                    $q->orWhere(fn ($w) => $w
                        ->where('cleaning_task_id', $taskId)
                        ->whereDate('period_start', $start));
                }
            })
            ->orderBy('id')
            ->get(['cleaning_task_id', 'employee_id']);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->cleaning_task_id][] = (int) $row->employee_id;
        }

        return $out;
    }
}
