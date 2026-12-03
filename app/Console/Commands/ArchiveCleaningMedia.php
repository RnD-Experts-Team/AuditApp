<?php

namespace App\Console\Commands;

use App\Models\CleaningCompletionAttachment;
use App\Models\CleaningSetting;
use App\Models\EvaluationChartVerdictAttachment;
use App\Models\EvaluationItemValueAttachment;
use App\Services\Media\MediaOptimizer;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Sweeps old proof files off the disk, in two stages, on a schedule.
 *
 * The thing to be clear about, because it is the one question anyone will ask:
 * this command NEVER deletes a record. The row saying "this task was completed
 * on this day by these employees" is permanent, and so are the scores and
 * reports built on it. What ages out is the file — first the heavy one (the
 * video, the full-size photo), leaving the thumbnail; later, optionally, the
 * thumbnail too. A purged row still says a photo was taken; it just cannot
 * show it any more.
 *
 * Both ages, and the off switch, are runtime settings — the client changes
 * them from the dashboard. See CleaningSetting::DEFAULTS.
 */
class ArchiveCleaningMedia extends Command
{
    protected $signature = 'cleaning:archive-media
        {--dry-run : Report what would be freed without deleting anything}
        {--archive-days= : Override media_archive_after_days for this run}
        {--delete-days= : Override media_delete_after_days for this run}
        {--force : Run even when media_auto_archive is off}';

    protected $description = 'Delete cleaning proof files past their retention age (records are never deleted)';

    /** @var array<class-string<Model>, string> model => parent table, for the finalized-evaluation guard */
    private const TABLES = [
        CleaningCompletionAttachment::class     => 'completion',
        EvaluationItemValueAttachment::class    => 'evaluation',
        EvaluationChartVerdictAttachment::class => 'evaluation',
    ];

    public function handle(MediaOptimizer $optimizer): int
    {
        $dry = (bool) $this->option('dry-run');

        if (!CleaningSetting::getBool('media_auto_archive') && !$this->option('force') && !$dry) {
            $this->warn('media_auto_archive is off — nothing swept. Use --force to override for one run.');

            return self::SUCCESS;
        }

        $archiveDays = (int) ($this->option('archive-days') ?? CleaningSetting::getInt('media_archive_after_days'));
        $deleteDays  = (int) ($this->option('delete-days') ?? CleaningSetting::getInt('media_delete_after_days'));

        if ($archiveDays < 1) {
            $this->error('archive-days must be at least 1. Turn the sweep off with media_auto_archive instead.');

            return self::FAILURE;
        }

        $this->line($dry ? '— DRY RUN: nothing will be deleted —' : '— sweeping —');
        $this->line("Archive after {$archiveDays} days" . ($deleteDays > 0 ? ", purge after {$deleteDays} days." : ', never purge.'));

        $archived = $this->archiveStage($optimizer, $archiveDays, $dry);
        $purged   = $deleteDays > 0 ? $this->purgeStage($optimizer, $deleteDays, $dry) : ['rows' => 0, 'bytes' => 0];

        $totalBytes = $archived['bytes'] + $purged['bytes'];

        $this->newLine();
        $this->table(['stage', 'files', 'freed'], [
            ['archived (heavy file removed)', $archived['rows'], $this->human($archived['bytes'])],
            ['purged (thumbnail removed)', $purged['rows'], $this->human($purged['bytes'])],
            ['total', $archived['rows'] + $purged['rows'], $this->human($totalBytes)],
        ]);

        if ($dry) {
            $this->info('Nothing was deleted. Run without --dry-run to actually free this space.');
        }

        return self::SUCCESS;
    }

