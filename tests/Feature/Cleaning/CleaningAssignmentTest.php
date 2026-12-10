<?php

use App\Http\Middleware\AuthTokenStoreScopeMiddleware;
use App\Models\CleaningAssignment;
use App\Models\CleaningTask;
use App\Models\Employee;
use App\Models\Store;
use App\Services\Cleaning\CleaningDueService;

/**
 * The grid that replaces the client's spreadsheet: who is SUPPOSED to do what.
 *
 * The point under test throughout is that it is advisory — it never stands
 * between an employee and a task — and that the manager is not made to fill it
 * from scratch every evening.
 */
beforeEach(function () {
    $this->withoutMiddleware(AuthTokenStoreScopeMiddleware::class);

    Store::create(['id' => 902, 'store' => '902']);
    Store::create(['id' => 903, 'store' => '903']);

    Employee::create(['id' => 51, 'first_name' => 'Nancy',  'last_name' => 'Horsly', 'store_id' => 902]);
    Employee::create(['id' => 52, 'first_name' => 'Talal',  'last_name' => 'Rkab',   'store_id' => 902]);
    Employee::create(['id' => 53, 'first_name' => 'Majon',  'last_name' => 'King',   'store_id' => 902]);
    // Another store's employee — must never land in 902's grid.
    Employee::create(['id' => 99, 'first_name' => 'Elsewhere', 'last_name' => 'Person', 'store_id' => 903]);

    $this->daily = CleaningTask::create(['name' => 'floors', 'weight' => 3, 'photo_required' => false,
        'frequency' => 'daily', 'interval' => 1, 'starts_at' => '2026-01-01']);
    $this->daily->stores()->attach(902);

    $this->weekly = CleaningTask::create(['name' => 'oven', 'weight' => 9, 'photo_required' => false,
        'frequency' => 'weekly', 'interval' => 1, 'starts_at' => '2026-01-01']);
    $this->weekly->stores()->attach(902);

    $this->today = now()->toDateString();
});

function saveGrid(array $tasks, ?string $date = null): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/api/cleaning/stores/902/assignments', array_filter([
        'date'  => $date,
        'tasks' => $tasks,
    ]));
}

it('returns the grid with the store own employees and the tasks due', function () {
    $response = $this->getJson("/api/cleaning/stores/902/assignments?date={$this->today}")->assertOk();

    $body = $response->json();

    expect(collect($body['employees'])->pluck('id')->all())->toBe([53, 51, 52])   // ordered by first name
        ->and(collect($body['tasks'])->pluck('task_id')->all())
        ->toContain($this->daily->id, $this->weekly->id);
});

it('saves the grid and reads it back', function () {
    saveGrid([
        ['task_id' => $this->daily->id,  'employee_ids' => [51, 52]],
        ['task_id' => $this->weekly->id, 'employee_ids' => [53]],
    ], $this->today)->assertOk();

    expect(CleaningAssignment::query()->count())->toBe(3);

    $tasks = collect($this->getJson("/api/cleaning/stores/902/assignments?date={$this->today}")->json('tasks'));

    expect($tasks->firstWhere('task_id', $this->daily->id)['employee_ids'])->toBe([51, 52])
        ->and($tasks->firstWhere('task_id', $this->weekly->id)['employee_ids'])->toBe([53]);
});

it('replaces the assignment rather than piling rows up', function () {
    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => [51, 52]]], $this->today)->assertOk();
    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => [53]]], $this->today)->assertOk();

    $rows = CleaningAssignment::query()->where('cleaning_task_id', $this->daily->id)->get();

    expect($rows)->toHaveCount(1)
        ->and((int) $rows->first()->employee_id)->toBe(53);
});

it('clears a task when sent an empty list', function () {
    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => [51]]], $this->today)->assertOk();
    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => []]], $this->today)->assertOk();

    expect(CleaningAssignment::query()->count())->toBe(0);
});

it('drops an employee who belongs to another store', function () {
    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => [51, 99]]], $this->today)->assertOk();

    expect(CleaningAssignment::query()->pluck('employee_id')->map('intval')->all())->toBe([51]);
});

