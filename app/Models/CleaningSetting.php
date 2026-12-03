<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Scoring settings that can be changed at runtime — no code edit, no deploy.
 *
 * Read through CleaningSetting::get(). The whole table is loaded once per
 * request and cached in memory, because buildGrid() asks for these values once
 * per store row and a query each time would be silly for four rows.
 */
class CleaningSetting extends Model
{
    protected $table = 'cleaning_settings';

    protected $fillable = ['key', 'value', 'updated_by'];

    /**
     * The shipped defaults. A key missing from the table falls back to here, so
     * the system is fully functional before anyone has ever saved a setting —
     * and a typo in the table can never take scoring down.
     */
    public const DEFAULTS = [
        // 'average' = (items + chart) / 2   ·   'excel' = the old commitment-point formula
        'score_formula' => 'average',

        // How the two sides split the final score. Must add up to 100.
        'items_share' => '50',
        'chart_share' => '50',

        // ── "the auditor cannot pass a task the store never marked complete" ──
        //
        // Master switch. 'false' restores the old behaviour exactly, in one row,
        // with no deploy — which is the point: if a client's stores turn out to
        // log far less reliably than they believe, the rule can be lifted while
        // we talk to them instead of under deploy pressure.
        'chart_requires_completion' => 'true',

        // What counts as "done" when a task is due several times in one report
        // period. A daily task is due seven times inside one week:
        //
        //   any        at least one logged               (1 of 7 is enough)  ← default
        //   all        every occurrence logged           (7 of 7)
        //   threshold  at least completion_threshold %   (e.g. 80 → 6 of 7)
        //
        // `any` is the default because the client's rule is simply "did the
        // store do this task or not" — the auditor evaluates the work, not the
        // store's logging discipline. Counting occurrences turned the grid into
        // a "1/5" scoreboard nobody asked for. The stricter options stay
        // available if that ever changes.
        'completion_rule'      => 'any',
        'completion_threshold' => '100',

        // ── media: uploads, compression, retention ──
        //
        // These live here rather than in config/cleaning.php for one reason the
        // client stated himself: "leave me this option, I can control it". How
        // long proof is kept is a business decision that will change — once the
        // disk fills, once an audit asks for a longer trail — and it must never
        // need a developer and a deploy.

        // Biggest single upload accepted, in MB. Deliberately generous: the
        // rule is "let him upload it, then shrink it", not "refuse him".
        // PHP's upload_max_filesize / post_max_size must be at least this.
        'media_max_upload_mb' => '200',

        // Longest video accepted, in seconds. A clip beyond this is refused at
        // upload rather than silently truncated — the person filming should
        // know their proof was not what got stored.
        'media_video_max_seconds' => '120',

        // ffmpeg quality knob. Higher = smaller file, worse picture. 28 at 720p
        // is roughly 90% smaller than a phone's original and still clearly
        // readable for "is this floor clean".
        'media_video_crf' => '28',

        // Longest edge, in pixels, that video and photos are scaled down to.
        'media_video_max_height' => '720',
        'media_image_max_edge'   => '1600',

        // ── retention (cleaning:archive-media) ──

        // Master switch. 'false' stops the nightly sweep entirely, in one row,
        // without touching the schedule — the escape hatch if a client ever
        // says "stop deleting anything until we have talked".
        'media_auto_archive' => 'true',

        // Days before the heavy file (video, full-size image) is removed and
        // only the thumbnail is kept. The record of the completion itself is
        // NEVER touched by this — only the file.
        'media_archive_after_days' => '14',

        // Days before even the thumbnail goes. '0' = never purge.
        'media_delete_after_days' => '90',

        // ── due time on a task ──
        //
        // The client's ask, in his words: some tasks need a time, some do not,
        // and he decides which. The per-task choice lives on the task itself
        // (cleaning_tasks.due_time, null = none). These three only shape how
        // that choice is offered and what it costs.

        // false hides the due-time field from the task form entirely, for a
        // client who decides he never wants deadlines.
        'task_due_time_enabled' => 'true',

        // Pre-filled in the form when creating a task, so a chain that always
        // wants "by 10:00" types it once instead of every time. Empty = the
        // form opens on "no deadline".
        'task_default_due_time' => '',

        // Does a late completion still count as done when scoring?
        //
        // true (the default) matches the rule the module already follows: late
        // work is reported, not erased — a store that cleaned at 10:05 cleaned.
        // false makes lateness cost the task's weight, which changes every
        // store's number the moment it is switched, so it stays off until the
        // client asks for it with that consequence in mind.
        'task_late_counts_as_done' => 'true',

        // Days after an evaluation is finalized during which its files are
        // untouchable, whatever the ages above say. A store that is disputing
        // its score must still be able to see what it was scored on.
        'media_protect_finalized_days' => '30',
    ];

    /** @var array<string,string>|null */
    private static ?array $cache = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        return static::values()[$key] ?? $default ?? self::DEFAULTS[$key] ?? null;
    }

    public static function getInt(string $key): int
    {
        return (int) static::get($key);
    }

    public static function getBool(string $key): bool
    {
        return filter_var(static::get($key), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array<string,string>
     */
    public static function values(): array
    {
        if (static::$cache !== null) {
            return static::$cache;
        }

        try {
            $stored = static::query()->pluck('value', 'key')->all();
        } catch (Throwable $e) {
            // Table not migrated yet (or unreachable) — never let settings take
            // scoring down; the defaults are always a valid configuration.
            $stored = [];
        }

        return static::$cache = array_merge(self::DEFAULTS, array_filter(
            $stored,
            fn ($v) => $v !== null && $v !== ''
        ));
    }

    public static function put(string $key, mixed $value, ?int $userId = null): void
    {
        static::updateOrCreate(
            ['key' => $key],
            ['value' => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 'updated_by' => $userId],
        );

        static::flush();
    }

    public static function flush(): void
    {
        static::$cache = null;
    }
}
