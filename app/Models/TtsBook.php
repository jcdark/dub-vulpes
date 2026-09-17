<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * "Livro" da tela TTS: grupo de áudios gerados salvos pelo usuário.
 */
class TtsBook extends Model
{
    protected $fillable = ['user_id', 'name'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function audios(): HasMany
    {
        return $this->hasMany(TtsBookAudio::class);
    }
}
