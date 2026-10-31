<?php

namespace Tests\Feature;

use App\Console\Commands\FishDrama3Command;
use App\Models\User;
use App\Models\Voice;
use App\Services\Tts\Drama3Provider;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use App\Support\EnginesInstallStatus;
use App\Support\GpuPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Fish Drama-3 local (audio.cpp): instalação MANUAL pelo botão de
 * Configurações → Engines (auto_install=false — nunca no fish:engines:
 * install-all), status de passo a passo em arquivo próprio e o provider
 * falando o contrato OpenAI-style do audiocpp_server (/v1/audio/speech).
 */
class Drama3EngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Arquivos de status em temp: os testes não tocam no status real da
        // máquina (nenhuma instalação pode estar em andamento)
        config([
            'fishdub.install_status_path' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'fishdub-install-status-test-'.uniqid().'.json',
            'fishdub.drama3_install_status_path' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'fishdub-drama3-install-status-test-'.uniqid().'.json',
            'fishdub.fish_speech_v1_install_status_path' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'fishdub-fsv1-install-status-test-'.uniqid().'.json',
        ]);
        // engines/ em diretório temporário: pendências determinísticas
        config(['fishdub.engines_base' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'fishdub-engines-test-'.uniqid()]);
    }

    protected function tearDown(): void
    {
        EnginesInstallStatus::clear('auto');
        EnginesInstallStatus::clear('drama3');
        EnginesInstallStatus::clear('fish_speech_v1');
        parent::tearDown();
    }

    /** WAV mono 16-bit válido. */
    private function wavBytes(int $seconds, int $sampleRate = 8000): string
    {
        $dataSize = $seconds * $sampleRate * 2;
        $header = 'RIFF'.pack('V', 36 + $dataSize).'WAVEfmt '.pack('V', 16)
            .pack('v', 1).pack('v', 1)
            .pack('V', $sampleRate).pack('V', $sampleRate * 2)
            .pack('v', 2).pack('v', 16)
            .'data'.pack('V', $dataSize);

        return $header.str_repeat("\x00", $dataSize);
    }

    public function test_status_drama3_idle_sem_instalacao_rodando(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson(route('settings.engines.manual-install.status', ['engine' => 'drama3']))
            ->assertOk()
            ->assertJsonPath('status', 'idle')
            ->assertJsonPath('engines', []);
    }

    public function test_start_drama3_nao_sobe_processo_em_testes(): void
    {
        // runningUnitTests impede o spawn (status blocked, sem progresso)
        $this->actingAs(User::factory()->create())
            ->postJson(route('settings.engines.manual-install.start'), ['engine' => 'drama3'])
            ->assertOk()
            ->assertJsonPath('status', 'blocked');

        $this->assertSame('idle', EnginesInstallStatus::read('drama3')['status']);
    }

    public function test_start_drama3_retorna_progresso_quando_ja_rodando(): void
    {
        EnginesInstallStatus::write([
            'status' => 'running',
            'engines' => [[
                'key' => 'drama3',
                'label' => 'Fish Drama-3 (small)',
                'weights' => [],
                'state' => 'running',
                'step' => 'gguf',
                'log' => 'drama3-small GGUF — 3.2 GB / 10.5 GB — 30%',
                'error' => null,
            ]],
        ], 'drama3');

        $this->actingAs(User::factory()->create())
            ->postJson(route('settings.engines.manual-install.start'), ['engine' => 'drama3'])
            ->assertOk()
            ->assertJsonPath('status', 'running')
            ->assertJsonPath('engines.0.step', 'gguf');
    }

    public function test_manual_install_fish_speech_v1_bloqueado_em_testes(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson(route('settings.engines.manual-install.start'), ['engine' => 'fish_speech_v1'])
            ->assertOk()
            ->assertJsonPath('status', 'blocked');

        $this->assertSame('idle', EnginesInstallStatus::read('fish_speech_v1')['status']);
    }

    public function test_manual_install_rejeita_motor_fora_da_lista(): void
    {
        $user = User::factory()->create();

        // seed_vc é de instalação AUTOMÁTICA — não existe botão manual para
        // ele (o endpoint só conhece os motores do mapa MANUAL_INSTALLS)
        $this->actingAs($user)
            ->postJson(route('settings.engines.manual-install.start'), ['engine' => 'seed_vc'])
            ->assertStatus(404);

        $this->actingAs($user)
            ->getJson(route('settings.engines.manual-install.status', ['engine' => 'inexistente']))
            ->assertStatus(404);
    }

    public function test_drama3_nao_entra_na_instalacao_automatica(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->postJson(route('settings.engines.install.start'))
            ->assertOk();

        // auto_install=false: Drama-3 e Fish Speech V1 NUNCA entram no
        // install-all do primeiro boot — instalação só pelo botão manual
        $missing = $response->json('missing');
        $this->assertNotContains('drama3', $missing);
        $this->assertNotContains('fish_speech_v1', $missing);
        $this->assertSame(['seed_vc', 'omnivoice'], $missing);
    }

    public function test_index_expoe_engine_drama3(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('settings.engines'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Engines')
                ->where('engines', fn ($engines) => collect($engines)
                    ->contains(fn ($engine) => $engine['id'] === 'drama3'
                        && $engine['kind'] === 'local'
                        // engines_base em temp: nada instalado
                        && $engine['configured'] === false)));
    }

    public function test_tts_envia_contrato_do_audiocpp(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz drama',
            'reference_audio_path' => 'voices/9/reference.wav',
            'example_text' => 'Transcrição do clipe de referência.',
        ]);
        $reference = $this->wavBytes(2);
        Storage::disk('public')->put('voices/9/reference.wav', $reference);

        Http::fake(['127.0.0.1:8768/*' => Http::response($this->wavBytes(3))]);

        // O provider devolve mp3 (contrato dos providers): conversão wav→mp3 e
        // transcodificação do clipe são mockadas — o ffmpeg real não participa
        $provider = Mockery::mock(Drama3Provider::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $provider->shouldReceive('wavToMp3')->once()->andReturn('mp3-bytes');
        $provider->shouldReceive('referenceBytes')->once()->andReturn($reference);

        $audio = $provider->tts('Olá mundo', $voice, 'normal');
        $this->assertSame('mp3-bytes', $audio);

        Http::assertSent(function ($request) use ($reference) {
            if (! str_contains($request->url(), '/v1/audio/speech')) {
                return false;
            }

            return $request['model'] === Drama3Provider::MODEL_ID
                && $request['input'] === 'Olá mundo'
                && $request['reference_text'] === 'Transcrição do clipe de referência.'
                && $request['response_format'] === 'wav'
                && $request['voice_ref']['type'] === 'base64'
                && str_starts_with($request['voice_ref']['data'], 'data:audio/wav;base64,')
                && str_contains($request['voice_ref']['data'], base64_encode($reference));
        });
    }

    public function test_tts_exige_voz_com_referencia_e_transcricao(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz incompleta',
            'reference_audio_path' => 'voices/9/reference.wav',
            // sem example_text: o servidor não clona sem o texto do clipe
        ]);
        Storage::disk('public')->put('voices/9/reference.wav', $this->wavBytes(1));

        Http::fake();

        $this->expectException(VoiceNotBoundException::class);

        (new Drama3Provider)->withUser($user)->tts('Olá mundo', $voice, 'normal');
    }

    public function test_tts_transcodifica_clipe_mp3_para_wav_mono_16k(): void
    {
        // O audiocpp rejeita voice_ref em MP3 ("input is MP3, not WAV"): o
        // clipe canônico (baixado do Fish como .mp3) sai SEMPRE transcodificado
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz mp3',
            'reference_audio_path' => 'voices/9/reference.mp3',
            'example_text' => 'Transcrição do clipe.',
        ]);

        $mp3 = storage_path('app/tmp/drama3-test-src-'.uniqid('', true).'.mp3');
        @mkdir(dirname($mp3), 0777, true);
        (new Process([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1',
            '-codec:a', 'libmp3lame', '-b:a', '128k', $mp3,
        ]))->mustRun();
        Storage::disk('public')->put('voices/9/reference.mp3', (string) file_get_contents($mp3));
        @unlink($mp3);

        Http::fake(['127.0.0.1:8768/*' => Http::response($this->wavBytes(1))]);

        $provider = Mockery::mock(Drama3Provider::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $provider->shouldReceive('wavToMp3')->once()->andReturn('mp3-bytes');

        $this->assertSame('mp3-bytes', $provider->tts('Olá mundo', $voice, 'normal'));

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/v1/audio/speech')) {
                return false;
            }

            $data = base64_decode((string) substr($request['voice_ref']['data'], strlen('data:audio/wav;base64,')), true);

            // WAV válido, mono, 16 kHz, 16-bit (byteRate = 16000 × 1 × 2)
            return $data !== false
                && str_starts_with($data, 'RIFF')
                && unpack('v', substr($data, 22, 2))[1] === 1
                && unpack('V', substr($data, 24, 4))[1] === 16000
                && unpack('v', substr($data, 34, 2))[1] === 16
                && unpack('V', substr($data, 28, 4))[1] === 32000;
        });
    }

    public function test_is_configured_sonda_health_do_servidor(): void
    {
        Http::fake(['127.0.0.1:8768/health' => Http::response(['ok' => true])]);

        $this->assertTrue((new Drama3Provider)->isConfigured(null));
    }

    public function test_is_configured_falso_com_servidor_fora(): void
    {
        Http::fake(['127.0.0.1:8768/health' => Http::response([], 503)]);

        $this->assertFalse((new Drama3Provider)->isConfigured(null));
    }

    public function test_server_config_do_audiocpp(): void
    {
        FishDrama3Command::writeServerConfig(9999, 'cuda', 1);

        $home = config('fishdub.engines_base').DIRECTORY_SEPARATOR.'drama3';
        $config = json_decode((string) file_get_contents($home.DIRECTORY_SEPARATOR.'drama3-server.json'), true);

        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame(9999, $config['port']);
        $this->assertSame('cuda', $config['backend']);
        $this->assertSame(1, $config['device']);
        $this->assertSame(Drama3Provider::MODEL_ID, $config['models'][0]['id']);
        $this->assertSame('fish_drama3', $config['models'][0]['family']);
        // path do modelo é DIRETÓRIO: o loader escolhe o único *.gguf dentro
        $this->assertStringEndsWith('models/drama3-small', $config['models'][0]['path']);
        $this->assertSame('tts', $config['models'][0]['task']);
        $this->assertSame('offline', $config['models'][0]['mode']);
    }

    public function test_server_config_preserva_backend_da_instalacao(): void
    {
        // Instalação CPU grava backend cpu; boots seguintes (portas novas da
        // config) NÃO podem reativar cuda
        FishDrama3Command::writeServerConfig(8768, 'cpu', 0);
        FishDrama3Command::writeServerConfig(9999);

        $config = json_decode((string) file_get_contents(
            config('fishdub.engines_base').DIRECTORY_SEPARATOR.'drama3'.DIRECTORY_SEPARATOR.'drama3-server.json',
        ), true);

        $this->assertSame('cpu', $config['backend']);
        $this->assertSame(9999, $config['port']);
    }

    public function test_resolve_device_escolhe_a_gpu_prioritaria_da_policy(): void
    {
        // Policy casa pelo NOME na ordem CUDA (a do runner/ggml) — o índice
        // do nvidia-smi CLI pode divergir (e a ordem dele muda entre boots);
        // sem runner, cai no nvidia-smi; sem NVIDIA, null (backend cpu)
        $policyPath = GpuPolicy::path();
        $backup = (string) @file_get_contents($policyPath);

        try {
            GpuPolicy::write(0, 'NVIDIA GeForce RTX 5060 Ti');

            $cmd = Mockery::mock(FishDrama3Command::class)
                ->makePartial()
                ->shouldAllowMockingProtectedMethods();

            // Ordem CUDA correta (runner) — 5060 Ti = 1; nvidia-smi divergente
            $cmd->shouldReceive('runnerGpus')->andReturn([
                0 => ['name' => 'NVIDIA GeForce RTX 4060 Ti', 'vram_total_mb' => 8187],
                1 => ['name' => 'NVIDIA GeForce RTX 5060 Ti', 'vram_total_mb' => 16283],
            ]);
            $cmd->shouldReceive('nvidiaGpus')->andReturn([
                0 => ['name' => 'NVIDIA GeForce RTX 5060 Ti', 'vram_total_mb' => 16283],
                1 => ['name' => 'NVIDIA GeForce RTX 4060 Ti', 'vram_total_mb' => 8187],
            ]);
            // O NOME manda: 1 na ordem CUDA, mesmo com o índice divergente
            $this->assertSame(1, $cmd->resolveDeviceIndex());

            // Runner fora do ar → usa a ordem do nvidia-smi (5060 Ti = 0)
            $cmd2 = Mockery::mock(FishDrama3Command::class)
                ->makePartial()
                ->shouldAllowMockingProtectedMethods();
            $cmd2->shouldReceive('runnerGpus')->andReturn([]);
            $cmd2->shouldReceive('nvidiaGpus')->andReturn([
                0 => ['name' => 'NVIDIA GeForce RTX 5060 Ti', 'vram_total_mb' => 16283],
                1 => ['name' => 'NVIDIA GeForce RTX 4060 Ti', 'vram_total_mb' => 8187],
            ]);
            $this->assertSame(0, $cmd2->resolveDeviceIndex());

            // Sem nome e sem índice válido na policy: a de MAIOR VRAM
            GpuPolicy::write(null, null);
            $this->assertSame(1, $cmd->resolveDeviceIndex());

            // Sem NVIDIA: null
            $semGpu = Mockery::mock(FishDrama3Command::class)
                ->makePartial()
                ->shouldAllowMockingProtectedMethods();
            $semGpu->shouldReceive('runnerGpus')->andReturn([]);
            $semGpu->shouldReceive('nvidiaGpus')->andReturn([]);
            $this->assertNull($semGpu->resolveDeviceIndex());
        } finally {
            if ($backup !== '') {
                file_put_contents($policyPath, $backup);
            } else {
                @unlink($policyPath);
            }
        }
    }

    public function test_install_command_rejeita_backend_invalido(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Instalação Drama-3 é Windows-only.');
        }

        // A validação do backend dispara ANTES de qualquer download: o
        // comando falha limpo e registra o motivo no status do modal
        $this->artisan('fish:drama3:install', ['--backend' => 'vulkan9'])
            ->assertExitCode(1);

        $status = EnginesInstallStatus::read('drama3');
        $this->assertSame('failed', $status['status']);
        $this->assertStringContainsString('--backend', $status['engines'][0]['error']);
    }

    public function test_install_command_sai_cedo_quando_ja_instalado(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Instalação Drama-3 é Windows-only.');
        }

        // Instalação simulada no disco (binário + GGUF): idempotente, sem
        // tocar em rede — status done na hora
        $home = config('fishdub.engines_base').DIRECTORY_SEPARATOR.'drama3';
        @mkdir($home.DIRECTORY_SEPARATOR.'models'.DIRECTORY_SEPARATOR.'drama3-small', 0777, true);
        file_put_contents($home.DIRECTORY_SEPARATOR.'audiocpp_server.exe', 'fake');
        file_put_contents(
            $home.DIRECTORY_SEPARATOR.'models'.DIRECTORY_SEPARATOR.'drama3-small'.DIRECTORY_SEPARATOR
            .config('fishdub.drama3.gguf_file'),
            'fake',
        );

        $this->artisan('fish:drama3:install')->assertExitCode(0);

        $this->assertSame('done', EnginesInstallStatus::read('drama3')['status']);
        $this->assertSame('done', EnginesInstallStatus::read('drama3')['engines'][0]['state']);
    }
}
