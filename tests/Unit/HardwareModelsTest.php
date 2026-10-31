<?php

namespace Tests\Unit;

use App\Services\HardwareStatus;
use Tests\TestCase;

/**
 * "Modelos em memória" do card de hardware: montagem das linhas a partir de
 * processos (WMI), VRAM por PID (nvidia-smi) e status do registry do runner —
 * fontes injetadas para testar sem depender da máquina.
 */
class HardwareModelsTest extends TestCase
{
    public function test_servidor_dedicado_vira_linha_com_vram_e_ram_do_processo(): void
    {
        $rows = HardwareStatus::buildModelRows(
            processes: [
                ['pid' => 111, 'command' => 'C:\engines\drama3\audiocpp_server.exe --config drama3-server.json', 'ram_mb' => 11264],
                ['pid' => 999, 'command' => 'python.exe -m pip install algo', 'ram_mb' => 30],
            ],
            vramByPid: [111 => 9876],
            registry: [],
        );

        $this->assertCount(1, $rows);
        $this->assertSame('drama3', $rows[0]['id']);
        $this->assertSame('Fish Drama-3 — small', $rows[0]['label']);
        $this->assertSame('ready', $rows[0]['state']);
        $this->assertSame(9876, $rows[0]['vram_mb']);
        $this->assertSame(11264, $rows[0]['ram_mb']);
    }

    public function test_sidecars_dedicados_sao_classificados_pelo_script(): void
    {
        $rows = HardwareStatus::buildModelRows(
            processes: [
                ['pid' => 1, 'command' => 'C:\engines\fish-speech\.venv\Scripts\python.exe tools\api_server.py --listen 0.0.0.0:8086', 'ram_mb' => 4096],
                ['pid' => 2, 'command' => 'C:\engines\seed-vc\.venv\Scripts\python.exe seed_vc_server.py', 'ram_mb' => 2048],
                ['pid' => 3, 'command' => 'C:\engines\omnivoice\.venv\Scripts\python.exe omnivoice_server.py', 'ram_mb' => 1536],
            ],
            vramByPid: [],
            registry: [],
        );

        $this->assertSame(['fish_speech_v1', 'seed_vc', 'omnivoice'], array_column($rows, 'id'));
        // Sem contexto CUDA (backend CPU): VRAM nula, RAM do processo presente
        $this->assertNull($rows[0]['vram_mb']);
        $this->assertSame(4096, $rows[0]['ram_mb']);
        $this->assertSame('Seed-VC V2', $rows[1]['label']);
    }

    public function test_registry_do_runner_expande_em_modelos_com_pesos(): void
    {
        $rows = HardwareStatus::buildModelRows(
            processes: [
                ['pid' => 50, 'command' => 'C:\...\resources\python\ai_runner\main.py', 'ram_mb' => 6144],
            ],
            vramByPid: [],
            registry: [
                'chatterbox' => [
                    'status' => 'ready',
                    'device' => 'cuda:0',
                    'device_name' => 'NVIDIA GeForce RTX 4060 Ti',
                    'weights_bytes' => 3_000_000_000,
                    'vram_bytes' => 1_200_000_000,
                ],
                'qwen3' => ['status' => 'loading', 'device' => null, 'device_name' => null, 'weights_bytes' => null, 'vram_bytes' => null],
                'qwen3_design' => ['status' => 'idle', 'device' => null, 'device_name' => null, 'weights_bytes' => null, 'vram_bytes' => null],
            ],
        );

        // O processo do runner não vira linha própria; cada engine residente sim
        $this->assertCount(2, $rows);
        $this->assertSame('chatterbox', $rows[0]['id']);
        $this->assertSame('ready', $rows[0]['state']);
        $this->assertSame('NVIDIA GeForce RTX 4060 Ti', $rows[0]['device_name']);
        $this->assertSame(1144, $rows[0]['vram_mb']); // VRAM real medida no load
        $this->assertSame(2861, $rows[0]['weights_mb']); // peso teórico fica como fallback
        $this->assertSame('loading', $rows[1]['state']);
        $this->assertNull($rows[1]['weights_mb']);
    }

    public function test_runner_sem_registry_nao_gera_linha(): void
    {
        $rows = HardwareStatus::buildModelRows(
            processes: [
                ['pid' => 50, 'command' => 'C:\...\resources\python\ai_runner\main.py', 'ram_mb' => 6144],
            ],
            vramByPid: [],
            registry: [],
        );

        $this->assertSame([], $rows);
    }

    public function test_runner_spawnado_com_cwd_e_reconhecido_pelo_python_do_projeto(): void
    {
        // Boot com script relativo ("main.py" + cwd): a command line não
        // contém "ai_runner", mas o executável é o do projeto (bug do card
        // "Nenhum modelo carregado" com Chatterbox VC residente)
        $rows = HardwareStatus::buildModelRows(
            processes: [
                ['pid' => 50, 'command' => 'C:\wamp64\www\fishDub\resources\python-runtime\python.exe main.py', 'ram_mb' => 6144],
            ],
            vramByPid: [],
            registry: [
                'chatterbox_vc' => ['status' => 'ready', 'device' => 'cuda:1', 'weights_bytes' => null],
            ],
        );

        $this->assertCount(1, $rows);
        $this->assertSame('chatterbox_vc', $rows[0]['id']);
        $this->assertSame('cuda:1', $rows[0]['device']);
        $this->assertNull($rows[0]['weights_mb']);
    }
}
