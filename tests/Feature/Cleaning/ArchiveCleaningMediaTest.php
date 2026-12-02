<?php

use App\Models\CleaningCompletion;
use App\Models\CleaningCompletionAttachment;
use App\Models\CleaningSetting;
use App\Models\CleaningTask;
use App\Models\Store;
use Illuminate\Support\Facades\Storage;

/**
 * The client's fourth ask: archive old files, and be able to delete them.
 *
 * The invariant every one of these tests exists to protect: the SWEEP DELETES
 * FILES, NEVER RECORDS. A store's history of what it cleaned and when must
 * survive its photographs.
 */
beforeEach(function () {
    Storage::fake('public');
    CleaningSetting::flush();

    Store::create(['id' => 903, 'store' => '903']);

    $this->task = CleaningTask::create([
        'name' => 'Fryer', 'weight' => 10, 'photo_required' => true,
        'frequency' => 'daily', 'interval' => 1, 'starts_at' => now()->subYear()->toDateString(),
    ]);
    $this->task->stores()->sync([903]);
});

/** An attachment with a video + poster, created `$ageDays` ago. */
function agedAttachment(int $ageDays, CleaningTask $task): CleaningCompletionAttachment
{
    $completion = CleaningCompletion::create([
        'cleaning_task_id' => $task->id,
        'store_id'         => 903,
        'period_start'     => now()->subDays($ageDays)->toDateString(),
        'period_end'       => now()->subDays($ageDays)->toDateString(),
        'completed_at'     => now()->subDays($ageDays),
    ]);

    Storage::disk('public')->put('cleaning/clip.mp4', str_repeat('v', 4096));
    Storage::disk('public')->put('cleaning/clip-poster.jpg', str_repeat('p', 128));

    $attachment = $completion->attachments()->create([
        'path'           => 'cleaning/clip.mp4',
        'thumbnail_path' => 'cleaning/clip-poster.jpg',
        'kind'           => 'video',
        'mime'           => 'video/mp4',
        'size_bytes'     => 4096,
        'status'         => 'ready',
    ]);

    // created_at is what the sweep ages against.
    $attachment->forceFill(['created_at' => now()->subDays($ageDays)])->save();

    return $attachment->fresh();
}

it('deletes nothing on a dry run', function () {
    $attachment = agedAttachment(30, $this->task);

    $this->artisan('cleaning:archive-media', ['--dry-run' => true])->assertSuccessful();

    expect(Storage::disk('public')->exists('cleaning/clip.mp4'))->toBeTrue()
        ->and($attachment->fresh()->archived_at)->toBeNull();
});

it('removes the video but keeps the poster and the completion record', function () {
    $attachment = agedAttachment(30, $this->task);

    $this->artisan('cleaning:archive-media')->assertSuccessful();

    $attachment = $attachment->fresh();

    expect(Storage::disk('public')->exists('cleaning/clip.mp4'))->toBeFalse()
        ->and(Storage::disk('public')->exists('cleaning/clip-poster.jpg'))->toBeTrue()
        ->and($attachment->archived_at)->not->toBeNull()
        // The row survives, and so does the completion it belongs to.
        ->and($attachment->exists)->toBeTrue()
        ->and(CleaningCompletion::count())->toBe(1);
});

it('leaves files that are younger than the retention age alone', function () {
    $attachment = agedAttachment(3, $this->task);

    $this->artisan('cleaning:archive-media')->assertSuccessful();

    expect(Storage::disk('public')->exists('cleaning/clip.mp4'))->toBeTrue()
        ->and($attachment->fresh()->archived_at)->toBeNull();
});

it('purges the poster too once the delete age passes, still keeping the record', function () {
    $attachment = agedAttachment(200, $this->task);

    $this->artisan('cleaning:archive-media')->assertSuccessful();

    $attachment = $attachment->fresh();

    expect(Storage::disk('public')->exists('cleaning/clip-poster.jpg'))->toBeFalse()
        ->and($attachment->purged_at)->not->toBeNull()
        ->and(CleaningCompletion::count())->toBe(1);
});

it('never purges when media_delete_after_days is 0', function () {
    CleaningSetting::put('media_delete_after_days', '0');
    $attachment = agedAttachment(500, $this->task);

    $this->artisan('cleaning:archive-media')->assertSuccessful();

    expect($attachment->fresh()->purged_at)->toBeNull()
        ->and(Storage::disk('public')->exists('cleaning/clip-poster.jpg'))->toBeTrue();
});

it('does nothing at all while media_auto_archive is off', function () {
    CleaningSetting::put('media_auto_archive', 'false');
    $attachment = agedAttachment(300, $this->task);

    $this->artisan('cleaning:archive-media')->assertSuccessful();

    expect($attachment->fresh()->archived_at)->toBeNull()
        ->and(Storage::disk('public')->exists('cleaning/clip.mp4'))->toBeTrue();
});

it('skips a file whose compression has not finished', function () {
    $attachment = agedAttachment(30, $this->task);
    $attachment->forceFill(['status' => 'processing'])->save();

    $this->artisan('cleaning:archive-media')->assertSuccessful();

    expect($attachment->fresh()->archived_at)->toBeNull();
});

it('honours an explicit --archive-days override', function () {
    $attachment = agedAttachment(5, $this->task);

    // Default is 14, so 5 days old is normally untouched.
    $this->artisan('cleaning:archive-media', ['--archive-days' => 2])->assertSuccessful();

    expect($attachment->fresh()->archived_at)->not->toBeNull();
});
