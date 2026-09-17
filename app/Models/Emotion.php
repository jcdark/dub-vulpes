<?php

namespace App\Models;

use Database\Factories\EmotionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Emotion extends Model
{
    /** @use HasFactory<EmotionFactory> */
    use HasFactory;

    protected $fillable = [
        'emotion_br',
        'emotion_en',
        'emotion_es',
        'emotion_fr',
        'emotion_ch',
    ];
}
