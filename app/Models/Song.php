<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Canção do módulo de dublagem de músicas (covers) — irmã dos capítulos,
 * filha de projeto (docs/MODULO_MUSICAS). A mídia fica no disco public:
 * storage/app/public/projects/{project_id}/songs/{id}/… (original, stems,
 * letra, score, geracoes). `active_audio_source` escolhe entre o original
 * e o stem vocal extraído (S1) para partitura/geração.
 */
class Song extends Model
{
    protected $fillable = [
        'project_id',
        'name',
        'position',
        'original_audio_path',
        'original_duration_seconds',
        'vocal_audio_path',
        'instrumental_audio_path',
        'extract_status',
        'extract_error',
        'extracted_at',
        'active_audio_source',
        'style',
        'last_params',
        'score_abc_path',
        'score_source',
        'score_status',
        'score_error',
    ];

    protected $casts = [
        'last_params' => 'array',
        'extracted_at' => 'datetime',
        'original_duration_seconds' => 'float',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return HasMany<SongLine> ordenado pelos versos da grade. */
    public function lines(): HasMany
    {
        return $this->hasMany(SongLine::class)->orderBy('position')->orderBy('id');
    }

    public function generations(): HasMany
    {
        return $this->hasMany(SongGeneration::class);
    }

    /** Última geração (badge da listagem). */
    public function latestGeneration(): HasOne
    {
        return $this->hasOne(SongGeneration::class)->latestOfMany();
    }

    /** Caminho do áudio ATIVO (original × vocal conforme active_audio_source). */
    public function activeAudioPath(): ?string
    {
        return $this->active_audio_source === 'vocal'
            ? $this->vocal_audio_path
            : $this->original_audio_path;
    }

    /** A grade de letra tem ao menos um verso com texto? */
    public function hasAnyLyrics(): bool
    {
        return $this->lines()->where('lyrics_pt', '!=', '')->exists();
    }
}
