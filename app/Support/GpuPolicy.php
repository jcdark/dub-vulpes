<?php

namespace App\Support;

/**
 * Política de GPU da máquina (placa principal + placa de apoio), guardada
 * em storage/app/gpu-policy.json — arquivo de MÁQUINA (como o env-profile):
 * hardware é global, e a tabela settings é por usuário. Formato:
 * {"primary_gpu": null|"0"|"1"|...}; null/ausente = automático (o Python
 * escolhe a de maior VRAM entre as compatíveis; GPU única é a principal
 * direto). O Python relê o arquivo a cada carga de modelo (ai-runner) ou no
 * boot (sidecars) — trocar a GPU na UI não exige reinício do runner.
 */
class GpuPolicy
{
    public static function path(): string
    {
        return storage_path('app/gpu-policy.json');
    }

    /** Índice escolhido pelo usuário; null = automático. */
    public static function primaryIndex(): ?int
    {
        $data = json_decode((string) @file_get_contents(static::path()), true);
        $index = $data['primary_gpu'] ?? null;

        return is_numeric($index) ? (int) $index : null;
    }

    public static function write(?int $index, ?string $name = null): void
    {
        @mkdir(dirname(static::path()), 0775, true);
        // primary_gpu_name: a ordem do nvidia-smi (UI) pode divergir da ordem
        // de enumeração do torch (CUDA_DEVICE_ORDER default = FASTEST_FIRST),
        // então o Python casa a escolha pelo NOME primeiro; o índice fica
        // como fallback para compatibilidade.
        file_put_contents(static::path(), json_encode([
            'primary_gpu' => $index,
            'primary_gpu_name' => $name,
            'updated_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
