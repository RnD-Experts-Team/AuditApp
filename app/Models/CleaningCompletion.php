<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a store LOGGED for a task in one period. "pending" and "overdue" are
 * still derived on read (see CleaningDueService) — they have no row.
 *
 * A row used to mean one thing: done. It now carries `state`:
 *
 *   done      the work was carried out
 *   not_done  the manager declared it would not be, and said why
 *
 * Every query that means "was this done?" must therefore say so — use the
 * done() scope. A query that forgets counts a declared-not-done task as
 * completed, which silently inflates the score. The scope exists so that is a
 * visible omission rather than an invisible default.
 */
class CleaningCompletion extends Model
{
    public const STATE_DONE     = 'done';
    public const STATE_NOT_DONE = 'not_done';

    /**
     * Why a manager says a task will not be done.
     *
     * 'other' is the escape hatch and is the only one that forces a note — the
     * rest are self-explanatory, and demanding prose for "store closed" would
     * only teach people to type a full stop.
     */
    public const REASONS = [
        'store_closed',
        'equipment_down',
        'not_applicable',
        'other',
    ];

    protected $fillable = [
        'cleaning_task_id',
        'store_id',
        'state',
        'period_start',
        'period_end',
        'completed_at',
        // The USER who logged this row: who completed it, or who declared it
        // not done. One column, because a row is only ever logged once.
        'completed_by_user_id',
        'note',
        'reason_code',
        'reason_note',
        'due_at',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end'   => 'date',
        'completed_at' => 'datetime',
        // The deadline frozen when this was logged; null = the task had none.
        'due_at'       => 'datetime',
    ];

    /**
     * Only rows that mean "the work was carried out".
     *
     * Every read that feeds a status, a score or a report goes through here.
     */
    public function scopeDone(Builder $query): Builder
    {
        return $query->where('state', self::STATE_DONE);
    }

    /** Only rows where the manager declared the task would not be done. */
    public function scopeNotDone(Builder $query): Builder
    {
        return $query->where('state', self::STATE_NOT_DONE);
    }

    public function isDone(): bool
    {
        return $this->state === self::STATE_DONE;
    }

    public function isNotDone(): bool
    {
        return $this->state === self::STATE_NOT_DONE;
    }

    /**
     * Was the work logged after the deadline that applied at the time?
     *
     * A declared task is never "late": nothing was carried out, so there is no
     * moment to compare against the deadline.
     */
    public function isLate(): bool
    {
        return $this->isDone()
            && $this->due_at
            && $this->completed_at
            && $this->completed_at->gt($this->due_at);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(CleaningTask::class, 'cleaning_task_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * The user who pressed the button: Complete, or Can't Do.
     *
     * NOT the employees — they are who did the work. This is who put it on
     * record, which is the question an auditor asks when the record is wrong.
     * Null on rows written before the column was filled, and on anything a
     * script created; a missing name is reported as missing, never guessed.
     */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }

    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'cleaning_completion_employees')->withTimestamps();
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(CleaningCompletionAttachment::class);
    }
}
