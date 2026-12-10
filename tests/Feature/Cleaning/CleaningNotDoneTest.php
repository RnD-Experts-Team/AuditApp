<?php

use App\Http\Middleware\AuthTokenStoreScopeMiddleware;
use App\Models\CleaningCompletion;
use App\Models\CleaningSetting;
use App\Models\CleaningTask;
use App\Models\Employee;
use App\Models\Store;
use App\Services\Cleaning\CleaningDueService;
use App\Services\Cleaning\EvaluationService;

/**
 * The client's ask: the store manager can say a task will NOT be done, and why,
 * while the task is still open.
 *
 * The auth middleware calls an external auth server, so it is skipped — what is
 * under test is the declaration, not the token exchange.
 */
beforeEach(function () {
    $this->withoutMiddleware(AuthTokenStoreScopeMiddleware::class);

    Store::create(['id' => 902, 'store' => '902']);
    Employee::create(['id' => 51, 'first_name' => 'Nancy', 'last_name' => 'Horsly', 'store_id' => 902]);

    $this->task = CleaningTask::create([
        'name'           => 'oven',
        'weight'         => 9,
        'photo_required' => true,
        'frequency'      => 'daily',
        'interval'       => 1,
        'starts_at'      => '2026-01-01',
    ]);
    $this->task->stores()->attach(902);
});

function declareNotDone(array $payload = []): \Illuminate\Testing\TestResponse
{
    return test()->postJson(
        '/api/cleaning/stores/902/tasks/' . test()->task->id . '/not-done',
        array_merge(['reason_code' => 'equipment_down'], $payload)
    );
}

it('records a declaration with its reason', function () {
    declareNotDone(['reason_note' => 'Service booked for Sunday.'])->assertOk();

    $row = CleaningCompletion::query()->first();

    expect($row)->not->toBeNull()
        ->and($row->state)->toBe(CleaningCompletion::STATE_NOT_DONE)
        ->and($row->reason_code)->toBe('equipment_down')
        ->and($row->reason_note)->toBe('Service booked for Sunday.')
        // Nothing was carried out, so nothing may claim it was.
        ->and($row->completed_at)->toBeNull()
        ->and($row->employees()->count())->toBe(0);
});

it('shows the task as not_done in the due list, not as done', function () {
    declareNotDone()->assertOk();

    $item = app(CleaningDueService::class)
        ->dueForStoreOnDate(902, now())
        ->firstWhere('task_id', $this->task->id);

    expect($item['status'])->toBe('not_done')
        ->and($item['reason_code'])->toBe('equipment_down')
        ->and($item['done_at'])->toBeNull()
        ->and($item['done_by'])->toHaveCount(0)
        // The field that has always meant "times this was completed".
        ->and($item['completions_count'])->toBe(0);
});

it('rejects an unknown reason', function () {
    declareNotDone(['reason_code' => 'because'])->assertStatus(422);

    expect(CleaningCompletion::query()->count())->toBe(0);
});

it('requires a note when the reason is Other', function () {
    declareNotDone(['reason_code' => 'other'])->assertStatus(422);
    declareNotDone(['reason_code' => 'other', 'reason_note' => '   '])->assertStatus(422);

    expect(CleaningCompletion::query()->count())->toBe(0);

    declareNotDone(['reason_code' => 'other', 'reason_note' => 'Burst pipe.'])->assertOk();
});

it('refuses to declare a task that is already complete', function () {
    $this->postJson('/api/cleaning/stores/902/tasks/' . $this->task->id . '/complete', [
        'employee_ids' => [51],
        'photos'       => [],
    ])->assertStatus(422);     // photo_required — proves the rule still bites

    $this->task->update(['photo_required' => false]);

    $this->postJson('/api/cleaning/stores/902/tasks/' . $this->task->id . '/complete', [
        'employee_ids' => [51],
    ])->assertOk();

    declareNotDone()->assertStatus(422);

    expect(CleaningCompletion::query()->first()->state)->toBe(CleaningCompletion::STATE_DONE);
});

it('needs no photo, unlike completing', function () {
    expect($this->task->photo_required)->toBeTrue();

    declareNotDone()->assertOk();
});

it('undo removes the declaration and the task is pending again', function () {
    declareNotDone()->assertOk();

    $this->postJson('/api/cleaning/stores/902/tasks/' . $this->task->id . '/uncomplete')->assertOk();

    expect(CleaningCompletion::query()->count())->toBe(0);

    $item = app(CleaningDueService::class)
        ->dueForStoreOnDate(902, now())
        ->firstWhere('task_id', $this->task->id);

    expect($item['status'])->toBe('pending');
});

it('completing after declaring clears the reason', function () {
    declareNotDone(['reason_note' => 'Oven down.'])->assertOk();

    $this->task->update(['photo_required' => false]);

    $this->postJson('/api/cleaning/stores/902/tasks/' . $this->task->id . '/complete', [
        'employee_ids' => [51],
    ])->assertOk();

    $row = CleaningCompletion::query()->first();

    expect(CleaningCompletion::query()->count())->toBe(1)   // same row, not a second one
        ->and($row->state)->toBe(CleaningCompletion::STATE_DONE)
        ->and($row->reason_code)->toBeNull()
        ->and($row->reason_note)->toBeNull()
        ->and($row->completed_at)->not->toBeNull();
});

it('unlocks the auditor cell and hands him the reason', function () {
    CleaningSetting::put('chart_requires_completion', 'true');

    $before = app(EvaluationService::class)->buildGrid('date', now()->toDateString(), [902]);
    $cell   = collect($before['rows'][0]['chart']['daily'])->firstWhere('task_id', $this->task->id);

    // Nothing logged: the auditor has nothing to judge.
    expect($cell['evaluable'])->toBeFalse();

    declareNotDone(['reason_note' => 'Service booked for Sunday.'])->assertOk();

    $after = app(EvaluationService::class)->buildGrid('date', now()->toDateString(), [902]);
    $cell  = collect($after['rows'][0]['chart']['daily'])->firstWhere('task_id', $this->task->id);

    expect($cell['evaluable'])->toBeTrue()
        ->and($cell['auto_failed'])->toBeFalse()
        ->and($cell['declared_not_done'])->toBeTrue()
        ->and($cell['declared_reason_code'])->toBe('equipment_down')
        ->and($cell['declared_reason_note'])->toBe('Service booked for Sunday.')
        // A declaration is not work: it must not show up as someone's doing.
        ->and($cell['done_by'])->toHaveCount(0)
        ->and($cell['last_done_at'])->toBeNull();
});