    /**
     * Stage one: the video / full-size photo goes, the poster frame stays.
     *
     * @return array{rows:int,bytes:int}
     */
    private function archiveStage(MediaOptimizer $optimizer, int $days, bool $dry): array
    {
        $cutoff = now()->subDays($days);
        $rows = 0;
        $bytes = 0;
        $disk = $optimizer->disk();

        foreach (array_keys(self::TABLES) as $model) {
            $this->eachOldAttachment($model, $cutoff, fn (Builder $q) => $q->whereNull('archived_at'), function (Model $a) use (&$rows, &$bytes, $dry, $disk) {
                // Everything except the thumbnail.
                $heavy = array_values(array_filter([$a->path, $a->original_path]));

                foreach ($heavy as $path) {
                    if ($path === $a->thumbnail_path) {
                        continue;
                    }

                    $bytes += $this->sizeOf($disk, $path);

                    if (!$dry) {
                        $disk->delete($path);
                    }
                }

                $rows++;

                if (!$dry) {
                    // `path` now points at the thumbnail when there is one, so
                    // the UI keeps rendering something instead of a broken
                    // image; null when there is not.
                    $a->forceFill([
                        // '' rather than null — the column is NOT NULL, and an
                        // empty path is what displayPath() reads as "gone".
                        'path'          => $a->thumbnail_path ?: '',
                        'original_path' => null,
                        'archived_at'   => now(),
                        'size_bytes'    => $a->thumbnail_path ? $this->sizeOf($disk, $a->thumbnail_path) : 0,
                    ])->save();
                }
            });
        }

        return ['rows' => $rows, 'bytes' => $bytes];
    }

    /**
     * Stage two: even the thumbnail goes. The row stays.
     *
     * @return array{rows:int,bytes:int}
     */
    private function purgeStage(MediaOptimizer $optimizer, int $days, bool $dry): array
    {
        $cutoff = now()->subDays($days);
        $rows = 0;
        $bytes = 0;
        $disk = $optimizer->disk();

        foreach (array_keys(self::TABLES) as $model) {
            $this->eachOldAttachment($model, $cutoff, fn (Builder $q) => $q->whereNull('purged_at'), function (Model $a) use (&$rows, &$bytes, $dry, $disk) {
                foreach ($a->filePaths() as $path) {
                    $bytes += $this->sizeOf($disk, $path);

                    if (!$dry) {
                        $disk->delete($path);
                    }
                }

                $rows++;

                if (!$dry) {
                    $a->forceFill([
                        'path'           => '',
                        'original_path'  => null,
                        'thumbnail_path' => null,
                        'purged_at'      => now(),
                        'archived_at'    => $a->archived_at ?: now(),
                        'size_bytes'     => 0,
                    ])->save();
                }
            });
        }

        return ['rows' => $rows, 'bytes' => $bytes];
    }

    /**
     * Walk the old rows of one attachment table in chunks, skipping anything
     * still protected.
     *
     * @param  class-string<Model>  $model
     */
    private function eachOldAttachment(string $model, \DateTimeInterface $cutoff, callable $extra, callable $handle): void
    {
        $query = $model::query()
            ->where('created_at', '<', $cutoff)
            // A file still being compressed has no settled state to archive.
            ->whereNotIn('status', ['pending', 'processing']);

        $extra($query);
        $this->excludeProtected($model, $query);

        $query->chunkById(200, function ($chunk) use ($handle) {
            foreach ($chunk as $attachment) {
                $handle($attachment);
            }
        });
    }

    /**
     * Keep files belonging to an evaluation finalized recently.
     *
     * A store disputing the score it was just sent has to be able to see the
     * photographs it was scored on. Thirty days by default, and the client can
     * set it to zero if he disagrees.
     *
     * @param  class-string<Model>  $model
     */
    private function excludeProtected(string $model, Builder $query): void
    {
        $protectDays = CleaningSetting::getInt('media_protect_finalized_days');

        if ($protectDays <= 0) {
            return;
        }

        $since = now()->subDays($protectDays);

        if ($model === EvaluationItemValueAttachment::class) {
            $query->whereHas('itemValue.evaluation', fn (Builder $q) => $q->where('finalized_at', '>=', $since), '=', 0);

            return;
        }

        if ($model === EvaluationChartVerdictAttachment::class) {
            $query->whereHas('verdict.evaluation', fn (Builder $q) => $q->where('finalized_at', '>=', $since), '=', 0);
        }

        // Completion attachments hang off no evaluation, so nothing to protect.
    }

    private function sizeOf($disk, ?string $path): int
    {
        if (!$path) {
            return 0;
        }

        try {
            return $disk->exists($path) ? (int) $disk->size($path) : 0;
        } catch (\Throwable) {
            return 0;
        }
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
