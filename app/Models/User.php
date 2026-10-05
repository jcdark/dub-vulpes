<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'work_group_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /** is_admin (acessor) vai junto no JSON compartilhado com o frontend. */
    protected $appends = ['is_admin'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Profile (Perfil) é sinônimo de Role na Spatie.
     * Um usuário pertence a um único Profile e herda suas permissões.
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function voices(): HasMany
    {
        return $this->hasMany(Voice::class);
    }

    public function referenceVoices(): HasMany
    {
        return $this->hasMany(ReferenceVoice::class);
    }

    public function ttsBooks(): HasMany
    {
        return $this->hasMany(TtsBook::class);
    }

    public function ttsGenerations(): HasMany
    {
        return $this->hasMany(TtsGeneration::class);
    }

    /**
     * Grupo de trabalho: escolhido (obrigatório) na criação do usuário e
     * criável na hora pelo modal da própria tela de cadastro.
     */
    public function workGroup(): BelongsTo
    {
        return $this->belongsTo(WorkGroup::class);
    }

    public function profile()
    {
        return $this->morphToMany(
            config('permission.models.role'),
            'model',
            config('permission.table_names.model_has_roles'),
            config('permission.column_names.model_morph_key'),
            'role_id'
        );
    }

    public function getProfileAttribute(): ?Role
    {
        return $this->roles->first();
    }

    /**
     * Atribui um único Profile ao usuário (substitui qualquer anterior).
     */
    public function assignProfile(Role|string $profile): static
    {
        $this->syncRoles([$profile]);

        return $this;
    }

    /**
     * Admin = portador do Profile "Admin" (chave da sessão administrativa).
     */
    protected function isAdmin(): Attribute
    {
        return Attribute::get(
            fn () => $this->hasRole('Admin'),
        );
    }
}
