<?php

namespace App\Models;

use Database\Factories\ChapterSplitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChapterSplit extends Model
{
    /** @use HasFactory<ChapterSplitFactory> */
    use HasFactory;

    protected $fillable = [
        'chapter_id',
        'clip_id',
        'user_id',
        'mode',
        'status',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
        ];
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function clip(): BelongsTo
    {
        return $this->belongsTo(TrackClip::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
