<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um verso da grade de letra (Romaji | pt-BR — etapa S2). `section_tag`
 * vira a tag [verse]/[chorus]/… no letra_ptbr.txt montado pelo
 * LyricsBuilder; `/` na coluna pt-BR vira quebra de linha real.
 */
class SongLine extends Model
{
    protected $fillable = [
        'song_id',
        'position',
        'romaji',
        'lyrics_pt',
        'section_tag',
        'moras',
        'syllables',
    ];

    public function song(): BelongsTo
    {
        return $this->belongsTo(Song::class);
    }
}
