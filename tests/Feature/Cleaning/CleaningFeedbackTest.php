<?php

use App\Http\Middleware\AuthTokenStoreScopeMiddleware;
use App\Models\CleaningFeedback;
use App\Models\EventOutbox;
use App\Models\Store;

/**
 * The client's second ask: a field where the auditor writes to the store
 * manager, so nothing is said outside the dashboard.
 *
 * The auth middleware calls an external auth server, so it is skipped here —
 * what is under test is the feedback flow, not the token exchange.
 */
beforeEach(function () {
    $this->withoutMiddleware(AuthTokenStoreScopeMiddleware::class);
    Store::create(['id' => 902, 'store' => '902']);
});

it('records feedback for a store', function () {
    $response = $this->postJson('/api/cleaning/stores/902/feedback', [
        'body' => 'The parking bins were overflowing on Tuesday.',
    ]);

    $response->assertCreated();

    expect(CleaningFeedback::where('store_id', 902)->count())->toBe(1);
});

it('queues a notification to the store manager', function () {
    $this->postJson('/api/cleaning/stores/902/feedback', ['body' => 'Please re-mop the lobby.'])
        ->assertCreated();

    // The delivery itself belongs to NotificationsPizza; what this side owes is
    // an outbox row that will reach it.
    $event = EventOutbox::query()->latest('id')->first();

    // The subject gains a *.testing.* infix in dev mode, so match the tail.
    expect($event)->not->toBeNull()
        ->and($event->subject)->toContain('notification.role.send')
        ->and($event->payload['data']['payload']['type'])->toBe('cleaning_feedback_received')
        ->and($event->payload['data']['payload']['full_body'])->toBe('Please re-mop the lobby.');
});

it('counts unread feedback and stops counting once read', function () {
    $this->postJson('/api/cleaning/stores/902/feedback', ['body' => 'First note.'])->assertCreated();
    $this->postJson('/api/cleaning/stores/902/feedback', ['body' => 'Second note.'])->assertCreated();

    $this->getJson('/api/cleaning/stores/902/feedback')
        ->assertOk()
        ->assertJsonPath('unread_count', 2);

    $first = CleaningFeedback::query()->orderBy('id')->first();

    $this->postJson("/api/cleaning/feedback/{$first->id}/read")->assertOk();

    $this->getJson('/api/cleaning/stores/902/feedback')
        ->assertOk()
        ->assertJsonPath('unread_count', 1);

    expect($first->fresh()->read_at)->not->toBeNull();
});

it('keeps the first read time when marked read twice', function () {
    $this->postJson('/api/cleaning/stores/902/feedback', ['body' => 'Note.'])->assertCreated();

    $feedback = CleaningFeedback::query()->first();

    $this->postJson("/api/cleaning/feedback/{$feedback->id}/read")->assertOk();
    $firstRead = $feedback->fresh()->read_at;

    $this->postJson("/api/cleaning/feedback/{$feedback->id}/read")->assertOk();

    expect($feedback->fresh()->read_at->eq($firstRead))->toBeTrue();
});

it('refuses an empty message', function () {
    $this->postJson('/api/cleaning/stores/902/feedback', ['body' => ''])
        ->assertStatus(422);
});
