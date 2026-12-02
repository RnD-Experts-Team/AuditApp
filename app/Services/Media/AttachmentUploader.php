<?php

namespace App\Services\Media;

use App\Jobs\OptimizeMediaAttachment;
use App\Models\CleaningSetting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Stores one uploaded photo or video against a parent row and queues it for
 * compression.
 *
 * One class for all three attachment tables, because the only thing that
 * differs between them is which relation the row hangs off. Everything that
 * matters — what is accepted, what is recorded, what happens next — must be
 * identical, or a video uploaded on an evaluation would quietly skip the
 * compression that one uploaded on a completion gets.
 */
class AttachmentUploader
{
    public function __construct(private readonly MediaOptimizer $optimizer)
    {
    }

    /**
     * Validation rules for a file field, built from the runtime settings so the
     * client's own ceiling is the one actually enforced.
     *
     * @return array<int,string>
     */
    public static function fileRules(): array
    {
        $mimes = array_merge(
            (array) config('cleaning.media.image_mimes', []),
            (array) config('cleaning.media.video_mimes', []),
        );

        return [
            'file',
            'mimetypes:' . implode(',', $mimes),
            // Laravel's max: is in kilobytes.
            'max:' . (CleaningSetting::getInt('media_max_upload_mb') ?: 200) * 1024,
        ];
    }

    /**
     * @param  HasMany  $relation  e.g. $completion->attachments()
     * @param  UploadedFile[]  $files
     * @return Model[]  the created attachment rows
     */
    public function storeMany(HasMany $relation, array $files, string $directory): array
    {
        $created = [];

        foreach ($files as $file) {
            $created[] = $this->store($relation, $file, $directory);
        }

        return $created;
    }

    public function store(HasMany $relation, UploadedFile $file, string $directory): Model
    {
        $isVideo = $this->isVideo($file);

        if ($isVideo) {
            $this->assertVideoIsShortEnough($file);
        }

        $disk = (string) config('cleaning.media.disk', 'public');
        $path = $file->store($directory, $disk);

        /** @var Model $attachment */
        $attachment = $relation->create([
            'path'                => $path,
            // Both point at the same file for now. The job writes a new `path`
            // and then deletes `original_path` — until it does, the record is
            // fully usable, which is why the upload can return immediately.
            'original_path'       => $path,
            'kind'                => $isVideo ? 'video' : 'image',
            'mime'                => $file->getClientMimeType(),
            'size_bytes'          => $file->getSize(),
            'original_size_bytes' => $file->getSize(),
            'status'              => 'pending',
        ]);

        OptimizeMediaAttachment::dispatch($attachment::class, $attachment->getKey());

        return $attachment;
    }

    private function isVideo(UploadedFile $file): bool
    {
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());

        return str_starts_with($mime, 'video/')
            || in_array($mime, (array) config('cleaning.media.video_mimes', []), true);
    }

    /**
     * Refuse an over-long clip up front rather than truncating it silently.
     *
     * Someone who filmed four minutes of a walk-through and had it cut to two
     * would believe they had submitted proof they had not. Told at upload, they
     * film it again.
     */
    private function assertVideoIsShortEnough(UploadedFile $file): void
    {
        $limit = CleaningSetting::getInt('media_video_max_seconds') ?: 120;
        $probe = $this->optimizer->probe($file->getRealPath());

        // No ffprobe (a dev box without ffmpeg) => accept it. The duration cap
        // is a courtesy; blocking every upload because a binary is missing is
        // not.
        if ($probe === null || $probe['duration'] <= 0) {
            return;
        }

        if ($probe['duration'] > $limit) {
            throw ValidationException::withMessages([
                'photos' => "The video is {$probe['duration']} seconds long; the limit is {$limit}. "
                    . 'Record a shorter clip, or raise the limit in the cleaning settings.',
            ]);
        }
    }
}
