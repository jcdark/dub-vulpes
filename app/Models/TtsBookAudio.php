<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Áudio TTS salvo em um livro: arquivo permanente (disco público) + título
 * de identificação + metadados da geração (motor/voz/referência/duração).
 */
class TtsBookAudio extends Model
{
    /** Laravel não pluraliza "audio" (incontável): nome explícito da tabela. */
    protected $table = 'tts_book_audios';

    protected $fillable = [
        'tts_book_id',
        'title',
        'audio_path',
        'engine',
        'voice_name',
        'reference_name',
        'duration_seconds',
    ];

    protected $appends = ['audio_url'];

    public function getAudioUrlAttribute(): string
    {
        return Storage::disk('public')->url($this->audio_path);
    }

    /** Caminho absoluto do arquivo no disco público. */
    public function absoluteAudioPath(): string
    {
        return Storage::disk('public')->path($this->audio_path);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(TtsBook::class, 'tts_book_id');
    }
}
