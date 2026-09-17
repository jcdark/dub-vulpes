<?php

namespace App\Support;

/**
 * Token do Hugging Face usado pelos processos Python (runner, sidecars, jobs
 * e instalador de engines) via env FISHDUB_HF_TOKEN. Fontes, em ordem: a
 * env/.env da máquina (dev) e, no desktop, o arquivo gravado quando o usuário
 * informa o token na primeira abertura (storage/app/hf-token.json — no pacote
 * o storage sobe para o appdata). Leitura fresca a cada chamada: o token
 * salvo depois do boot vale para workers e spawns já rodando.
 */
class HfToken
{
    public static function path(): string
    {
        return storage_path('app/hf-token.json');
    }

    public static function resolve(): string
    {
        // Token informado na aplicação (desktop) tem precedência sobre a
        // env/.env da máquina — o usuário substitui o da máquina no app.
        $fromFile = self::fromFile();
        if ($fromFile !== '') {
            return $fromFile;
        }

        return trim((string) env('FISHDUB_HF_TOKEN', ''));
    }

    public static function fromFile(): string
    {
        $raw = @file_get_contents(self::path());
        $data = $raw !== false ? json_decode($raw, true) : null;

        return is_array($data) ? trim((string) ($data['token'] ?? '')) : '';
    }

    public static function isSet(): bool
    {
        return self::resolve() !== '';
    }

    public static function store(string $token): void
    {
        @mkdir(dirname(self::path()), 0777, true);
        file_put_contents(self::path(), json_encode([
            'token' => $token,
            'updated_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
