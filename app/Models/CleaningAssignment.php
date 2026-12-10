<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One employee the manager put against one task for one period.
 *
 * Advisory on purpose: nothing here is ever consulted before allowing a task to
 * be completed. It is read to show the plan, to pre-fill "who did it", and to
 * export the sheet the manager sends to the shift.
 */
class CleaningAssignment extends Model
{
    protected $fillable = [
        'cleaning_task_id',
        'store_id',
        'period_start',
        'employee_id',
        'assigned_by_user_id',
    ];

    protected $casts = [
        'period_start' => 'date',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(CleaningTask::class, 'cleaning_task_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
