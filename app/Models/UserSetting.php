<?php

namespace App\Models;

use App\Casts\EncryptedOrNull;
use Illuminate\Database\Eloquent\Model;

class UserSetting extends Model
{
    protected $table = 'settings';

    protected $fillable = ['user_id', 'key', 'value'];

    protected $casts = [
        // EncryptedOrNull em vez de 'encrypted': com a chave de criptografia
        // por máquina do desktop, settings gravadas por uma versão anterior
        // decriptam para null (recadastro) em vez de derrubar a tela
        'value' => EncryptedOrNull::class,
    ];
}
