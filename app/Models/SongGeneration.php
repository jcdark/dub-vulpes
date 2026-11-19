<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Uma geração da canção na coluna de resultados do estúdio. Segue a máquina
 * de estados do app (pending → processing(stage…) → ready|failed — GUIA §11
 * do módulo de músicas). O áudio é PERSISTIDO (diferente da tela TTS/Voice
 * Lab, que são efêmeros): `audio_path` é relativo ao disco public e o
 * arquivo sobrevive entre sessões.
 */
class SongGeneration extends Model
{
    protected $fillable = [
        'song_id',
        'user_id',
        'engine',
        'status',
        'stage',
        'steps',
        'params',
        'lyrics_txt_path',
        'abc_path',
        'audio_path',
        'name',
        'duration_seconds',
        'is_favorite',
        'error',
        'warning',
        'completed_at',
    ];

    protected $casts = [
        'steps' => 'array',
        'params' => 'array',
        'is_favorite' => 'boolean',
        'duration_seconds' => 'float',
        'completed_at' => 'datetime',
    ];

    public function song(): BelongsTo
    {
        return $this->belongsTo(Song::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Favoritos primeiro (ordenam a coluna de resultados). */
    public function scopeFavorites(Builder $query): void
    {
        $query->orderByDesc('is_favorite');
    }

    /** Etapas do plano (json) para o modal de progresso — padrão TtsGeneration. */
    public function plannedSteps(): array
    {
        $steps = is_array($this->steps) && array_is_list($this->steps) ? $this->steps : [];

        return array_values(array_filter($steps));
    }

    public function absoluteAudioPath(): ?string
    {
        return $this->audio_path ? Storage::disk('public')->path($this->audio_path) : null;
    }

    public function audioUrl(): ?string
    {
        return $this->audio_path ? asset('storage/'.$this->audio_path) : null;
    }
}
