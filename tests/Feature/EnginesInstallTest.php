<?php

namespace Tests\Feature;

use App\Console\Commands\FishEnginesInstallAllCommand;
use App\Models\User;
use App\Support\EnginesInstallStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Instalação automática dos motores locais ao abrir Configurações → Engines:
 * dispara o comando fish:engines:install-all em segundo plano e expõe o
 * passo a passo (install-status.json) para o modal da tela.
 */
class EnginesInstallTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Arquivo de status em temp: os testes não tocam no status real da
        // máquina (a instalação automática pode estar em andamento)
        config(['fishdub.install_status_path' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'fishdub-install-status-test-'.uniqid().'.json']);
        // engines/ em diretório temporário: pendências determinísticas
        config(['fishdub.engines_base' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'fishdub-engines-test-'.uniqid()]);
    }

    protected function tearDown(): void
    {
        EnginesInstallStatus::clear();
        parent::tearDown();
    }

    public function test_status_idle_sem_instalacao_rodando(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson(route('settings.engines.install.status'))
            ->assertOk()
            ->assertJsonPath('status', 'idle')
            ->assertJsonPath('engines', []);
    }

    public function test_start_com_pendencias_nao_sobe_processo_em_testes(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->postJson(route('settings.engines.install.start'))
            ->assertOk();

        // Nada instalado: as 3 pendências conhecidas (fish_speech_v2 está
        // pendente de desenvolvimento e fora da instalação automática);
        // runningUnitTests impede o spawn (status blocked, sem progresso)
        $this->assertSame(['seed_vc', 'omnivoice', 'fish_speech_v1'], $response->json('missing'));
        $this->assertSame('blocked', $response->json('status'));
        $this->assertSame('idle', EnginesInstallStatus::read()['status']);
    }

    public function test_start_retorna_progresso_quando_instalacao_ja_rodando(): void
    {
        EnginesInstallStatus::write([
            'status' => 'running',
            'engines' => [[
                'key' => 'seed_vc',
                'label' => 'Seed-VC V2',
                'weights' => [],
                'state' => 'running',
                'step' => 'deps',
                'log' => '$ python -m pip install',
                'error' => null,
            ]],
        ]);

        $this->actingAs(User::factory()->create())
            ->postJson(route('settings.engines.install.start'))
            ->assertOk()
            ->assertJsonPath('status', 'running')
            ->assertJsonPath('engines.0.step', 'deps');
    }

    public function test_start_ignora_status_running_de_processo_morto(): void
    {
        EnginesInstallStatus::write(['status' => 'running', 'engines' => []]);

        // envelhece o updated_at: processo morreu há 2 horas
        $payload = json_decode((string) file_get_contents(EnginesInstallStatus::path()), true);
        $payload['updated_at'] = now()->subHours(2)->toIso8601String();
        file_put_contents(EnginesInstallStatus::path(), json_encode($payload));

        $this->actingAs(User::factory()->create())
            ->postJson(route('settings.engines.install.start'))
            ->assertOk()
            ->assertJsonPath('status', 'blocked'); // spawn segue indisponível em testes
    }

    public function test_plano_agrupa_pesos_do_fish_speech(): void
    {
        $plan = (new FishEnginesInstallAllCommand)->plan();

        // Seed-VC primeiro (mais rápido); OmniVoice e Fish Speech depois.
        // v2 está pendente de desenvolvimento (enabled=false): só o v1 entra.
        $this->assertSame('seed_vc', $plan[0]['key']);
        $this->assertSame('omnivoice', $plan[1]['key']);
        $this->assertSame('fish_speech', $plan[2]['key']);
        $this->assertSame(['v1'], $plan[2]['weights']);
        $this->assertSame('v1', $plan[2]['args'][3]);
    }

    public function test_plano_inclui_v2_apenas_com_flag_enabled(): void
    {
        config(['engines.tts.fish_speech_v2.enabled' => true]);

        $plan = (new FishEnginesInstallAllCommand)->plan();

        // Com o flag do v2 ativo, os dois pesos vão numa passada só (both,
        // compartilha clone/venv) — guarda o typo fish_speech_vv2, que fazia
        // o lookup do flag cair no default true e instalar o V2 de sempre.
        $fish = collect($plan)->firstWhere('key', 'fish_speech');
        $this->assertSame(['v1', 'v2'], $fish['weights']);
        $this->assertSame('both', $fish['args'][3]);
    }

    #[DataProvider('lineProvider')]
    public function test_classify_line(string $line, ?string $expected): void
    {
        $this->assertSame($expected, FishEnginesInstallAllCommand::classifyLine($line));
    }

    public static function lineProvider(): array
    {
        return [
            'venv' => ['[setup_engines] Criando venv em engines/fish-speech/.venv', 'venv'],
            'git clone' => ['$ git clone --depth 1 https://github.com/fishaudio/fish-speech .', 'clone'],
            'clone ignorado' => ['[setup_engines] fish-speech já existe — clone ignorado', 'clone'],
            'pip torch' => ['$ C:/venv/python.exe -m pip install torch==2.8.0 torchaudio==2.8.0', 'deps'],
            'pesos v1' => ['[setup_engines] Baixando pesos fishaudio/openaudio-s1-mini (checkpoints/openaudio-s1-mini)', 'weights_v1'],
            'pesos v2' => ['[setup_engines] Baixando pesos fishaudio/s2-pro (checkpoints/s2-pro)', 'weights_v2'],
            'pronto fish' => ['[setup_engines] Fish Speech pronto. Suba com: php artisan fish:fishspeech', 'done'],
            'pronto seedvc' => ['[setup_engines] Seed-VC pronto (checkpoints baixam do HF na primeira carga).', 'done'],
            'linha qualquer' => ['Collecting numpy==1.26.4', null],
        ];
    }
}
