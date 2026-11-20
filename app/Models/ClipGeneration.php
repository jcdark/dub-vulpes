<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClipGeneration extends Model
{
    protected $fillable = [
        'clip_id',
        'track_id',
        'user_id',
        'kind',
        'engine',
        'voice_id',
        'style',
        'model',
        'speed',
        'pitch',
        'strategy',
        'text',
        'target_track_id',
        'status',
        'stage',
        'steps',
        'error',
        'warning',
        'media_path',
        'completed_at',
    ];

    protected $casts = [
        'steps' => 'array',
        'speed' => 'float',
        'pitch' => 'float',
        'completed_at' => 'datetime',
    ];

    /** Etapas do plano calculado no início do job (vazio = job antigo/não iniciado). */
    public function plannedSteps(): array
    {
        $steps = is_array($this->steps) && array_is_list($this->steps) ? $this->steps : [];

        return array_values(array_filter($steps));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function clip(): BelongsTo
    {
        return $this->belongsTo(TrackClip::class, 'clip_id');
    }

    public function voice(): BelongsTo
    {
        return $this->belongsTo(Voice::class);
    }
}
