<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Calibração STS de uma voz de referência para UM motor de conversão
 * (linha única por voz+engine — StsParams gerencia criação/atualização).
 */
class ReferenceVoiceStsParam extends Model
{
    protected $fillable = [
        'reference_voice_id',
        'engine',
        'params',
    ];

    protected $casts = [
        'params' => 'array',
    ];

    public function referenceVoice(): BelongsTo
    {
        return $this->belongsTo(ReferenceVoice::class);
    }
}
