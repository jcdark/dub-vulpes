<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Vínculo de uma voz canônica (voices) com um provedor específico
 * (ex.: provider='fish', provider_voice_id do catálogo Fish Audio).
 */
class VoiceBinding extends Model
{
    protected $fillable = ['voice_id', 'provider', 'provider_voice_id', 'status', 'metadata'];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function voice(): BelongsTo
    {
        return $this->belongsTo(Voice::class);
    }
}
