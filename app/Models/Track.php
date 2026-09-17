<?php

namespace App\Models;

use Database\Factories\TrackFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Track extends Model
{
    /** @use HasFactory<TrackFactory> */
    use HasFactory;

    protected $fillable = [
        'chapter_id',
        'type',
        'name',
        'is_muted',
        'volume',
        'voice_id',
        'reference_voice_id',
        'avatar',
    ];

    protected function casts(): array
    {
        return [
            'is_muted' => 'boolean',
            'volume' => 'decimal:2',
        ];
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function voice(): BelongsTo
    {
        return $this->belongsTo(Voice::class);
    }

    /** Voz de referência vinculada à track (timbre-alvo do STS; T5+). */
    public function referenceVoice(): BelongsTo
    {
        return $this->belongsTo(ReferenceVoice::class);
    }

    public function clips(): HasMany
    {
        return $this->hasMany(TrackClip::class);
    }
}
