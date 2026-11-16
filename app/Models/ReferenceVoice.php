<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Voz de referência da biblioteca do usuário: clipe de áudio (timbre-alvo do
 * STS) + nome + foto de avatar. Áudio em storage/app/public/referencias.
 */
class ReferenceVoice extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'language',
        'avatar_path',
        'audio_path',
        'segments',
    ];

    protected $casts = [
        // Faixas [{name, start, end}] de cada material dentro do clipe
        // concatenado — o que permite remover um áudio específico
        'segments' => 'array',
    ];

    protected $appends = ['avatar_url', 'audio_url'];

    public function getAvatarUrlAttribute(): ?string
    {
        if (! $this->avatar_path) {
            return null;
        }

        // Capa de voz do Fish Audio é guardada como URL (CDN do catálogo)
        return str_starts_with($this->avatar_path, 'http')
            ? $this->avatar_path
            : Storage::disk('public')->url($this->avatar_path);
    }

    public function getAudioUrlAttribute(): string
    {
        return Storage::disk('public')->url($this->audio_path);
    }

    /** Caminho absoluto do clipe no disco público (consumo pelo STS). */
    public function absoluteAudioPath(): string
    {
        return Storage::disk('public')->path($this->audio_path);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
