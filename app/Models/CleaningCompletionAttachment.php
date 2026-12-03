<?php

namespace App\Models;

use App\Models\Concerns\IsMediaAttachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CleaningCompletionAttachment extends Model
{
    use IsMediaAttachment;

    protected $fillable = [
        'cleaning_completion_id',
        'path',
    ];

    public function completion(): BelongsTo
    {
        return $this->belongsTo(CleaningCompletion::class, 'cleaning_completion_id');
    }
}
