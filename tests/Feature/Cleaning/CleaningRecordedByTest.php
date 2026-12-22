<?php

use App\Http\Middleware\AuthTokenStoreScopeMiddleware;
use App\Models\CleaningCompletion;
use App\Models\CleaningTask;
use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Models\UserStoreRole;

/**
 * Who pressed the button.
 *
 * The due list already names the employees who did the work. It never named
 * the person who put that on record — the manager. When an auditor disputes a
 * row, that is the name they need, and until now it existed only in the
 * database.
 */
beforeEach(function () {
    $this->withoutMiddleware(AuthTokenStoreScopeMiddleware::class);

    Store::create(['id' => 902, 'store' => '902']);
    $this->manager = User::create(['id' => 7, 'name' => 'Adler Morgan', 'email' => 'adler@example.com', 'password' => 'x']);
    // resolveStore() asks the user, not the token, whether it may touch 902.
    UserStoreRole::create(['user_id' => 7, 'store_id' => 902, 'role_name' => 'Store Manager', 'active' => true]);
    Employee::create(['id' => 51, 'first_name' => 'Naya', 'last_name' => 'Smith', 'store_id' => 902]);

    $this->task = CleaningTask::create(['name' => 'floors', 'weight' => 10, 'photo_required' => false,
        'frequency' => 'daily', 'interval' => 1, 'starts_at' => '2026-01-01']);
    $this->task->stores()->attach(902);

    $this->date = '2026-06-10';
});

function dueRow(string $date, int $taskId): ?array
{
    return collect(test()->getJson("/api/cleaning/stores/902/dates/{$date}/due")->assertOk()->json('items'))
        ->firstWhere('task_id', $taskId);
}

it('names the user who pressed Complete, beside the employees who did the work', function () {
    $this->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/complete", [
        'date' => $this->date, 'employee_ids' => [51],
    ])->assertOk();

    // The press is attributed to the signed-in user, so sign one in.
    CleaningCompletion::query()->update(['completed_by_user_id' => $this->manager->id]);

    $row = dueRow($this->date, $this->task->id);

    expect($row['done_by'])->toBe(['Naya Smith'])
        ->and($row['recorded_by'])->toBe(['id' => 7, 'name' => 'Adler Morgan']);
});

it('attributes the press to the signed-in user without being told to', function () {
    $this->actingAs($this->manager)
        ->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/complete", [
            'date' => $this->date, 'employee_ids' => [51],
        ])->assertOk();

    expect(dueRow($this->date, $this->task->id)['recorded_by'])
        ->toBe(['id' => 7, 'name' => 'Adler Morgan']);
});

it('names who declared a task not done, not only who completed one', function () {
    $this->actingAs($this->manager)
        ->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/not-done", [
            'date' => $this->date, 'reason_code' => 'equipment_down',
        ])->assertOk();

    $row = dueRow($this->date, $this->task->id);

    expect($row['status'])->toBe('not_done')
        ->and($row['recorded_by'])->toBe(['id' => 7, 'name' => 'Adler Morgan']);
});

it('reports null rather than guessing when the row carries no user', function () {
    $this->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/complete", [
        'date' => $this->date, 'employee_ids' => [51],
    ])->assertOk();

    CleaningCompletion::query()->update(['completed_by_user_id' => null]);

    expect(dueRow($this->date, $this->task->id)['recorded_by'])->toBeNull();
});

it('reports null when the user id points at nobody', function () {
    $this->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/complete", [
        'date' => $this->date, 'employee_ids' => [51],
    ])->assertOk();

    CleaningCompletion::query()->update(['completed_by_user_id' => 4242]);

    expect(dueRow($this->date, $this->task->id)['recorded_by'])->toBeNull();
});

it('carries the name on every past period in the history', function () {
    $this->actingAs($this->manager)
        ->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/complete", [
            'date' => $this->date, 'employee_ids' => [51],
        ])->assertOk();

    $rows = $this->getJson("/api/cleaning/stores/902/tasks/{$this->task->id}/history?from={$this->date}&to={$this->date}")
        ->assertOk()->json('data');

    // Completed long after that day's deadline, so the status is done_late —
    // what is under test is the name, not the punctuality.
    $done = collect($rows)->first(fn ($r) => $r['done_at'] !== null);

    expect($done)->not->toBeNull()
        ->and($done['recorded_by'])->toBe(['id' => 7, 'name' => 'Adler Morgan']);
});

it('leaves recorded_by null on a period nobody ever touched', function () {
    $rows = $this->getJson("/api/cleaning/stores/902/tasks/{$this->task->id}/history?from=2026-06-01&to=2026-06-05")
        ->assertOk()->json('data');

    expect($rows)->not->toBeEmpty()
        ->and(collect($rows)->every(fn ($r) => $r['recorded_by'] === null))->toBeTrue();
});
