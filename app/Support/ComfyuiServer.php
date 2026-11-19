<?php

namespace App\Support;

/**
 * Estado do servidor ComfyUI do módulo de músicas (porta + device + nome da
 * placa em uso) — padrão drama3-server.json: gravado pelo fish:comfyui a cada
 * boot e lido pela tela Engines (o card mostra em qual placa está rodando —
 * REGRAS §5 do módulo) e pelo job de geração (saber a placa corrente para o
 * fallback de VRAM).
 */
class ComfyuiServer
{
    public static function path(): string
    {
        return storage_path('app/local-engines/comfyui-server.json');
    }

    /** @return array{port: int, device: ?int, device_name: ?string, updated_at: ?string}|null */
    public static function read(): ?array
    {
        $raw = @file_get_contents(self::path());
        $data = $raw !== false ? json_decode($raw, true) : null;

        if (! is_array($data) || ! isset($data['port'])) {
            return null;
        }

        return [
            'port' => (int) $data['port'],
            'device' => isset($data['device']) && is_numeric($data['device']) ? (int) $data['device'] : null,
            'device_name' => isset($data['device_name']) && is_string($data['device_name']) ? $data['device_name'] : null,
            'updated_at' => is_string($data['updated_at'] ?? null) ? $data['updated_at'] : null,
        ];
    }

    public static function write(int $port, ?int $device, ?string $deviceName): void
    {
        @mkdir(dirname(self::path()), 0777, true);
        file_put_contents(self::path(), json_encode([
            'port' => $port,
            'device' => $device,
            'device_name' => $deviceName,
            'updated_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
