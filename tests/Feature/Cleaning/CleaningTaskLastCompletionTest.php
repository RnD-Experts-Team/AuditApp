<?php

use App\Http\Middleware\AuthTokenStoreScopeMiddleware;
use App\Models\CleaningTask;
use App\Models\Employee;
use App\Models\Store;
use App\Models\User;
use App\Models\UserStoreRole;

/**
 * The task-details panel answers "who pressed Complete?".
 *
 * Opening a task from Due Today showed its schedule and nothing about the work
 * actually logged against it. The endpoint now carries the latest record for
 * THAT store — which matters, because one task runs at many stores and a
 * manager must not read another store's history out of it.
 */
beforeEach(function () {
    $this->withoutMiddleware(AuthTokenStoreScopeMiddleware::class);

    Store::create(['id' => 902, 'store' => '902']);
    Store::create(['id' => 903, 'store' => '903']);

    $this->manager = User::create(['id' => 7, 'name' => 'Adler Morgan', 'email' => 'adler@example.com', 'password' => 'x']);
    UserStoreRole::create(['user_id' => 7, 'store_id' => 902, 'role_name' => 'Store Manager', 'active' => true]);
    UserStoreRole::create(['user_id' => 7, 'store_id' => 903, 'role_name' => 'Store Manager', 'active' => true]);

    Employee::create(['id' => 51, 'first_name' => 'Naya', 'last_name' => 'Smith', 'store_id' => 902]);
    Employee::create(['id' => 52, 'first_name' => 'Omar', 'last_name' => 'Diaz', 'store_id' => 903]);

    $this->task = CleaningTask::create(['name' => 'floors', 'weight' => 10, 'photo_required' => false,
        'frequency' => 'daily', 'interval' => 1, 'starts_at' => '2026-01-01']);
    $this->task->stores()->attach([902, 903]);

    $this->date = '2026-06-10';
    $this->actingAs($this->manager);
});

function details(int $storeId, int $taskId): array
{
    return test()->getJson("/api/cleaning/stores/{$storeId}/tasks/{$taskId}")->assertOk()->json();
}

it('names who pressed Complete, and the employees credited', function () {
    $this->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/complete", [
        'date' => $this->date, 'employee_ids' => [51],
    ])->assertOk();

    $last = details(902, $this->task->id)['last_completion'];

    expect($last['state'])->toBe('done')
        ->and($last['recorded_by']['name'])->toBe('Adler Morgan')
        ->and($last['recorded_by']['id'])->toBe(7)
        ->and($last['done_by'])->toBe(['Naya Smith'])
        ->and($last['done_at'])->not->toBeNull();
});

it('carries the reason when the task was declared impossible', function () {
    $this->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/not-done", [
        'date' => $this->date, 'reason_code' => 'equipment_down', 'reason_note' => 'Washer is out.',
    ])->assertOk();

    $last = details(902, $this->task->id)['last_completion'];

    expect($last['state'])->toBe('not_done')
        ->and($last['recorded_by']['name'])->toBe('Adler Morgan')
        ->and($last['reason_code'])->toBe('equipment_down')
        ->and($last['reason_note'])->toBe('Washer is out.')
        ->and($last['done_by'])->toBe([])
        ->and($last['done_at'])->toBeNull();
});

it('is null while nothing has been logged', function () {
    expect(details(902, $this->task->id)['last_completion'])->toBeNull();
});

it('never leaks another store\'s record', function () {
    $this->postJson("/api/cleaning/stores/903/tasks/{$this->task->id}/complete", [
        'date' => $this->date, 'employee_ids' => [52],
    ])->assertOk();

    // Logged at 903 only, so 902 must still look untouched.
    expect(details(902, $this->task->id)['last_completion'])->toBeNull()
        ->and(details(903, $this->task->id)['last_completion']['done_by'])->toBe(['Omar Diaz']);
});

it('reports the newest period, not the newest row', function () {
    // Log a later period first, then back-fill an earlier one. Ordering by id
    // would wrongly surface the back-fill.
    $this->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/complete", [
        'date' => '2026-06-12', 'employee_ids' => [51],
    ])->assertOk();
    $this->postJson("/api/cleaning/stores/902/tasks/{$this->task->id}/not-done", [
        'date' => '2026-06-09', 'reason_code' => 'store_closed',
    ])->assertOk();

    $last = details(902, $this->task->id)['last_completion'];

    expect($last['period'][0])->toBe('2026-06-12')
        ->and($last['state'])->toBe('done');
});

it('still returns the task itself unchanged', function () {
    $body = details(902, $this->task->id);

    expect($body['data']['id'])->toBe($this->task->id)
        ->and($body['data']['name'])->toBe('floors');
});
