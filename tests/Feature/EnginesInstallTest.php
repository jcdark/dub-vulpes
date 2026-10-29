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

        // Pendências AUTOMÁTICAS: seed_vc e omnivoice. fish_speech_v1 é
        // MANUAL (auto_install=false — botão na tela, decisão do dono em
        // 29/10/2026) e fish_speech_v2 está pendente de desenvolvimento;
        // nenhum dos dois entra no install-all do primeiro boot.
        $this->assertSame(['seed_vc', 'omnivoice'], $response->json('missing'));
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

        // Plano AUTOMÁTICO (sem --only): só Seed-VC e OmniVoice. O fish_speech
        // NÃO entra — v1 é manual (auto_install=false) e v2 pendente de
        // desenvolvimento (enabled=false).
        $this->assertSame('seed_vc', $plan[0]['key']);
        $this->assertSame('omnivoice', $plan[1]['key']);
        $this->assertCount(2, $plan);
    }

    public function test_plano_inclui_v2_apenas_com_flag_enabled(): void
    {
        config(['engines.tts.fish_speech_v2.enabled' => true]);
        config(['engines.tts.fish_speech_v2.auto_install' => true]);
        // O v1 é MANUAL hoje; reabilitar o auto_install dele simula o estado
        // "os dois automáticos" que este teste guarda
        config(['engines.tts.fish_speech_v1.auto_install' => true]);

        $plan = (new FishEnginesInstallAllCommand)->plan();

        // Com enabled+auto_install do v2 ativos, os dois pesos vão numa
        // passada só (both, compartilha clone/venv) — guarda o typo
        // fish_speech_vv2, que fazia o lookup do flag cair no default true
        // e instalar o V2 junto com o V1.
        $fish = collect($plan)->firstWhere('key', 'fish_speech');
        $this->assertSame(['v1', 'v2'], $fish['weights']);
        $this->assertSame('both', $fish['args'][3]);
    }

    public function test_plano_com_only_forca_o_motor_manual(): void
    {
        // Botão manual do S1-mini: o plano contém SÓ o fish speech com os
        // pesos v1 — mesmo com auto_install=false — e SEM seed_vc/omnivoice
        // (ainda que pendentes), que são da esteira automática.
        $plan = (new FishEnginesInstallAllCommand)->plan(['fish_speech_v1']);

        $this->assertCount(1, $plan);
        $this->assertSame('fish_speech', $plan[0]['key']);
        $this->assertSame(['v1'], $plan[0]['weights']);
        $this->assertSame('v1', $plan[0]['args'][3]);
    }

    public function test_plano_com_only_forca_v2_mesmo_disabled(): void
    {
        // --only é o caminho dos botões manuais/artisan: ignora enabled
        // (v2 segue oculto da UI) e traz SÓ os pesos v2
        $plan = (new FishEnginesInstallAllCommand)->plan(['fish_speech_v2']);

        $this->assertCount(1, $plan);
        $this->assertSame('fish_speech', $plan[0]['key']);
        $this->assertSame(['v2'], $plan[0]['weights']);
        $this->assertSame('v2', $plan[0]['args'][3]);
    }

    public function test_plano_com_only_de_motor_automatico_traz_so_ele(): void
    {
        // --only também funciona para os automáticos (resgate manual pontual)
        $plan = (new FishEnginesInstallAllCommand)->plan(['seed_vc']);

        $this->assertCount(1, $plan);
        $this->assertSame('seed_vc', $plan[0]['key']);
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
