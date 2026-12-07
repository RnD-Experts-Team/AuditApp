<?php

use App\Models\CleaningTask;
use App\Models\Employee;
use App\Models\Store;
use App\Services\Cleaning\CleaningCompletionService;
use App\Services\Cleaning\CleaningDueService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Pins the response shapes that docs/FRONTEND_GUIDE_UPDATES_2026-12.md promises.
 *
 * A frontend is written against that document, so a field quietly renamed or
 * dropped here is a broken screen there. These assertions are the document,
 * executable.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();

    Store::create(['id' => 905, 'store' => '905']);
    Employee::create([
        'id' => 9050, 'first_name' => 'Lina', 'last_name' => 'S', 'store_id' => 905, 'active' => true,
    ]);

    $this->task = CleaningTask::create([
        'name' => 'Lobby', 'weight' => 5, 'photo_required' => true,
        'frequency' => 'daily', 'interval' => 1,
        'starts_at' => now()->subMonth()->toDateString(), 'due_time' => '10:00',
    ]);
    $this->task->stores()->sync([905]);
});

it('returns every field the frontend guide documents on a due item', function () {
    $item = app(CleaningDueService::class)
        ->dueForStoreOnDate(905, now())
        ->firstWhere('task_id', $this->task->id);

    expect($item)->toHaveKeys([
        'task_id', 'label', 'description', 'frequency', 'weight',
        'photo_required',                       // §1
        'period', 'status',
        'due_time', 'due_at', 'is_late',        // §5
        'completion_id', 'done_at', 'done_by',
        'has_photo', 'photos', 'media',         // §3
        'note', 'has_history', 'completions_count',
    ]);

    expect($item['due_time'])->toBe('10:00')
        ->and($item['photo_required'])->toBeTrue();
});

it('returns every field the frontend guide documents on a media entry', function () {
    app(CleaningCompletionService::class)->complete(
        $this->task, 905, now(), [9050], null,
        [UploadedFile::fake()->create('proof.mp4', 400, 'video/mp4')], null,
    );

    $item = app(CleaningDueService::class)
        ->dueForStoreOnDate(905, now())
        ->firstWhere('task_id', $this->task->id);

    expect($item['media'][0])->toHaveKeys([
        'id', 'kind', 'status', 'url', 'thumbnail_url',
        'mime', 'size_bytes', 'duration_seconds', 'width', 'height', 'archived',
    ]);
});

it('keeps photos as an array of strings so the current frontend survives', function () {
    app(CleaningCompletionService::class)->complete(
        $this->task, 905, now(), [9050], null,
        [UploadedFile::fake()->image('sink.jpg')], null,
    );

    $item = app(CleaningDueService::class)
        ->dueForStoreOnDate(905, now())
        ->firstWhere('task_id', $this->task->id);

    expect($item['photos'])->toBeArray()
        ->and($item['photos'][0])->toBeString()
        ->and($item['photos'][0])->toStartWith('/storage/');
});

it('documents the same fields on a history entry', function () {
    app(CleaningCompletionService::class)->complete(
        $this->task, 905, now(), [9050], 'done', [UploadedFile::fake()->image('a.jpg')], null,
    );

    $rows = app(CleaningDueService::class)
        ->historyForTask($this->task, 905, now()->subWeek(), now());

    expect($rows[0])->toHaveKeys([
        'task_id', 'label', 'frequency', 'period', 'status',
        'due_time', 'due_at', 'is_late',
        'done_at', 'done_by', 'has_photo', 'photos', 'media', 'note',
    ]);
});
