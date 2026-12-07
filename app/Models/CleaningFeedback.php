<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One written note from an auditor to a store's managers, kept on the record.
 *
 * This exists so the auditor stops sending remarks over WhatsApp: the message,
 * who wrote it, when, and whether the manager has read it all live here.
 */
class CleaningFeedback extends Model
{
    /**
     * Stated outright: Laravel reads "feedback" as uncountable and would look
     * for `cleaning_feedback`, while the migration creates `cleaning_feedbacks`.
     */
    protected $table = 'cleaning_feedbacks';

    protected $fillable = [
        'store_id',
        'cleaning_task_id',
        'evaluation_id',
        'body',
        'created_by',
        'read_at',
        'read_by',
    ];

    protected $casts = [
        'read_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(CleaningTask::class, 'cleaning_task_id');
    }

    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(Evaluation::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }
}
