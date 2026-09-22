<?php

namespace App\Support;

use App\Models\UserSetting;

/**
 * Token do Hugging Face usado pelos processos Python (runner, sidecars, jobs
 * e instalador de engines) via env FISHDUB_HF_TOKEN. Fontes, em ordem de
 * precedência: o token salvo em Configurações → Sistema (settings, cifrado —
 * a "especialização" do Dub Volpes), o arquivo legado gravado na primeira
 * abertura do desktop (storage/app/hf-token.json — no pacote o storage sobe
 * para o appdata) e, por fim, as variáveis de ambiente da máquina
 * (FISHDUB_HF_TOKEN, HF_TOKEN, HUGGING_FACE_HUB_TOKEN). Leitura fresca a cada
 * chamada: o token salvo depois do boot vale para workers e spawns já rodando.
 */
class HfToken
{
    /** Chaves de ambiente aceitas, da mais específica para a genérica. */
    private const ENV_KEYS = ['FISHDUB_HF_TOKEN', 'HF_TOKEN', 'HUGGING_FACE_HUB_TOKEN'];

    public static function path(): string
    {
        return storage_path('app/hf-token.json');
    }

    public static function resolve(): string
    {
        return self::savedToken()
            ?: self::fromFile()
            ?: self::fromEnvironment();
    }

    /** Token especializado salvo em Configurações (tabela settings, cifrado). */
    public static function savedToken(): string
    {
        $value = UserSetting::query()
            ->where('key', SettingKeys::HF_TOKEN)
            ->orderByDesc('updated_at')
            ->value('value');

        return trim((string) $value);
    }

    public static function fromFile(): string
    {
        $raw = @file_get_contents(self::path());
        $data = $raw !== false ? json_decode($raw, true) : null;

        return is_array($data) ? trim((string) ($data['token'] ?? '')) : '';
    }

    /** Primeiro token presente nas variáveis de ambiente (e/ou .env). */
    public static function fromEnvironment(): string
    {
        foreach (self::ENV_KEYS as $key) {
            $value = env($key);
            if ($value === null || $value === false || trim((string) $value) === '') {
                $value = getenv($key) ?: '';
            }

            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /** Origem do token ativo: 'saved' | 'file' | 'environment' | null. */
    public static function source(): ?string
    {
        if (self::savedToken() !== '') {
            return 'saved';
        }
        if (self::fromFile() !== '') {
            return 'file';
        }
        if (self::fromEnvironment() !== '') {
            return 'environment';
        }

        return null;
    }

    /** Máscara para exibição (hf_ab12…wxyz) — nunca devolve o token inteiro. */
    public static function mask(string $token): string
    {
        $token = trim($token);
        if ($token === '') {
            return '';
        }
        if (strlen($token) <= 10) {
            return substr($token, 0, 2).'…';
        }

        return substr($token, 0, 6).'…'.substr($token, -4);
    }

    public static function isSet(): bool
    {
        return self::resolve() !== '';
    }
}
