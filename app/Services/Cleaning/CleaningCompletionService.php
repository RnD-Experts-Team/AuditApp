<?php

namespace App\Services\Cleaning;

use App\Models\CleaningCompletion;
use App\Models\CleaningTask;
use App\Models\Store;
use App\Services\Media\AttachmentUploader;
use App\Services\Nats\EventFactory;
use App\Services\Nats\OutboxService;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Completing / un-completing a task for a store on a date. Writes ONE completion
 * row for the period that date falls in. Holds the two rules:
 *  - at least one employee,
 *  - a photo is required unless the task is hourly (photo_required flag).
 */
class CleaningCompletionService
{
    public function __construct(
        private readonly EventFactory $events,
        private readonly OutboxService $outbox,
        private readonly CleaningScheduleService $schedule,
        private readonly AttachmentUploader $uploader,
    ) {
    }

    /**
     * @param  int[]  $employeeIds
     * @param  UploadedFile[]  $photos
     */
    public function complete(
        CleaningTask $task,
        int $storeId,
        CarbonInterface $date,
        array $employeeIds,
        ?string $note,
        array $photos,
        ?int $completedByUserId
    ): CleaningCompletion {
        // Rule 1: at least one employee.
        if (empty($employeeIds)) {
            throw ValidationException::withMessages([
                'employee_ids' => 'Select at least one employee who did the task.',
            ]);
        }

        [$periodStart, $periodEnd] = $this->schedule->periodBounds($task, $date);

        $existing = CleaningCompletion::query()
            ->where('cleaning_task_id', $task->id)
            ->where('store_id', $storeId)
            ->whereDate('period_start', $periodStart->toDateString())
            ->first();

        // Rule 2: visual proof, but only where the task asks for it. The flag is
        // the client's per-task choice now, not something derived from the
        // frequency — "Parking" and "Lobby" are logged, not photographed.
        $hasProof = !empty($photos) || ($existing && $existing->attachments()->exists());
        if ($task->photo_required && !$hasProof) {
            throw ValidationException::withMessages([
                'photos' => 'At least one photo or video is required for this task before it can be marked done.',
            ]);
        }

        return DB::transaction(function () use ($task, $storeId, $periodStart, $periodEnd, $employeeIds, $note, $photos, $completedByUserId, $existing) {
            $completion = $existing ?: new CleaningCompletion([
                'cleaning_task_id' => $task->id,
                'store_id'         => $storeId,
                'period_start'     => $periodStart->toDateString(),
                'period_end'       => $periodEnd->toDateString(),
            ]);
            $completion->period_end = $periodEnd->toDateString();
            $completion->completed_at = now();
            // Freeze the deadline that applies right now. Editing the task's
            // due_time later must not re-judge work already logged — the same
            // reason the evaluation grid snapshots an item's weight.
            $completion->due_at = $task->deadlineFor($periodEnd);
            $completion->completed_by_user_id = $completedByUserId;
            $completion->note = $note;
            $completion->save();

            // Photos AND videos. Each is stored as-is and queued for
            // compression — the store's phone is not kept waiting on ffmpeg.
            $this->uploader->storeMany($completion->attachments(), $photos, 'cleaning');

            $completion->employees()->sync($employeeIds);


            // Ask NotificationsPizza to actually deliver — it resolves the
            // QA auditors itself from role + store. A completed task needs to
            // be verified by an auditor, not the store manager. Channels: 'web' = in-app.
            // `stores` must be the shared store code — NotificationsPizza's
            // user_store_roles.store_id holds that code, not our internal id.
            $storeCode = Store::query()->whereKey($storeId)->value('store');
            $envelope = $this->events->make('notifications.v1.notification.role.send', [
                'channels' => ['web'],
                'roles'    => array_values((array) config('cleaning.auditor_roles', ['QA Auditor'])),
                'stores'   => [$storeCode],
                'payload'  => [
                    'type'       => 'cleaning_task_completed',
                    'title'      => 'Task completed',
                    'body'       => "\"{$task->name}\" has been marked as done.",
                    'action_url' => "/cleaning/tasks/{$task->id}?" . http_build_query(['store' => $storeCode]),
                ],
            ]);
            $this->outbox->record('notifications.v1.notification.role.send', $envelope);

            return $completion->fresh(['employees', 'attachments', 'task']);
        });
    }

    /**
     * Undo: remove the completion for the period that date falls in.
     */
    public function uncomplete(CleaningTask $task, int $storeId, CarbonInterface $date): void
    {
        [$periodStart] = $this->schedule->periodBounds($task, $date);

        CleaningCompletion::query()
            ->where('cleaning_task_id', $task->id)
            ->where('store_id', $storeId)
            ->whereDate('period_start', $periodStart->toDateString())
            ->get()
            ->each(fn (CleaningCompletion $c) => $c->delete());
    }
}
