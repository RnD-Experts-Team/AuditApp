<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CleaningTask extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'description',
        'link',
        'weight',
        'photo_required',
        // rule
        'frequency',
        'interval',
        'week_days',
        'interval_hours',
        'starts_at',
        'ends_at',
        'due_time',
        'created_by',
    ];

    protected $casts = [
        'weight'         => 'integer',
        'photo_required' => 'boolean',
        'interval'       => 'integer',
        'week_days'      => 'array',
        'interval_hours' => 'integer',
        'starts_at'      => 'date',
        'ends_at'        => 'date',
    ];

    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'cleaning_task_stores')->withTimestamps();
    }

    public function completions(): HasMany
    {
        return $this->hasMany(CleaningCompletion::class);
    }

    /**
     * The moment this task stops being on time, for a period ending on
     * $periodEnd.
     *
     * With a due_time it is that clock time on the period's last day; without
     * one it is the end of that day, which is how the whole module behaved
     * before due_time did anything. Everything that asks "late?" or "overdue?"
     * goes through here, so the two questions can never drift apart.
     *
     * The frequency is deliberately not consulted: periodBounds() already
     * collapses daily, weekly and monthly into one end date, so the same line
     * is correct for all of them.
     */
    public function deadlineFor(CarbonInterface $periodEnd): Carbon
    {
        $end = Carbon::parse($periodEnd)->startOfDay();

        return $this->due_time
            ? $end->setTimeFromTimeString($this->due_time)
            : $end->endOfDay();
    }

    /** Does this task carry a clock deadline at all? */
    public function hasDueTime(): bool
    {
        return !empty($this->due_time);
    }

    /**
     * due_time as HH:MM for the API, or null. The column is a TIME, so it
     * arrives as "10:00:00" and no client wants to parse the seconds off.
     */
    public function dueTimeShort(): ?string
    {
        return $this->due_time ? substr((string) $this->due_time, 0, 5) : null;
    }

    /**
     * The SUGGESTED default for photo_required, used only when the client does
     * not state one. It is no longer the rule: the client owns this flag per
     * task (an hourly task rarely warrants proof, a daily "Parking" sweep does
     * not either), and CleaningTaskController only falls back here.
     */
    public static function photoRequiredFor(string $frequency): bool
    {
        return $frequency !== 'hourly';
    }
}
