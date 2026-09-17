<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoiceDescriptor extends Model
{
    protected $fillable = [
        'name_pt',
        'name_en',
        'name_es',
        'name_fr',
        'name_ch',
    ];
}
