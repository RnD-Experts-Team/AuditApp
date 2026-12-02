<?php

namespace App\Http\Controllers\Api\Cleaning;

use App\Http\Controllers\Controller;
use App\Models\CleaningFeedback;
use App\Models\Store;
use App\Services\Cleaning\ManagerRecipientResolver;
use App\Services\Nats\EventFactory;
use App\Services\Nats\OutboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Written feedback from an auditor to a store's managers.
 *
 * The whole point is that the conversation stops happening outside the
 * dashboard: the auditor writes here, the manager is notified in-app through
 * the same NotificationsPizza route every other cleaning notification uses, and
 * the message stays on the record with who read it and when.
 */
class CleaningFeedbackController extends Controller
{
    public function __construct(
        private readonly EventFactory $events,
        private readonly OutboxService $outbox,
        private readonly ManagerRecipientResolver $recipients,
    ) {
    }

    /**
     * GET /cleaning/stores/{store_id}/feedback
     *
     * Newest first. `unread=1` narrows it to what the manager still owes an
     * acknowledgement on — that is what the badge counts.
     */
    public function index(Request $request, string $store_id): JsonResponse
    {
        $storeId = $this->resolveStore($store_id);

        $query = CleaningFeedback::query()
            ->with(['author:id,name', 'task:id,name'])
            ->where('store_id', $storeId)
            ->orderByDesc('id');

        if ($request->boolean('unread')) {
            $query->unread();
        }

        if ($taskId = $request->integer('cleaning_task_id')) {
            $query->where('cleaning_task_id', $taskId);
        }

        return response()->json([
            'store_id'     => $storeId,
            'unread_count' => CleaningFeedback::query()->where('store_id', $storeId)->unread()->count(),
            'data'         => $query->limit((int) $request->integer('limit', 100))->get(),
        ]);
    }

    /**
     * POST /cleaning/stores/{store_id}/feedback
     *
     * Writes the note, then asks NotificationsPizza to deliver it to whoever
     * holds a Store Manager role on this store. The body travels in the payload
     * so the manager reads the actual message in the notification, not a "you
     * have a new message" that sends them hunting.
     */
    public function store(Request $request, string $store_id): JsonResponse
    {
        $storeId = $this->resolveStore($store_id);

        $data = $request->validate([
            'body'             => ['required', 'string', 'max:5000'],
            'cleaning_task_id' => ['nullable', 'integer', 'exists:cleaning_tasks,id'],
            'evaluation_id'    => ['nullable', 'integer', 'exists:evaluations,id'],
        ]);

        $feedback = CleaningFeedback::create([
            'store_id'         => $storeId,
            'cleaning_task_id' => $data['cleaning_task_id'] ?? null,
            'evaluation_id'    => $data['evaluation_id'] ?? null,
            'body'             => $data['body'],
            'created_by'       => Auth::id(),
        ]);

        $this->notifyManagers($feedback, $storeId);

        return response()->json([
            'data' => $feedback->load(['author:id,name', 'task:id,name']),
        ], 201);
    }

    /**
     * POST /cleaning/feedback/{feedback}/read
     *
     * The manager's "seen it". Idempotent: reading twice keeps the first time,
     * because the first time is the one that answers "how long did this sit".
     */
    public function markRead(CleaningFeedback $feedback): JsonResponse
    {
        if (!$feedback->isRead()) {
            $feedback->forceFill(['read_at' => now(), 'read_by' => Auth::id()])->save();
        }

        return response()->json(['data' => $feedback->fresh()]);
    }

    // ── helpers ──

    private function notifyManagers(CleaningFeedback $feedback, int $storeId): void
    {
        // NotificationsPizza matches `stores` against the SHARED store code
        // (its user_store_roles.store_id holds that code, not our internal id).
        $storeCode = Store::query()->whereKey($storeId)->value('store');

        $envelope = $this->events->make('notifications.v1.notification.role.send', [
            'channels' => ['web'],
            'roles'    => array_values((array) config('cleaning.manager_roles', ['Store Manager'])),
            'stores'   => [$storeCode],
            'payload'  => [
                'type'            => 'cleaning_feedback_received',
                'title'           => 'Feedback from the auditor',
                'body'            => Str::limit($feedback->body, 160),
                'action_url'      => '/cleaning/feedback?' . http_build_query(['store' => $storeCode]),
                'store'           => $storeCode,
                'feedback_id'     => $feedback->id,
                'full_body'       => $feedback->body,
                'cleaning_task_id' => $feedback->cleaning_task_id,
                'evaluation_id'   => $feedback->evaluation_id,
                'notify_user_ids' => $this->recipients->forStores([$storeId]),
            ],
        ]);

        $this->outbox->record('notifications.v1.notification.role.send', $envelope);
    }

    /**
     * Translate the shared store key into our internal id. Nothing more:
     * WHETHER the caller may touch this store is pizzasys's decision, made in
     * the auth middleware before the request ever reaches here. Re-deciding it
     * locally would only create a second rule to keep in sync with the first.
     */
    private function resolveStore(string $store_id): int
    {
        $realStoreId = Store::idFromNumber($store_id);
        abort_if($realStoreId === null, 404, 'Store not found.');

        return $realStoreId;
    }
}
