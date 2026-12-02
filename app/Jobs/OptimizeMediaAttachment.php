<?php

namespace App\Jobs;

use App\Models\CleaningSetting;
use App\Services\Media\MediaOptimizer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Compress one uploaded attachment, in the background, after the upload has
 * already been accepted.
 *
 * The order matters and is the whole design: the employee's request returns the
 * moment the file is on disk, and the shrinking happens afterwards where nobody
 * is waiting on it. Compressing during the request would mean a phone on a
 * store's wifi holding an HTTP connection open for a minute — which is exactly
 * the kind of thing that gets a feature switched off.
 *
 * Failure is never destructive. If ffmpeg is missing, times out, or produces
 * something bigger than what it was given, the ORIGINAL is kept and the row is
 * marked `failed`. A large file is a much smaller problem than a lost one.
 */
class OptimizeMediaAttachment implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /**
     * Longer than the ffmpeg timeout so the process is the thing that gives up,
     * not the queue — a job killed mid-encode leaves a half-written file.
     */
    public int $timeout = 1200;

    /**
     * The model is passed by class + id rather than serialized whole: by the
     * time this runs the row may have been archived or the cell cleared, and
     * SerializesModels would throw instead of simply finding nothing to do.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function __construct(
        public string $modelClass,
        public int $attachmentId,
    ) {
        $this->onQueue((string) config('cleaning.media.queue', 'media'));
    }

    public function handle(MediaOptimizer $optimizer): void
    {
        /** @var Model|null $attachment */
        $attachment = $this->modelClass::find($this->attachmentId);

        if (!$attachment || $attachment->status === 'ready') {
            return;   // cleared, archived, or already done
        }

        $source = $attachment->original_path ?: $attachment->path;

        if (!$source || !$optimizer->disk()->exists($source)) {
            $attachment->forceFill(['status' => 'failed', 'error' => 'Source file is missing.'])->save();

            return;
        }

        $attachment->forceFill(['status' => 'processing'])->save();

        $local = null;
        $produced = [];

        try {
            $local = $optimizer->pullToTemp($source);

            $result = $attachment->kind === 'video'
                ? $this->optimizeVideo($optimizer, $attachment, $local, $produced)
                : $this->optimizeImage($optimizer, $attachment, $local, $produced);

            if ($result === null) {
                // Nothing was gained — keep what we have, stop trying.
                $attachment->forceFill([
                    'status'     => 'ready',
                    'size_bytes' => $optimizer->disk()->size($attachment->path ?: $source),
                ])->save();

                return;
            }

            $attachment->forceFill($result + ['status' => 'ready', 'error' => null])->save();

            // Only now, with the replacement safely stored, is the original
            // expendable. Doing this any earlier risks deleting the only copy.
            $this->discardOriginal($optimizer, $attachment, $source);
        } catch (Throwable $e) {
            foreach ($produced as $orphan) {
                $optimizer->disk()->delete($orphan);
            }

            Log::warning('Media optimization failed', [
                'model' => $this->modelClass,
                'id'    => $this->attachmentId,
                'error' => $e->getMessage(),
            ]);

            $attachment->forceFill([
                'status' => 'failed',
                'error'  => Str::limit($e->getMessage(), 1000),
                // The original is still the live file, so the record stays usable.
                'path'   => $attachment->path ?: $source,
            ])->save();
        } finally {
            if ($local && $optimizer->isTempPath($local) && is_file($local)) {
                @unlink($local);
            }
        }
    }

    /**
     * @param  string[]  $produced
     * @return array<string,mixed>|null
     */
    private function optimizeVideo(MediaOptimizer $optimizer, Model $attachment, string $local, array &$produced): ?array
    {
        $disk      = $optimizer->disk();
        $maxHeight = CleaningSetting::getInt('media_video_max_height') ?: 720;
        $crf       = CleaningSetting::getInt('media_video_crf') ?: 28;

        $outLocal = $optimizer->tempPath('.mp4');
        $meta     = $optimizer->transcodeVideo($local, $outLocal, $maxHeight, $crf);

        $originalSize = filesize($local) ?: null;
        $newSize      = filesize($outLocal) ?: null;

        // A clip already smaller than what we would produce (someone re-uploads
        // an optimized file) must not be re-encoded into something worse.
        if ($newSize && $originalSize && $newSize >= $originalSize) {
            @unlink($outLocal);

            return null;
        }

        $dir      = $this->directoryOf($attachment);
        $videoKey = $dir . '/' . Str::random(32) . '.mp4';
        $disk->put($videoKey, file_get_contents($outLocal));
        $produced[] = $videoKey;
        @unlink($outLocal);

        $thumbKey   = null;
        $thumbLocal = $optimizer->tempPath('.jpg');

        if ($optimizer->videoThumbnail($local, $thumbLocal, 480)) {
            $thumbKey = $dir . '/' . Str::random(32) . '-poster.jpg';
            $disk->put($thumbKey, file_get_contents($thumbLocal));
            $produced[] = $thumbKey;
        }

        if (is_file($thumbLocal)) {
            @unlink($thumbLocal);
        }

        return [
            'path'                => $videoKey,
            'thumbnail_path'      => $thumbKey,
            'mime'                => 'video/mp4',
            'size_bytes'          => $newSize,
            'original_size_bytes' => $attachment->original_size_bytes ?: $originalSize,
            'duration_seconds'    => $meta['duration'] ?: $attachment->duration_seconds,
            'width'               => $meta['width'] ?: null,
            'height'              => $meta['height'] ?: null,
        ];
    }

    /**
     * Photos go through the same pipeline. They are not what prompted this, but
     * a 6 MB phone JPEG of a clean sink is 6 MB too, and there are far more of
     * them than there will ever be videos.
     *
     * @param  string[]  $produced
     * @return array<string,mixed>|null
     */
    private function optimizeImage(MediaOptimizer $optimizer, Model $attachment, string $local, array &$produced): ?array
    {
        $disk    = $optimizer->disk();
        $maxEdge = CleaningSetting::getInt('media_image_max_edge') ?: 1600;

        $outLocal = $optimizer->tempPath('.jpg');
        $meta     = $optimizer->shrinkImage($local, $outLocal, $maxEdge);

        if ($meta === null) {
            if (is_file($outLocal)) {
                @unlink($outLocal);
            }

            return null;   // not an image GD understands — keep the original
        }

        $originalSize = filesize($local) ?: null;
        $newSize      = filesize($outLocal) ?: null;

        if ($newSize && $originalSize && $newSize >= $originalSize) {
            @unlink($outLocal);

            return null;
        }

        $key = $this->directoryOf($attachment) . '/' . Str::random(32) . '.jpg';
        $disk->put($key, file_get_contents($outLocal));
        $produced[] = $key;
        @unlink($outLocal);

        return [
            'path'                => $key,
            'mime'                => 'image/jpeg',
            'size_bytes'          => $newSize,
            'original_size_bytes' => $attachment->original_size_bytes ?: $originalSize,
            'width'               => $meta['width'],
            'height'              => $meta['height'],
        ];
    }

    private function discardOriginal(MediaOptimizer $optimizer, Model $attachment, string $source): void
    {
        if ($attachment->path === $source) {
            return;   // we did not replace it
        }

        $optimizer->disk()->delete($source);
        $attachment->forceFill(['original_path' => null])->save();
    }

    /** Keep the optimized file beside the one it replaced. */
    private function directoryOf(Model $attachment): string
    {
        $source = $attachment->original_path ?: $attachment->path ?: 'cleaning/x';
        $dir    = trim(dirname($source), '.' . DIRECTORY_SEPARATOR);

        return $dir === '' ? 'cleaning' : $dir;
    }
}
