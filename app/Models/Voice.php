<?php

namespace App\Models;

use Database\Factories\VoiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Voice extends Model
{
    /** @use HasFactory<VoiceFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'description',
        'reference_audio_path',
        'fish_audio_voice_id',
        'example_text',
        'local_engine',
        'audio_example_text',
        'avatar',
        'language',
        'tags',
    ];

    protected $casts = [
        'tags' => 'array',
    ];

    protected $appends = ['avatar_url', 'capabilities'];

    public function getAvatarUrlAttribute(): ?string
    {
        if (! $this->avatar) {
            return null;
        }

        return str_starts_with($this->avatar, 'http')
            ? $this->avatar
            : asset('storage/'.$this->avatar);
    }

    /**
     * A voz funciona como locutor na engine informada?
     * fish = binding/coluna legada; fish_speech = referência + texto do clipe
     * (in-context learning); demais engines locais = clipe de referência.
     */
    public function supportsTts(string $engine): bool
    {
        if ($engine === 'fish') {
            if ($this->relationLoaded('bindings')) {
                return $this->bindings->contains(
                    fn ($binding) => $binding->provider === 'fish' && ! empty($binding->provider_voice_id)
                ) || ! empty($this->fish_audio_voice_id);
            }

            return ! empty($this->fish_audio_voice_id)
                || $this->bindings()->where('provider', 'fish')->whereNotNull('provider_voice_id')->exists();
        }

        // Fish Speech e Drama-3 clonam por referência in-context: exigem o
        // clipe canônico E o texto do clipe (reference_text do modelo)
        if (str_starts_with($engine, 'fish_speech') || $engine === 'drama3') {
            return $this->supportsSts() && ! empty($this->example_text);
        }

        return $this->supportsSts();
    }

    /** STS e engines locais precisam do clipe de referência canônico. */
    public function supportsSts(): bool
    {
        return $this->reference_audio_path !== null;
    }

    /**
     * @return array{fish: bool, local: bool, sts: bool, fish_voice_id: ?string}
     */
    public function getCapabilitiesAttribute(): array
    {
        return [
            'fish' => $this->supportsTts('fish'),
            'local' => $this->supportsSts(),
            'sts' => $this->supportsSts(),
            'fish_voice_id' => $this->fish_audio_voice_id,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class);
    }

    public function tracks(): HasMany
    {
        return $this->hasMany(Track::class);
    }

    public function bindings(): HasMany
    {
        return $this->hasMany(VoiceBinding::class);
    }

    public function binding(string $provider): ?VoiceBinding
    {
        if ($this->relationLoaded('bindings')) {
            return $this->bindings->firstWhere('provider', $provider);
        }

        return $this->bindings()->where('provider', $provider)->first();
    }
}
