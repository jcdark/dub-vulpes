<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserSetting;

/**
 * Preferências por usuário (tabela settings). Valores são SEMPRE
 * criptografados no banco (cast encrypted) — chaves de API moram aqui.
 */
class SettingsRepository
{
    /** @var array<string, ?string> cache em memória por request: "{userId}.{key}" */
    protected array $cache = [];

    public function get(User $user, string $key, ?string $default = null): ?string
    {
        $cacheKey = $user->id.'.'.$key;

        if (! array_key_exists($cacheKey, $this->cache)) {
            $setting = UserSetting::query()
                ->where('user_id', $user->id)
                ->where('key', $key)
                ->first();

            $this->cache[$cacheKey] = $setting?->value;
        }

        $value = $this->cache[$cacheKey];

        return ($value === null || $value === '') ? $default : $value;
    }

    /** null ou '' remove o setting. */
    public function set(User $user, string $key, ?string $value): void
    {
        $cacheKey = $user->id.'.'.$key;

        if ($value === null || $value === '') {
            UserSetting::query()
                ->where('user_id', $user->id)
                ->where('key', $key)
                ->delete();

            unset($this->cache[$cacheKey]);

            return;
        }

        UserSetting::query()->updateOrCreate(
            ['user_id' => $user->id, 'key' => $key],
            ['value' => $value],
        );

        $this->cache[$cacheKey] = $value;
    }
}
