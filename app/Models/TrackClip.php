<?php

namespace App\Models;

use Database\Factories\TrackClipFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrackClip extends Model
{
    /** @use HasFactory<TrackClipFactory> */
    use HasFactory;

    protected $fillable = [
        'track_id',
        'start_time',
        'end_time',
        'content',
        'media_path',
        'media_offset',
        'voice_id',
        'is_generated',
    ];

    protected function casts(): array
    {
        return [
            'start_time' => 'decimal:3',
            'end_time' => 'decimal:3',
            'is_generated' => 'boolean',
        ];
    }

    public function track(): BelongsTo
    {
        return $this->belongsTo(Track::class);
    }

    public function voice(): BelongsTo
    {
        return $this->belongsTo(Voice::class);
    }

    public function histories(): HasMany
    {
        return $this->hasMany(TrackClipHistory::class);
    }
}
