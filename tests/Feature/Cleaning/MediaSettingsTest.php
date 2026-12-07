<?php

use App\Http\Middleware\AuthTokenStoreScopeMiddleware;
use App\Models\CleaningSetting;

/**
 * The retention knobs are the client's, not the developer's — "leave me this
 * option, I can control it". These tests pin down that they are reachable from
 * the dashboard and cannot be set to a combination that deletes in the wrong
 * order.
 */
beforeEach(function () {
    $this->withoutMiddleware(AuthTokenStoreScopeMiddleware::class);
    CleaningSetting::flush();
});

it('exposes the media settings with their defaults', function () {
    $this->getJson('/api/cleaning/settings')
        ->assertOk()
        ->assertJsonPath('data.media_archive_after_days', 14)
        ->assertJsonPath('data.media_delete_after_days', 90)
        ->assertJsonPath('data.media_auto_archive', true)
        ->assertJsonPath('data.media_max_upload_mb', 200);
});

it('lets the client change the retention window without a deploy', function () {
    $this->putJson('/api/cleaning/settings', ['media_archive_after_days' => 30])
        ->assertOk()
        ->assertJsonPath('data.media_archive_after_days', 30);

    expect(CleaningSetting::getInt('media_archive_after_days'))->toBe(30);
});

it('refuses a purge that would run before the archive', function () {
    $this->putJson('/api/cleaning/settings', [
        'media_archive_after_days' => 30,
        'media_delete_after_days'  => 10,
    ])->assertStatus(422)
      ->assertJsonValidationErrors('media_delete_after_days');
});

it('accepts 0 as "never purge"', function () {
    $this->putJson('/api/cleaning/settings', ['media_delete_after_days' => 0])
        ->assertOk()
        ->assertJsonPath('data.media_delete_after_days', 0);
});

it('refuses an archive age of 0, which would delete a photo on upload', function () {
    $this->putJson('/api/cleaning/settings', ['media_archive_after_days' => 0])
        ->assertStatus(422);
});

it('reports disk usage and what compression saved', function () {
    $this->getJson('/api/cleaning/media/usage')
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'totals'     => ['files', 'bytes', 'saved_bytes', 'saved_percent'],
                'by_source'  => ['completions', 'items', 'charts'],
                'next_sweep' => ['archive_after_days', 'delete_after_days', 'enabled', 'due_now'],
            ],
        ]);
});
