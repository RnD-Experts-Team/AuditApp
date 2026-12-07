<?php

namespace App\Http\Controllers\Api\Cleaning;

use App\Http\Controllers\Controller;
use App\Models\CleaningCompletionAttachment;
use App\Models\CleaningSetting;
use App\Models\EvaluationChartVerdictAttachment;
use App\Models\EvaluationItemValueAttachment;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * What the proof files are actually costing, and what compression has saved.
 *
 * Without this the retention settings are a guess. With it the question "should
 * we keep two weeks or four" has a number attached, which is the only way the
 * client can answer it himself — and answering it himself is the thing he asked
 * for.
 */
class CleaningMediaUsageController extends Controller
{
    private const TABLES = [
        'completions' => CleaningCompletionAttachment::class,
        'items'       => EvaluationItemValueAttachment::class,
        'charts'      => EvaluationChartVerdictAttachment::class,
    ];

    public function __invoke(): JsonResponse
    {
        $totals = [
            'files'          => 0,
            'videos'         => 0,
            'bytes'          => 0,
            'original_bytes' => 0,
            'archived'       => 0,
            'purged'         => 0,
            'processing'     => 0,
            'failed'         => 0,
        ];

        $perTable = [];

        foreach (self::TABLES as $label => $model) {
            $row = $model::query()
                ->selectRaw('COUNT(*) as files')
                ->selectRaw("SUM(CASE WHEN kind = 'video' THEN 1 ELSE 0 END) as videos")
                ->selectRaw('COALESCE(SUM(size_bytes), 0) as bytes')
                ->selectRaw('COALESCE(SUM(original_size_bytes), 0) as original_bytes')
                ->selectRaw('SUM(CASE WHEN archived_at IS NOT NULL THEN 1 ELSE 0 END) as archived')
                ->selectRaw('SUM(CASE WHEN purged_at IS NOT NULL THEN 1 ELSE 0 END) as purged')
                ->selectRaw("SUM(CASE WHEN status IN ('pending','processing') THEN 1 ELSE 0 END) as processing")
                ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
                ->first();

            $values = [
                'files'          => (int) $row->files,
                'videos'         => (int) $row->videos,
                'bytes'          => (int) $row->bytes,
                'original_bytes' => (int) $row->original_bytes,
                'archived'       => (int) $row->archived,
                'purged'         => (int) $row->purged,
                'processing'     => (int) $row->processing,
                'failed'         => (int) $row->failed,
            ];

            $perTable[$label] = $values + ['human' => $this->human($values['bytes'])];

            foreach ($values as $key => $value) {
                $totals[$key] += $value;
            }
        }

        $saved = max(0, $totals['original_bytes'] - $totals['bytes']);

        return response()->json([
            'data' => [
                'totals' => $totals + [
                    'human'         => $this->human($totals['bytes']),
                    'saved_bytes'   => $saved,
                    'saved_human'   => $this->human($saved),
                    'saved_percent' => $totals['original_bytes'] > 0
                        ? round($saved / $totals['original_bytes'] * 100, 1)
                        : 0,
                ],
                'by_source' => $perTable,
                // The oldest files still holding their full size — i.e. what
                // the next sweep will take.
                'next_sweep' => [
                    'archive_after_days' => CleaningSetting::getInt('media_archive_after_days'),
                    'delete_after_days'  => CleaningSetting::getInt('media_delete_after_days'),
                    'enabled'            => CleaningSetting::getBool('media_auto_archive'),
                    'due_now'            => $this->dueNow(),
                ],
            ],
            'explain' => 'bytes = what is on disk now. original_bytes = what was uploaded before '
                . 'compression. saved_* is the difference. Run `php artisan cleaning:archive-media '
                . '--dry-run` to see exactly what the next sweep would free.',
        ]);
    }

    /** How many files are already past the archive age. */
    private function dueNow(): int
    {
        $cutoff = now()->subDays(CleaningSetting::getInt('media_archive_after_days'));
        $count = 0;

        foreach (self::TABLES as $model) {
            $count += $model::query()
                ->whereNull('archived_at')
                ->where('created_at', '<', $cutoff)
                ->whereNotIn('status', ['pending', 'processing'])
                ->count();
        }

        return $count;
    }

    private function human(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 1) . ' ' . $units[$i];
    }
}
