<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The three attachment tables held exactly one thing: a path. That was
     * enough while attachments were small photos nobody ever deleted. It is not
     * enough once a video arrives: the file has to be compressed in the
     * background (so there is a status to track), the original has to be thrown
     * away afterwards (so there are two paths), and old files have to be swept
     * off the disk (so there is an archive date and a size to report on).
     *
     * `kind`/`status` are plain strings rather than enums on purpose — an enum
     * cannot be altered later without a table rewrite, and SQLite (used by the
     * test suite) cannot add a CHECK constraint through ALTER TABLE at all.
     */
    private const TABLES = [
        'cleaning_completion_attachments',
        'evaluation_item_value_attachments',
        'evaluation_chart_verdict_attachments',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                // image | video
                $table->string('kind', 16)->default('image');
                $table->string('mime', 128)->nullable();

                // The upload exactly as it arrived. Set while a compression job
                // is pending; deleted (and nulled) once `path` holds the
                // optimized copy. Kept on failure so nothing is ever lost.
                $table->string('original_path')->nullable();

                // A poster frame for video. It outlives the video itself: when
                // the archive sweep removes the clip, this stays, so the record
                // still shows what was photographed.
                $table->string('thumbnail_path')->nullable();

                $table->unsignedBigInteger('size_bytes')->nullable();
                $table->unsignedBigInteger('original_size_bytes')->nullable();
                $table->unsignedInteger('duration_seconds')->nullable();
                $table->unsignedInteger('width')->nullable();
                $table->unsignedInteger('height')->nullable();

                // pending | processing | ready | failed
                // Existing rows are already-usable images, hence the default.
                $table->string('status', 16)->default('ready');
                $table->text('error')->nullable();

                // Set by cleaning:archive-media once the heavy file is gone.
                $table->timestamp('archived_at')->nullable();
                // Set once even the thumbnail is gone; the row itself stays, so
                // the history still says a photo WAS taken on that day.
                $table->timestamp('purged_at')->nullable();
            });

            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->index(['status'], substr(md5($name), 0, 8) . '_status_idx');
                $table->index(['archived_at'], substr(md5($name), 0, 8) . '_archived_idx');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex(substr(md5($name), 0, 8) . '_status_idx');
                $table->dropIndex(substr(md5($name), 0, 8) . '_archived_idx');
                $table->dropColumn([
                    'kind', 'mime', 'original_path', 'thumbnail_path',
                    'size_bytes', 'original_size_bytes', 'duration_seconds',
                    'width', 'height', 'status', 'error', 'archived_at', 'purged_at',
                ]);
            });
        }
    }
};
