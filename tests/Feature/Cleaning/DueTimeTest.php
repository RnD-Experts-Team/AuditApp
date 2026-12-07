<?php

use App\Models\CleaningTask;
use App\Models\Employee;
use App\Models\Store;
use App\Services\Cleaning\CleaningCompletionService;
use App\Services\Cleaning\CleaningDueService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * The client's ask: a task may carry a time it must be finished by, he decides
 * which tasks have one, and the time has to actually mean something — until now
 * due_time was stored and never read.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();

    Store::create(['id' => 904, 'store' => '904']);
    Employee::create([
        'id' => 9040, 'first_name' => 'Omar', 'last_name' => 'N', 'store_id' => 904, 'active' => true,
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function dueTask(?string $dueTime, string $frequency = 'daily'): CleaningTask
{
    $task = CleaningTask::create([
        'name'           => 'Fryer',
        'weight'         => 10,
        'photo_required' => false,
        'frequency'      => $frequency,
        'interval'       => 1,
        'starts_at'      => '2026-01-01',
        'due_time'       => $dueTime,
    ]);

    $task->stores()->sync([904]);

    return $task;
}

/** The one row for this task today. */
function todayItem(CleaningTask $task): array
{
    return app(CleaningDueService::class)
        ->dueForStoreOnDate(904, Carbon::now())
        ->firstWhere('task_id', $task->id);
}

function completeNow(CleaningTask $task): void
{
    app(CleaningCompletionService::class)->complete($task, 904, Carbon::now(), [9040], null, [], null);
}

// ── a task with no due time must behave exactly as it always did ──

it('leaves a task without a due time pending until the end of its day', function () {
    $task = dueTask(null);

    Carbon::setTestNow('2026-06-10 23:30:00');

    expect(todayItem($task)['status'])->toBe('pending')
        ->and(todayItem($task)['due_time'])->toBeNull();
});

it('marks a task without a due time overdue only after its day is over', function () {
    $task = dueTask(null);

    Carbon::setTestNow('2026-06-10 12:00:00');
    $periodDay = Carbon::parse('2026-06-09');

    $item = app(CleaningDueService::class)
        ->dueForStoreOnDate(904, $periodDay)
        ->firstWhere('task_id', $task->id);

    expect($item['status'])->toBe('overdue');
});

// ── a task WITH a due time ──

it('is still pending one minute before the due time', function () {
    $task = dueTask('10:00');
    Carbon::setTestNow('2026-06-10 09:59:00');

    expect(todayItem($task)['status'])->toBe('pending');
});

it('is overdue one minute after the due time, not after midnight', function () {
    $task = dueTask('10:00');
    Carbon::setTestNow('2026-06-10 10:01:00');

    $item = todayItem($task);

    // The whole point: before this change the store had until 23:59.
    expect($item['status'])->toBe('overdue')
        ->and($item['due_time'])->toBe('10:00')
        ->and($item['due_at'])->toContain('10:00:00');
});

it('records work finished before the due time as done', function () {
    $task = dueTask('10:00');
    Carbon::setTestNow('2026-06-10 09:30:00');

    completeNow($task);

    $item = todayItem($task);

    expect($item['status'])->toBe('done')
        ->and($item['is_late'])->toBeFalse();
});

it('records work finished after the due time as done_late — done, not refused', function () {
    $task = dueTask('10:00');
    Carbon::setTestNow('2026-06-10 10:45:00');

    completeNow($task);

    $item = todayItem($task);

    expect($item['status'])->toBe('done_late')
        ->and($item['is_late'])->toBeTrue()
        // It is still a completion: the store cleaned, and the record says so.
        ->and($item['completion_id'])->not->toBeNull()
        ->and($item['done_by'])->toHaveCount(1);
});

// ── the frozen deadline ──

it('freezes the deadline on the completion when the work is logged', function () {
    $task = dueTask('10:00');
    Carbon::setTestNow('2026-06-10 09:00:00');

    completeNow($task);

    $completion = $task->completions()->first();

    expect($completion->due_at)->not->toBeNull()
        ->and($completion->due_at->format('Y-m-d H:i'))->toBe('2026-06-10 10:00')
        ->and($completion->isLate())->toBeFalse();
});

it('does not re-judge past work when the due time is changed later', function () {
    $task = dueTask('14:00');

    // Done at 13:00 — comfortably on time against the 14:00 rule.
    Carbon::setTestNow('2026-06-10 13:00:00');
    completeNow($task);
    expect(todayItem($task)['status'])->toBe('done');

    // The client tightens the rule afterwards.
    $task->update(['due_time' => '10:00']);

    // Yesterday's on-time work must stay on time: a report already given to
    // the store cannot quietly change its numbers.
    expect(todayItem($task->fresh())['status'])->toBe('done')
        ->and($task->completions()->first()->isLate())->toBeFalse();
});

it('applies a newly set due time to the next period, though', function () {
    $task = dueTask('14:00');

    Carbon::setTestNow('2026-06-10 13:00:00');
    completeNow($task);

    $task->update(['due_time' => '10:00']);

    // A different day, nothing logged yet: the new rule is in force.
    Carbon::setTestNow('2026-06-11 10:30:00');

    expect(todayItem($task->fresh())['status'])->toBe('overdue');
});

// ── weekly: the deadline lands on the period's last day ──

it('puts a weekly task deadline on the last day of its accounting week', function () {
    $task = dueTask('10:00', 'weekly');
    Carbon::setTestNow('2026-06-10 23:00:00');

    $item = todayItem($task);

    // Mid-week at 23:00 is nowhere near the week's end, so still pending
    // even though the clock is past 10:00 today.
    expect($item['status'])->toBe('pending')
        ->and($item['due_at'])->toContain('10:00:00');
});
