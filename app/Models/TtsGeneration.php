<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Geração de áudio da tela TTS (fora do request, como ClipGeneration no
 * editor): o job registra o plano de etapas (ejeção/carga de modelo, TTS,
 * STS) e a UI acompanha por polling. O áudio é provisório em
 * storage/app/tmp — entregue em base64 uma única vez e apagado.
 */
class TtsGeneration extends Model
{
    protected $fillable = [
        'user_id',
        'engine',
        'voice_id',
        'reference_voice_id',
        'text',
        'status',
        'stage',
        'steps',
        'error',
        'audio_path',
        'filename',
        'reference_name',
        'completed_at',
    ];

    protected $casts = [
        'steps' => 'array',
        'completed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function voice(): BelongsTo
    {
        return $this->belongsTo(Voice::class);
    }

    public function referenceVoice(): BelongsTo
    {
        return $this->belongsTo(ReferenceVoice::class);
    }

    /** Etapas do plano ainda não executadas/decididas (vazio = job não iniciou). */
    public function plannedSteps(): array
    {
        $steps = is_array($this->steps) && array_is_list($this->steps) ? $this->steps : [];

        return array_values(array_filter($steps));
    }

    public function absoluteAudioPath(): ?string
    {
        return $this->audio_path ? storage_path('app/'.$this->audio_path) : null;
    }
}
