<?php

namespace App\Support;

/**
 * Progresso da instalação dos motores locais (Seed-VC / Fish Speech e a
 * MANUAL do Drama-3): JSON em storage/app/local-engines/install-status.json
 * (slot "auto") ou drama3-install-status.json (slot "drama3") — escrito
 * pelos comandos de instalação e lido pelo polling da tela de Configurações
 * → Engines.
 *
 * Contrato: {status: idle|running|done|failed, engines: [{key, label,
 * weights?, state: pending|running|done|error, step, log, error}]}
 */
class EnginesInstallStatus
{
    /** @param  'auto'|'drama3'|'fish_speech_v1'|'fish_speech_v2'  $slot instalação automática ou manual por motor */
    public static function path(string $slot = 'auto'): string
    {
        // Override por config isola o arquivo em testes
        if ($slot === 'auto') {
            return (string) (config('fishdub.install_status_path')
                ?? storage_path('app/local-engines/install-status.json'));
        }

        if ($slot === 'drama3') {
            return (string) (config('fishdub.drama3_install_status_path')
                ?? storage_path('app/local-engines/drama3-install-status.json'));
        }

        // Demais slots manuais: um arquivo por motor
        return (string) (config("fishdub.{$slot}_install_status_path")
            ?? storage_path('app/local-engines/'.$slot.'-install-status.json'));
    }

    /** @param  'auto'|'drama3'  $slot
     *  @return array<string, mixed> */
    public static function read(string $slot = 'auto'): array
    {
        $raw = @file_get_contents(self::path($slot));
        $data = $raw !== false ? json_decode($raw, true) : null;

        if (! is_array($data) || ! isset($data['status'])) {
            return ['status' => 'idle', 'engines' => []];
        }

        return $data;
    }

    /** @param  array<string, mixed>  $payload
     *  @param  'auto'|'drama3'  $slot */
    public static function write(array $payload, string $slot = 'auto'): void
    {
        @mkdir(dirname(self::path($slot)), 0777, true);
        $payload['updated_at'] = now()->toIso8601String();
        file_put_contents(
            self::path($slot),
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    /** @param  'auto'|'drama3'  $slot */
    public static function clear(string $slot = 'auto'): void
    {
        @unlink(self::path($slot));
    }
}