it('suggests the previous period without writing it', function () {
    $yesterday = now()->subDay()->toDateString();

    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => [51, 52]]], $yesterday)->assertOk();

    expect(CleaningAssignment::query()->count())->toBe(2);

    $row = collect($this->getJson("/api/cleaning/stores/902/assignments?date={$this->today}")->json('tasks'))
        ->firstWhere('task_id', $this->daily->id);

    expect($row['employee_ids'])->toBe([51, 52])
        ->and($row['copied_from'])->toBe($yesterday)
        // A suggestion that is not saved must leave no record of a plan nobody made.
        ->and(CleaningAssignment::query()->count())->toBe(2);
});

it('stops suggesting once the period has its own assignment', function () {
    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => [51]]], now()->subDay()->toDateString())->assertOk();
    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => [53]]], $this->today)->assertOk();

    $row = collect($this->getJson("/api/cleaning/stores/902/assignments?date={$this->today}")->json('tasks'))
        ->firstWhere('task_id', $this->daily->id);

    expect($row['employee_ids'])->toBe([53])
        ->and($row['copied_from'])->toBeNull();
});

it('carries the assignment into the due list so the client can pre-fill', function () {
    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => [52]]], $this->today)->assertOk();

    $item = app(CleaningDueService::class)
        ->dueForStoreOnDate(902, now())
        ->firstWhere('task_id', $this->daily->id);

    expect($item['assigned_to'])->toBe([['id' => 52, 'name' => 'Talal Rkab']]);
});

it('never blocks someone else from completing the task', function () {
    saveGrid([['task_id' => $this->daily->id, 'employee_ids' => [52]]], $this->today)->assertOk();

    // Nancy does it, not Talal.
    $this->postJson("/api/cleaning/stores/902/tasks/{$this->daily->id}/complete", [
        'employee_ids' => [51],
    ])->assertOk();

    $item = app(CleaningDueService::class)
        ->dueForStoreOnDate(902, now())
        ->firstWhere('task_id', $this->daily->id);

    expect($item['status'])->toBe('done')
        ->and($item['done_by']->all())->toBe(['Nancy Horsly'])
        // And the plan is left standing — that is what makes the gap visible.
        ->and($item['assigned_to'])->toBe([['id' => 52, 'name' => 'Talal Rkab']]);
});

it('exports the sheet in the shape the client already sends his shift', function () {
    saveGrid([
        ['task_id' => $this->daily->id,  'employee_ids' => [53, 52]],
        ['task_id' => $this->weekly->id, 'employee_ids' => [51]],
    ], $this->today)->assertOk();

    $response = $this->get("/api/cleaning/stores/902/assignments/csv?date={$this->today}")->assertOk();

    $csv = ltrim($response->streamedContent(), "\xEF\xBB\xBF");

    // Parsed, not string-matched: a name with a space is legally quoted and
    // that is the writer's business, not this test's.
    $rows = array_values(array_filter(
        array_map(fn ($l) => str_getcsv($l, ',', '"', '\\'), explode("\n", str_replace("\r", '', $csv))),
        fn ($r) => $r !== [null] && $r !== ['']
    ));

    expect($rows[0][0])->toContain('Cleaning Assignments')
        ->and($rows[1])->toBe(['Task', 'Frequency', 'Majon King', 'Nancy Horsly', 'Talal Rkab'])
        ->and($rows)->toContain(['floors', 'Daily', 'X', '', 'X'])
        ->and($rows)->toContain(['oven', 'Weekly', '', 'X', '']);
});

it('ignores a task that is not due on that date', function () {
    $other = CleaningTask::create(['name' => 'walls', 'weight' => 1, 'photo_required' => false,
        'frequency' => 'monthly', 'interval' => 1, 'starts_at' => '2030-01-01']);
    $other->stores()->attach(902);

    saveGrid([['task_id' => $other->id, 'employee_ids' => [51]]], $this->today)->assertOk();

    expect(CleaningAssignment::query()->count())->toBe(0);
});
