<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Marcador da timeline do editor: ponto nomeado no tempo do capítulo
 * (linha azul ponta a ponta, criado pelo menu de contexto da timeline).
 */
class TimelineMarker extends Model
{
    protected $fillable = [
        'chapter_id',
        'user_id',
        'time',
        'name',
    ];

    protected $casts = [
        'time' => 'float',
    ];

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
