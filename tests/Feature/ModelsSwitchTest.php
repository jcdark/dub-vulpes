<?php

namespace Tests\Feature;

use App\Jobs\LoadLocalModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ModelsSwitchTest extends TestCase
{
    use RefreshDatabase;

    private string $marker;
    private ?string $markerBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = storage_path('app/env-profile.json');

        if (is_file($this->marker)) {
            $this->markerBackup = (string) file_get_contents($this->marker);
            unlink($this->marker);
        }
    }

    protected function tearDown(): void
    {
        if ($this->markerBackup !== null) {
            file_put_contents($this->marker, $this->markerBackup);
        } elseif (is_file($this->marker)) {
            unlink($this->marker);
        }

        parent::tearDown();
    }

    public function test_switch_despacha_carga_em_segundo_plano_e_devolve_loading(): void
    {
        // Um clique: a request grava 'loading', despacha o job e responde —
        // NUNCA espera boot de serviço (240–900 s) nem carga de pesos
        Queue::fake();
        config(['app.debug' => true]);
        Http::fake(fn () => throw new ConnectionException('refused'));

        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('models.switch'), ['role' => 'tts', 'engine' => 'chatterbox'])
            ->assertOk()
            ->assertJsonPath('chatterbox.status', 'loading');

        Queue::assertPushed(LoadLocalModel::class, fn (LoadLocalModel $job) => $job->engine() === 'chatterbox'
            && $job->role() === 'tts');

        // Nada sai por HTTP na request: serviço e carga são coisa do job
        Http::assertNothingSent();
    }

    public function test_switch_repetido_nao_empilha_segunda_carga(): void
    {
        // Duplo clique / polling concorrente: o claim atômico do Cache
        // (Cache::add) garante um único job de carga por engine/papel
        Queue::fake();
        config(['app.debug' => true]);
        Http::fake(fn () => throw new ConnectionException('refused'));

        $user = User::factory()->create();

        foreach ([1, 2] as $_) {
            $this->actingAs($user)
                ->postJson(route('models.switch'), ['role' => 'tts', 'engine' => 'chatterbox'])
                ->assertOk();
        }

        Queue::assertPushed(LoadLocalModel::class, 1);
    }

    public function test_job_carrega_modelo_e_libera_vram_dos_demais(): void
    {
        Http::fake([
            // /healthz não casa com '*/health' — sem este stub o healthy()
            // tentaria conexão real (teste fica dependente do runner de pé)
            '*/healthz' => Http::response(['ok' => true]),
            '*/models/load' => Http::response(['status' => 'loading']),
            '*/models/unload' => Http::response(['status' => 'idle', 'roles' => []]),
            '*/models/status' => Http::response([
                'chatterbox' => ['status' => 'loading', 'roles' => ['tts']],
            ]),
        ]);

        Cache::store('database')->put(
            LoadLocalModel::loadingKey('tts', 'chatterbox'),
            ['started_at' => now()->timestamp],
            now()->addMinutes(30),
        );

        (new LoadLocalModel('chatterbox', 'tts'))->handle();

        // Carrega a engine pedida...
        Http::assertSent(fn ($request) => str_contains($request->url(), '/models/load')
            && $request['engine'] === 'chatterbox');

        // ...e descarrega os demais TTS do registry nos dois papéis (VRAM
        // livre) — regra 1 TTS + 1 STS: o STS (chatterbox_vc) permanece
        Http::assertSent(fn ($request) => str_contains($request->url(), '/models/unload')
            && $request['engine'] === 'qwen3' && $request['role'] === 'tts');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/models/unload')
            && $request['engine'] === 'qwen3' && $request['role'] === 'sts');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/models/unload')
            && $request['engine'] === 'chatterbox_vc');

        // Carga concluída: estado 'loading' sai do ar (status volta a ser o
        // do sidecar, agora 'ready')
        $this->assertNull(Cache::store('database')->get(LoadLocalModel::loadingKey('tts', 'chatterbox')));
    }

    public function test_job_com_servico_fora_grava_erro_e_limpa_loading(): void
    {
        config(['app.debug' => true]);
        Http::fake(fn () => throw new ConnectionException('refused'));

        Cache::store('database')->put(
            LoadLocalModel::loadingKey('tts', 'chatterbox'),
            ['started_at' => now()->timestamp],
            now()->addMinutes(30),
        );

        try {
            (new LoadLocalModel('chatterbox', 'tts'))->handle();
            $this->fail('O job deveria repassar a falha do sidecar.');
        } catch (\App\Services\RunnerUnavailableException) {
            //
        }

        // loading sai (o card não gira eternamente) e o erro fica visível
        // no status com o motivo — o usuário pode tentar de novo pelo botão
        $this->assertNull(Cache::store('database')->get(LoadLocalModel::loadingKey('tts', 'chatterbox')));
        $error = Cache::store('database')->get(LoadLocalModel::errorKey('tts', 'chatterbox'));
        $this->assertNotNull($error);
        $this->assertStringContainsString('indisponível', (string) $error['message']);

        $this->actingAs(User::factory()->create())
            ->getJson(route('models.status'))
            ->assertOk()
            ->assertJsonPath('chatterbox.status', 'error')
            ->assertJsonPath('chatterbox.error', fn (string $error) => str_contains($error, 'indisponível'));
    }

    public function test_status_mostra_loading_enquanto_o_job_nao_conclui(): void
    {
        // Janela em que o serviço ainda nem subiu: sem o overlay o card
        // mostraria 'down' e o botão de carregar voltaria no meio da carga
        Http::fake(fn () => throw new ConnectionException('refused'));

        Cache::store('database')->put(
            LoadLocalModel::loadingKey('tts', 'chatterbox'),
            ['started_at' => now()->timestamp],
            now()->addMinutes(30),
        );

        $this->actingAs(User::factory()->create())
            ->getJson(route('models.status'))
            ->assertOk()
            ->assertJsonPath('chatterbox.status', 'loading');
    }

    public function test_switch_de_servidor_dedicado_nao_passa_pelo_registry(): void
    {
        // Fish Speech não tem carga via registry: o switch despacha o boot pela
        // queue e devolve 'loading' para a UI acompanhar (ou 'error' quando a
        // engine não está instalada na máquina)
        Http::fake(fn () => throw new ConnectionException('refused'));

        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('models.switch'), ['role' => 'tts', 'engine' => 'fish_speech_v1'])
            ->assertOk()
            ->assertJsonPath('fish_speech_v1.status', fn (string $status) => in_array($status, ['loading', 'error'], true));
    }

    public function test_status_sinaliza_engines_do_runner_quando_ele_esta_fora(): void
    {
        Http::fake(fn () => throw new ConnectionException('refused'));

        $user = User::factory()->create();

        // runner inativo não gera "vazio": as engines dele reportam 'down' —
        // status passivo, consultar NÃO sobe o serviço (sobe ao gerar)
        $this->actingAs($user)
            ->getJson(route('models.status'))
            ->assertOk()
            ->assertJsonPath('chatterbox.status', 'down')
            ->assertJsonPath('chatterbox_vc.status', 'down')
            ->assertJsonPath('chatterbox_vc.message', fn (string $message) => str_contains($message, 'ao gerar'));
    }

    public function test_carregar_ai_runner_sem_ambiente_falha_rapido(): void
    {
        // Pacote sem o ambiente IA preparado (sem env-profile, debug=false):
        // o runner morreria no import — o switch falha rápido com mensagem
        // honesta em vez de despachar carga que nasce morta.
        config(['app.debug' => false]);

        $response = $this->actingAs(User::factory()->create())
            ->postJson(route('models.switch'), ['role' => 'tts', 'engine' => 'chatterbox']);

        $response->assertStatus(503)->assertJsonPath('ok', false);
        $this->assertStringContainsString('ambiente de IA local', (string) $response->json('message'));
        $this->assertNotNull($response->json('error'));

        // Nada foi enviado ao runner: nem /models/load, nem spawn
        Http::assertNothingSent();
    }

    public function test_preload_sts_sem_ambiente_tambem_falha_rapido(): void
    {
        config(['app.debug' => false]);

        $this->actingAs(User::factory()->create())
            ->postJson(route('models.preloadSts'))
            ->assertStatus(503)
            ->assertJsonPath('ok', false);

        Http::assertNothingSent();
    }

    public function test_preload_sts_despacha_carga_e_responde_na_hora(): void
    {
        Queue::fake();
        config(['app.debug' => true]);
        Http::fake(fn () => throw new ConnectionException('refused'));

        $this->actingAs(User::factory()->create())
            ->postJson(route('models.preloadSts'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('loading', true);

        Queue::assertPushed(LoadLocalModel::class, fn (LoadLocalModel $job) => $job->role() === 'sts');
        Http::assertNothingSent();
    }

    public function test_unload_com_servico_fora_do_ar_e_noop_sem_auto_start(): void
    {
        // enforceSingle descarrega os demais ao trocar de motor: com um
        // sidecar caído NADA está residente — o unload tem que ser no-op
        // instantâneo (antes ele auto-iniciava o serviço só para
        // "descarregar", estourando o max_execution_time da web).
        $manager = new \App\Services\LocalModelManager('http://127.0.0.1:9');
        Http::fake(fn () => throw new ConnectionException('refused'));

        $result = $manager->unload('chatterbox', 'tts');

        $this->assertSame(['status' => 'idle', 'roles' => []], $result);
    }
}
