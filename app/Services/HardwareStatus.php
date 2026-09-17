<?php

namespace App\Services;

use App\Support\GpuPolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Snapshot de hardware para o card do dashboard: GPU(s) com VRAM usada/total
 * (nvidia-smi), RAM e CPU (WMI do Windows). Consultar WMI/nvidia-smi custa
 * centenas de ms — as leituras ficam em cache curto para o polling da UI.
 */
class HardwareStatus
{
    private const CACHE_GPUS = 'fishdub.hardware.gpus';

    // v2: shape nova (gpus + primary_gpu num bundle). A chave antiga acima
    // morre sem leitores; mantida só para o lastKnown() legível.
    private const CACHE_GPUS_V2 = 'fishdub.hardware.gpus.v2';

    private const CACHE_RAM_CPU = 'fishdub.hardware.ram_cpu';

    public function snapshot(): array
    {
        // Caches separados: nvidia-smi é barato (~0,1s) e o card de VRAM
        // acompanha gerações em curso; RAM/CPU via CIM custa ~2s por
        // contador no Windows e alimenta só o card informativo — 30s não
        // degradam a leitura e tiram o CIM do caminho do polling de 5s.
        [$ramTotalMb, $ramUsedMb, $cpuPercent] = Cache::remember(
            self::CACHE_RAM_CPU,
            now()->addSeconds(30),
            fn () => $this->ramAndCpu(),
        );

        // GPUs + índice da principal no MESMO cache de 5s (resolver a
        // principal consulta o /healthz do runner — não pode ficar fora do
        // cache no polling da UI). Sufixo v2: o cache da shape antiga (sem
        // primary_gpu) expira sozinho em vez de quebrar a leitura.
        $gpusBundle = Cache::remember(
            self::CACHE_GPUS_V2,
            now()->addSeconds(5),
            function () {
                $gpus = $this->gpus();

                return [
                    'gpus' => $gpus,
                    'primary_gpu' => $this->primaryGpuIndex($gpus),
                ];
            },
        );

        return [
            'gpus' => $gpusBundle['gpus'],
            'primary_gpu' => $gpusBundle['primary_gpu'],
            'ram' => [
                'total_mb' => $ramTotalMb,
                'used_mb' => $ramUsedMb,
            ],
            'cpu_percent' => $cpuPercent,
            'captured_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Último snapshot conhecido SEM computar nada (só leitura de cache): o
     * render inicial do dashboard usa isso para não bloquear a página —
     * o polling do frontend preenche/atualiza logo em seguida.
     */
    public function lastKnown(): ?array
    {
        $ramCpu = Cache::get(self::CACHE_RAM_CPU);
        $gpusBundle = Cache::get(self::CACHE_GPUS_V2);

        if ($gpusBundle === null && $ramCpu === null) {
            return null;
        }

        [$ramTotalMb, $ramUsedMb, $cpuPercent] = $ramCpu ?? [null, null, null];

        return [
            'gpus' => $gpusBundle['gpus'] ?? [],
            'primary_gpu' => $gpusBundle['primary_gpu'] ?? null,
            'ram' => [
                'total_mb' => $ramTotalMb,
                'used_mb' => $ramUsedMb,
            ],
            'cpu_percent' => $cpuPercent,
            'captured_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Índice da GPU principal, para a tag do dashboard. Ordem: o /healthz do
     * runner (fonte correta — valida a arquitetura contra o torch), o índice
     * fixado na aba Hardware e, sem escolha salva, a regra do dono: uma
     * única GPU é a principal; com 2+, a de MAIOR VRAM.
     */
    private function primaryGpuIndex(array $gpus): ?int
    {
        try {
            $health = app(LocalModelManager::class)->health();
            $primary = $health['primary_gpu'] ?? null;
            if (is_int($primary)) {
                return $primary;
            }
        } catch (Throwable) {
            // runner fora do ar — segue para a policy/regra abaixo
        }

        $explicit = GpuPolicy::primaryIndex();
        if ($explicit !== null) {
            return $explicit;
        }

        if (count($gpus) === 1) {
            return 0;
        }

        $best = null;
        $bestMb = -1;
        foreach (array_values($gpus) as $index => $gpu) {
            if ($gpu['vram_total_mb'] > $bestMb) {
                $bestMb = $gpu['vram_total_mb'];
                $best = $index;
            }
        }

        return $best;
    }

    /** @return array<int, array{name: string, vram_total_mb: int, vram_used_mb: int}> */
    private function gpus(): array
    {
        try {
            // Via cmd (shell_exec): sob o Apache-as-service o nvml falha com
            // "Failed to initialize NVML: Unknown Error" quando o binário é
            // executado direto (Symfony Process) — via cmd funciona sempre.
            $output = shell_exec(
                'nvidia-smi --query-gpu=name,memory.total,memory.used --format=csv,noheader,nounits 2>&1',
            );

            if (! is_string($output) || trim($output) === '' || str_contains($output, 'NVML')) {
                return [];
            }

            $gpus = [];
            foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
                $parts = array_map('trim', explode(',', $line));
                if (count($parts) !== 3 || ! is_numeric($parts[1]) || ! is_numeric($parts[2])) {
                    continue;
                }

                // index = ordem no nvidia-smi (= índice CUDA) — o frontend
                // usa para o select da aba Hardware e as tags do dashboard
                $gpus[] = [
                    'index' => count($gpus),
                    'name' => $parts[0],
                    'vram_total_mb' => (int) $parts[1],
                    'vram_used_mb' => (int) $parts[2],
                ];
            }

            return $gpus;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{0: ?int, 1: ?int, 2: ?int} total MB, usado MB, cpu % */
    private function ramAndCpu(): array
    {
        try {
            $result = Process::timeout(8)->run([
                'powershell', '-NoProfile', '-Command',
                '$os = Get-CimInstance Win32_OperatingSystem; '
                .'$cpu = (Get-CimInstance Win32_Processor | Measure-Object -Property LoadPercentage -Average).Average; '
                .'"$([math]::Round($os.TotalVisibleMemorySize/1KB)) $([math]::Round(($os.TotalVisibleMemorySize-$os.FreePhysicalMemory)/1KB)) $cpu"',
            ]);

            if (! $result->successful()) {
                return [null, null, null];
            }

            $parts = preg_split('/\s+/', trim($result->output())) ?: [];

            return [
                isset($parts[0]) && is_numeric($parts[0]) ? (int) $parts[0] : null,
                isset($parts[1]) && is_numeric($parts[1]) ? (int) $parts[1] : null,
                isset($parts[2]) && is_numeric($parts[2]) ? (int) round((float) $parts[2]) : null,
            ];
        } catch (Throwable) {
            return [null, null, null];
        }
    }
}
