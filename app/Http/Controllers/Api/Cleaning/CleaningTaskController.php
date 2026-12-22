<?php

namespace App\Http\Controllers\Api\Cleaning;

use App\Http\Controllers\Controller;
use App\Http\Requests\Cleaning\StoreCleaningTaskRequest;
use App\Http\Requests\Cleaning\UpdateCleaningTaskRequest;
use App\Models\CleaningTask;
use App\Models\Store;
use App\Services\Nats\EventFactory;
use App\Services\Nats\OutboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CleaningTaskController extends Controller
{
    public function __construct(
        private readonly EventFactory $events,
        private readonly OutboxService $outbox,
    ) {
    }

    /**
     * List task definitions (auditor / super admin view).
     */
    public function index(Request $request): JsonResponse
    {
        $tasks = CleaningTask::with('stores:id,store')
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $tasks]);
    }

    public function show(CleaningTask $task): JsonResponse
    {
        return response()->json(['data' => $task->load('stores:id,store')]);
    }

    /**
     * Create a task + its recurrence RULE, and assign stores. No occurrence rows
     * are generated — due/status is computed on read. photo_required is the
     * client's choice; frequency only supplies the default when it is omitted.
     */
    public function store(StoreCleaningTaskRequest $request): JsonResponse
    {
        $data = $request->validated();

        $task = DB::transaction(function () use ($data) {
            $task = CleaningTask::create([
                'name'           => $data['name'],
                'description'    => $data['description'] ?? null,
                'link'           => $data['link'] ?? null,
                'weight'         => $data['weight'] ?? null,
                'photo_required' => array_key_exists('photo_required', $data) && $data['photo_required'] !== null
                    ? (bool) $data['photo_required']
                    : CleaningTask::photoRequiredFor($data['frequency']),
                'frequency'      => $data['frequency'],
                'interval'       => $data['interval'] ?? 1,
                'week_days'      => $data['week_days'] ?? null,
                'interval_hours' => $data['frequency'] === 'hourly' ? ($data['interval_hours'] ?? null) : null,
                'starts_at'      => $data['starts_at'],
                'ends_at'        => $data['ends_at'] ?? null,
                'due_time'       => $data['due_time'] ?? null,
                'created_by'     => Auth::id(),
            ]);

            $task->stores()->sync($data['store_ids']);

          

            // 2) Ask NotificationsPizza to actually deliver — it resolves the
            //    store managers itself from role + store. Channels: 'web' = in-app.
            //    NotificationsPizza matches `stores` against the shared store code
            //    (its user_store_roles.store_id holds that code, not our internal id).
            $storeCodes = Store::query()->whereIn('id', $data['store_ids'])->pluck('store')->all();
            $envelope = $this->events->make('notifications.v1.notification.role.send', [
                'channels' => ['web'],
                'roles'    => array_values((array) config('cleaning.manager_roles', ['Store Manager'])),
                'stores'   => $storeCodes,
                'payload'  => [
                    'type'       => 'cleaning_task_created',
                    'title'      => 'New cleaning task',
                    'body'       => "\"{$task->name}\" assigned to your store.",
                    'action_url' => "/cleaning/tasks/{$task->id}",
                ],
            ]);
            $this->outbox->record('notifications.v1.notification.role.send', $envelope);

            return $task;
        });

        return response()->json(['data' => $task->load('stores:id,store')], 201);
    }

    /**
     * Update a task's rule / name / stores. Only provided fields change.
     * No occurrences to regenerate — status is computed on read.
     *
     * photo_required: sent explicitly => that value is kept, even when the
     * frequency changes in the same request. Not sent AND the frequency changed
     * => re-derived, so an old task switched to hourly still loses the
     * requirement the way it always did.
     */
    public function update(UpdateCleaningTaskRequest $request, CleaningTask $task): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($task, $data) {
            $fields = collect($data)->except('store_ids')->all();

            if (array_key_exists('frequency', $fields)) {
                if (!array_key_exists('photo_required', $fields)) {
                    $fields['photo_required'] = CleaningTask::photoRequiredFor($fields['frequency']);
                }
                $fields['interval_hours'] = $fields['frequency'] === 'hourly'
                    ? ($data['interval_hours'] ?? $task->interval_hours)
                    : null;
            }

            if (!empty($fields)) {
                $task->update($fields);
            }

            if (array_key_exists('store_ids', $data)) {
                $task->stores()->sync($data['store_ids']);
            }
        });

        return response()->json(['data' => $task->fresh()->load('stores:id,store')]);
    }

    /**
     * Soft-delete a task: it disappears from the Due list, but its completions
     * and history are preserved (and past evaluations keep working).
     */
    public function destroy(CleaningTask $task): JsonResponse
    {
        $task->delete();

        return response()->json(['deleted' => true]);
    }
}
