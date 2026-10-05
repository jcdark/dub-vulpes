<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Grupo de trabalho: escolhido obrigatoriamente na criação de usuário
 * (tela inicial do app) e criável na hora pelo próprio modal do cadastro.
 */
class WorkGroup extends Model
{
    protected $fillable = ['name'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
