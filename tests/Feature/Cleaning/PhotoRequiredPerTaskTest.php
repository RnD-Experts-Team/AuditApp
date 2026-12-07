<?php

use App\Models\CleaningTask;
use App\Models\Employee;
use App\Models\Store;
use App\Services\Cleaning\CleaningCompletionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The client's first ask: some tasks ("Parking", "Lobby") must be closable
 * without a photo, and HE decides which — not a rule derived from how often the
 * task repeats.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();

    $this->store = Store::create(['id' => 901, 'store' => '901']);
    $this->employee = Employee::create([
        'id' => 9001, 'first_name' => 'Sami', 'last_name' => 'K', 'store_id' => 901, 'active' => true,
    ]);
});

function makeTask(array $overrides = []): CleaningTask
{
    $task = CleaningTask::create(array_merge([
        'name'           => 'Parking',
        'weight'         => 10,
        'photo_required' => false,
        'frequency'      => 'daily',
        'interval'       => 1,
        'starts_at'      => now()->subMonth()->toDateString(),
    ], $overrides));

    $task->stores()->sync([901]);

    return $task;
}

it('closes a task with no photo when the task does not ask for one', function () {
    $task = makeTask(['photo_required' => false]);

    $completion = app(CleaningCompletionService::class)->complete(
        $task, 901, now(), [9001], 'swept', [], null
    );

    expect($completion->exists)->toBeTrue()
        ->and($completion->attachments)->toHaveCount(0);
});

it('still refuses a task that does ask for one', function () {
    $task = makeTask(['photo_required' => true]);

    expect(fn () => app(CleaningCompletionService::class)->complete(
        $task, 901, now(), [9001], null, [], null
    ))->toThrow(ValidationException::class);
});

it('keeps photo_required false on a daily task, which the old derived rule would have forced to true', function () {
    // This is the regression the client actually hit: daily => photo required,
    // with no way to say otherwise.
    $task = makeTask(['frequency' => 'daily', 'photo_required' => false]);

    expect($task->fresh()->photo_required)->toBeFalse()
        ->and(CleaningTask::photoRequiredFor('daily'))->toBeTrue();
});

it('accepts a video as proof, not only an image', function () {
    $task = makeTask(['photo_required' => true]);

    $completion = app(CleaningCompletionService::class)->complete(
        $task,
        901,
        now(),
        [9001],
        null,
        [UploadedFile::fake()->create('walkthrough.mp4', 2048, 'video/mp4')],
        null,
    );

    $attachment = $completion->attachments->first();

    expect($attachment->kind)->toBe('video')
        // pending, not ready: the upload returns before compression runs.
        ->and($attachment->status)->toBe('pending')
        ->and($attachment->original_path)->not->toBeNull();
});

it('queues compression instead of doing it during the request', function () {
    $task = makeTask(['photo_required' => true]);

    app(CleaningCompletionService::class)->complete(
        $task,
        901,
        now(),
        [9001],
        null,
        [UploadedFile::fake()->create('clip.mp4', 1024, 'video/mp4')],
        null,
    );

    Queue::assertPushed(\App\Jobs\OptimizeMediaAttachment::class);
});

it('describes each attachment so a client can render it', function () {
    $task = makeTask(['photo_required' => true]);

    $completion = app(CleaningCompletionService::class)->complete(
        $task, 901, now(), [9001], null,
        [UploadedFile::fake()->create('clip.mp4', 512, 'video/mp4')], null,
    );

    $item = app(\App\Services\Cleaning\CleaningDueService::class)
        ->dueForStoreOnDate(901, now())
        ->firstWhere('task_id', $task->id);

    $media = $item['media'][0];

    expect($item['media'])->toHaveCount(1)
        ->and($media['kind'])->toBe('video')
        // Still queued for compression — the client shows a "processing" badge
        // rather than a broken <video>.
        ->and($media['status'])->toBe('pending')
        ->and($media['url'])->toStartWith('/storage/')
        ->and($media['archived'])->toBeFalse()
        // The old string array is untouched, so the current frontend keeps working.
        ->and($item['photos'][0])->toBeString();
});
