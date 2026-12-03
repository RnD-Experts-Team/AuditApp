<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

/**
 * Shared behaviour for the three attachment tables (completion, item value,
 * chart verdict). They are separate tables because they hang off separate
 * parents, but as FILES they are the same thing and must be optimized and
 * swept by the same rules — so the rules live here once.
 */
trait IsMediaAttachment
{
    public static function bootIsMediaAttachment(): void
    {
        // Deleting the row has always left the file behind. That is the single
        // largest reason the disk never stopped growing, so the file goes with
        // the row from now on.
        static::deleting(function ($attachment) {
            $attachment->deleteFiles();
        });
    }

    public function initializeIsMediaAttachment(): void
    {
        $this->mergeFillable([
            'kind', 'mime', 'original_path', 'thumbnail_path',
            'size_bytes', 'original_size_bytes', 'duration_seconds',
            'width', 'height', 'status', 'error', 'archived_at', 'purged_at',
        ]);

        $this->mergeCasts([
            'size_bytes'          => 'integer',
            'original_size_bytes' => 'integer',
            'duration_seconds'    => 'integer',
            'width'               => 'integer',
            'height'              => 'integer',
            'archived_at'         => 'datetime',
            'purged_at'           => 'datetime',
        ]);
    }

    public function isVideo(): bool
    {
        return $this->kind === 'video';
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** Still waiting on, or inside, the compression job. */
    public function isProcessing(): bool
    {
        return in_array($this->status, ['pending', 'processing'], true);
    }

    /**
     * What the frontend should show. While a video is still compressing there
     * is no optimized file yet, so the original is served — the auditor sees
     * the clip immediately and the swap happens underneath them.
     */
    public function displayPath(): ?string
    {
        return $this->path ?: $this->original_path;
    }

    /**
     * Every file this row owns, for deletion.
     *
     * @return string[]
     */
    public function filePaths(): array
    {
        return array_values(array_filter([
            $this->path,
            $this->original_path,
            $this->thumbnail_path,
        ]));
    }

    /**
     * Remove this row's files from disk. Safe to call twice.
     */
    public function deleteFiles(): void
    {
        $disk = Storage::disk('public');

        foreach ($this->filePaths() as $path) {
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        }
    }

    /**
     * What a client needs to render this attachment.
     *
     * The API used to hand out a bare URL string per photo, which was enough
     * while every attachment was a photo that existed. It is not enough now: a
     * client has to know whether to draw an <img> or a <video>, that a file may
     * still be compressing, and that an archived one has no file left — none of
     * which can be guessed from a URL.
     *
     * @return array<string,mixed>
     */
    public function toApiArray(): array
    {
        $display = $this->displayPath();

        return [
            'id'               => $this->getKey(),
            'kind'             => $this->kind ?: 'image',
            'status'           => $this->status ?: 'ready',
            'url'              => $display ? '/storage/' . ltrim($display, '/') : null,
            'thumbnail_url'    => $this->thumbnail_path ? '/storage/' . ltrim($this->thumbnail_path, '/') : null,
            'mime'             => $this->mime,
            'size_bytes'       => $this->size_bytes,
            'duration_seconds' => $this->duration_seconds,
            'width'            => $this->width,
            'height'           => $this->height,
            // The heavy file has been swept; the record of it remains.
            'archived'         => $this->archived_at !== null,
        ];
    }

    /** Rows whose heavy file is still on disk. */
    public function scopeNotArchived(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    /** Rows already archived but still holding a thumbnail. */
    public function scopeArchivedNotPurged(Builder $query): Builder
    {
        return $query->whereNotNull('archived_at')->whereNull('purged_at');
    }
}
