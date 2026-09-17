<?php

namespace App\Services\Tts;

/**
 * Engine de TTS em nuvem autenticada por chave de API por usuário
 * (tabela settings, encrypted), com fallback global do .env.
 */
interface CloudTtsProvider extends TtsProvider
{
    /** Chave de setting por usuário (App\Support\SettingKeys). */
    public function credentialSettingKey(): string;

    /** Chave global de config/env (fallback) ou null. */
    public function globalFallback(): ?string;

    /**
     * Valida a chave candidata na API real.
     *
     * @return array{ok: bool, label: ?string, detail: ?string}
     */
    public function verifyKey(string $apiKey): array;
}
