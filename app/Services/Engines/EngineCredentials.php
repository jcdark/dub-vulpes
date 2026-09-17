<?php

namespace App\Services\Engines;

use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Tts\CloudTtsProvider;
use App\Services\Tts\TtsManager;

/**
 * Resolução de chave de API por engine: setting do usuário (encrypted) →
 * fallback global do .env/config → null. A chave nunca deve ir ao frontend —
 * use source()/mask() para expor estado.
 */
class EngineCredentials
{
    public function __construct(
        protected TtsManager $manager,
        protected SettingsRepository $settings,
    ) {}

    public function resolve(?User $user, string $engine): ?string
    {
        $settingKey = $this->credentialSettingKey($engine);

        if ($user !== null && $settingKey !== null) {
            $userKey = $this->settings->get($user, $settingKey);
            if ($userKey !== null && $userKey !== '') {
                return $userKey;
            }
        }

        return $this->globalFallback($engine);
    }

    /** 'user' | 'global' | null */
    public function source(?User $user, string $engine): ?string
    {
        $settingKey = $this->credentialSettingKey($engine);

        if ($user !== null && $settingKey !== null && ($this->settings->get($user, $settingKey) ?? '') !== '') {
            return 'user';
        }

        return $this->globalFallback($engine) !== null ? 'global' : null;
    }

    public function mask(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        if (strlen($key) <= 8) {
            return substr($key, 0, 2).'…';
        }

        return substr($key, 0, 3).'…'.substr($key, -4);
    }

    protected function credentialSettingKey(string $engine): ?string
    {
        $provider = $this->manager->engine($engine);

        return $provider instanceof CloudTtsProvider ? $provider->credentialSettingKey() : null;
    }

    protected function globalFallback(string $engine): ?string
    {
        $provider = $this->manager->engine($engine);
        $value = $provider instanceof CloudTtsProvider ? $provider->globalFallback() : null;

        return ($value !== null && $value !== '') ? $value : null;
    }
}
