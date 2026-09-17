<?php

namespace App\Models;

use Database\Factories\ProjectTagFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectTag extends Model
{
    /** @use HasFactory<ProjectTagFactory> */
    use HasFactory;

    protected $fillable = ['tag_id', 'project_id'];

    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
