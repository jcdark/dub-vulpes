<?php

namespace App\Models;

use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'name', 'description', 'cover_path', 'drive_folder_id', 'drive_linked_at'];

    protected $appends = ['cover_url'];

    protected $casts = [
        'drive_linked_at' => 'datetime',
    ];

    /** Projeto vinculado a uma pasta no Google Drive do usuário? */
    public function getDriveLinkedAttribute(): bool
    {
        return $this->drive_folder_id !== null;
    }

    public function getCoverUrlAttribute(): ?string
    {
        return $this->cover_path
            ? asset('storage/'.$this->cover_path)
            : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'project_tags');
    }

    public function chapters(): HasMany
    {
        return $this->hasMany(Chapter::class);
    }

    /** Canções do módulo de dublagem de músicas (irmãs dos capítulos). */
    public function songs(): HasMany
    {
        return $this->hasMany(Song::class);
    }
}
