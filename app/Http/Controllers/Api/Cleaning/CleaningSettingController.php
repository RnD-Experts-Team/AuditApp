<?php

namespace App\Http\Controllers\Api\Cleaning;

use App\Http\Controllers\Controller;
use App\Models\CleaningSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Read and change the scoring settings at runtime.
 *
 * These live in a table rather than a config file precisely so the balance
 * between the two halves of the score can be retuned without a deploy. Writing
 * is Super-Admin only: changing `items_share` changes every store's number.
 */
class CleaningSettingController extends Controller
{
    public function index(): JsonResponse
    {
        $v = CleaningSetting::values();

        return response()->json([
            'data' => [
                'score_formula'             => $v['score_formula'],
                'items_share'               => (int) $v['items_share'],
                'chart_share'               => (int) $v['chart_share'],
                'chart_requires_completion' => filter_var($v['chart_requires_completion'], FILTER_VALIDATE_BOOLEAN),
                'completion_rule'           => $v['completion_rule'],
                'completion_threshold'      => (int) $v['completion_threshold'],

                // media / retention — the client's own knobs
                'media_max_upload_mb'          => (int) $v['media_max_upload_mb'],
                'media_video_max_seconds'      => (int) $v['media_video_max_seconds'],
                'media_video_crf'              => (int) $v['media_video_crf'],
                'media_video_max_height'       => (int) $v['media_video_max_height'],
                'media_image_max_edge'         => (int) $v['media_image_max_edge'],
                'media_auto_archive'           => filter_var($v['media_auto_archive'], FILTER_VALIDATE_BOOLEAN),
                'media_archive_after_days'     => (int) $v['media_archive_after_days'],
                'media_delete_after_days'      => (int) $v['media_delete_after_days'],
                'media_protect_finalized_days' => (int) $v['media_protect_finalized_days'],

                // due time
                'task_due_time_enabled'    => filter_var($v['task_due_time_enabled'], FILTER_VALIDATE_BOOLEAN),
                'task_default_due_time'    => $v['task_default_due_time'] ?: null,
                'task_late_counts_as_done' => filter_var($v['task_late_counts_as_done'], FILTER_VALIDATE_BOOLEAN),
            ],
            'defaults' => CleaningSetting::DEFAULTS,
            'explain'  => [
                'score_formula' => "'average' = (items × items_share) + (chart × chart_share). "
                    . "'excel' = the previous formula, where the whole chart was one all-or-nothing point.",
                'shares'        => 'items_share + chart_share must equal 100.',
                'auto_fail'     => 'An auto_fail on an inspection item zeroes the ITEM half only — never the '
                    . 'final score. Cleaning tasks have no auto_fail state.',
                'frozen'        => 'Changing these never alters an evaluation that is already finalized — '
                    . 'those keep the scores they were finalized with.',
                'chart_requires_completion' => 'When true, a chart task the store never marked complete cannot '
                    . 'be passed: the grid locks the cell and fails it automatically. false restores the old '
                    . 'behaviour exactly.',
                'completion_rule' => "How much counts as done when a task is due several times in one period "
                    . "(a daily task is due 7 times in a week). 'all' = every occurrence, 'any' = at least one, "
                    . "'threshold' = at least completion_threshold percent.",
                'media_uploads' => 'A big upload is accepted first and compressed afterwards in the background, '
                    . 'so nobody waits. media_max_upload_mb is the ceiling on what is accepted at all; PHP\'s '
                    . 'upload_max_filesize and post_max_size must be at least as large.',
                'due_time' => 'A task may carry a due_time (null = none), set per task. With one, the period '
                    . 'is overdue at that clock time on its last day instead of after midnight, and work '
                    . 'logged later is reported as done_late — still done, never refused. The deadline is '
                    . 'frozen on the completion when it is logged, so changing a task\'s due_time never '
                    . 're-judges work already done.',
                'media_retention' => 'cleaning:archive-media runs nightly. After media_archive_after_days the '
                    . 'video / full-size image is deleted and only the thumbnail is kept; after '
                    . 'media_delete_after_days (0 = never) the thumbnail goes too. The completion record itself '
                    . 'is never deleted — only files. Files belonging to an evaluation finalized within the last '
                    . 'media_protect_finalized_days are skipped. Set media_auto_archive=false to stop the sweep.',
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
       

        $data = $request->validate([
            'score_formula'             => ['sometimes', 'required', Rule::in(['average', 'excel'])],
            'items_share'               => ['sometimes', 'required', 'integer', 'min:0', 'max:100'],
            'chart_share'               => ['sometimes', 'required', 'integer', 'min:0', 'max:100'],
            'chart_requires_completion' => ['sometimes', 'required', 'boolean'],
            'completion_rule'           => ['sometimes', 'required', Rule::in(['all', 'any', 'threshold'])],
            'completion_threshold'      => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],

            'media_max_upload_mb'          => ['sometimes', 'required', 'integer', 'min:1', 'max:2048'],
            'media_video_max_seconds'      => ['sometimes', 'required', 'integer', 'min:5', 'max:1800'],
            'media_video_crf'              => ['sometimes', 'required', 'integer', 'min:18', 'max:40'],
            'media_video_max_height'       => ['sometimes', 'required', 'integer', 'min:240', 'max:2160'],
            'media_image_max_edge'         => ['sometimes', 'required', 'integer', 'min:480', 'max:4096'],
            'media_auto_archive'           => ['sometimes', 'required', 'boolean'],
            // 0 is NOT allowed here: archiving "after 0 days" would delete a
            // photo the moment it is uploaded. Turning the sweep off is what
            // media_auto_archive is for.
            'media_archive_after_days'     => ['sometimes', 'required', 'integer', 'min:1', 'max:3650'],
            // 0 IS allowed here, and means "never purge the thumbnail".
            'media_delete_after_days'      => ['sometimes', 'required', 'integer', 'min:0', 'max:3650'],
            'media_protect_finalized_days' => ['sometimes', 'required', 'integer', 'min:0', 'max:3650'],

            'task_due_time_enabled'    => ['sometimes', 'required', 'boolean'],
            // Nullable on purpose: '' is the valid way to say "no suggestion".
            'task_default_due_time'    => ['sometimes', 'nullable', 'date_format:H:i'],
            'task_late_counts_as_done' => ['sometimes', 'required', 'boolean'],
        ]);

        // A purge that happens before the archive would delete the thumbnail
        // while the video is still there — the opposite of the intended order.
        $archiveAfter = $data['media_archive_after_days'] ?? CleaningSetting::getInt('media_archive_after_days');
        $deleteAfter  = $data['media_delete_after_days'] ?? CleaningSetting::getInt('media_delete_after_days');

        if ($deleteAfter > 0 && $deleteAfter < $archiveAfter) {
            throw ValidationException::withMessages([
                'media_delete_after_days' => [
                    "media_delete_after_days ({$deleteAfter}) must be 0 or at least "
                        . "media_archive_after_days ({$archiveAfter}).",
                ],
            ]);
        }

        // Shares that do not total 100 would quietly scale every score, so reject
        // the pair rather than silently normalising and hiding a typo.
        if (array_key_exists('items_share', $data) || array_key_exists('chart_share', $data)) {
            $items = $data['items_share'] ?? CleaningSetting::getInt('items_share');
            $chart = $data['chart_share'] ?? CleaningSetting::getInt('chart_share');

            if ($items + $chart !== 100) {
                throw ValidationException::withMessages([
                    'items_share' => ["items_share + chart_share must equal 100 (got {$items} + {$chart})."],
                ]);
            }

            $data['items_share'] = $items;
            $data['chart_share'] = $chart;
        }

        foreach ($data as $key => $value) {
            CleaningSetting::put($key, $value, $user?->id);
        }

        return $this->index();
    }
}
