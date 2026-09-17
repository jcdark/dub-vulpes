<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserSetting extends Model
{
    protected $table = 'settings';

    protected $fillable = ['user_id', 'key', 'value'];

    protected $casts = [
        'value' => 'encrypted',
    ];
}
