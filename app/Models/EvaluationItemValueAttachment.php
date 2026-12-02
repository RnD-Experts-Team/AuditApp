<?php

namespace App\Models;

use App\Models\Concerns\IsMediaAttachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EvaluationItemValueAttachment extends Model
{
    use IsMediaAttachment;

    protected $fillable = [
        'evaluation_item_value_id',
        'path',
    ];

    public function itemValue(): BelongsTo
    {
        return $this->belongsTo(EvaluationItemValue::class, 'evaluation_item_value_id');
    }
}
