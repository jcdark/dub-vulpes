<?php

namespace App\Models;

use Database\Factories\TrackClipHistoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrackClipHistory extends Model
{
    /** @use HasFactory<TrackClipHistoryFactory> */
    use HasFactory;

    protected $fillable = [
        'track_clip_id',
        'content',
        'media_path',
        'voice_id',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'generated_at' => 'datetime',
        ];
    }

    public function trackClip(): BelongsTo
    {
        return $this->belongsTo(TrackClip::class, 'track_clip_id');
    }

    public function voice(): BelongsTo
    {
        return $this->belongsTo(Voice::class);
    }
}
