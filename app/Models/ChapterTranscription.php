<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChapterTranscription extends Model
{
    protected $fillable = [
        'chapter_id',
        'user_id',
        'status',
        'error',
        'language',
        'model',
        'device',
        'json_path',
        'srt_path',
        'segments_count',
        'duration_seconds',
        'completed_at',
    ];

    protected $casts = [
        'completed_at' => 'datetime',
        'segments_count' => 'integer',
        'duration_seconds' => 'decimal:3',
    ];

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
