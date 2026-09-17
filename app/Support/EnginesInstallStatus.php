<?php

namespace App\Support;

/**
 * Progresso da instalação automática dos motores locais (Seed-VC / Fish
 * Speech): JSON em storage/app/local-engines/install-status.json — escrito
 * pelo comando fish:engines:install-all e lido pelo polling da tela de
 * Configurações → Engines.
 *
 * Contrato: {status: idle|running|done|failed, engines: [{key, label,
 * weights?, state: pending|running|done|error, step, log, error}]}
 */
class EnginesInstallStatus
{
    public static function path(): string
    {
        // Override por config isola o arquivo em testes
        return (string) (config('fishdub.install_status_path')
            ?? storage_path('app/local-engines/install-status.json'));
    }

    /** @return array<string, mixed> */
    public static function read(): array
    {
        $raw = @file_get_contents(self::path());
        $data = $raw !== false ? json_decode($raw, true) : null;

        if (! is_array($data) || ! isset($data['status'])) {
            return ['status' => 'idle', 'engines' => []];
        }

        return $data;
    }

    /** @param  array<string, mixed>  $payload */
    public static function write(array $payload): void
    {
        @mkdir(dirname(self::path()), 0777, true);
        $payload['updated_at'] = now()->toIso8601String();
        file_put_contents(
            self::path(),
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    public static function clear(): void
    {
        @unlink(self::path());
    }
}
