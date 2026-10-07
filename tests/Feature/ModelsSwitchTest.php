<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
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

    public function test_switch_carrega_e_libera_vram_dos_demais(): void
    {
        Http::fake([
            '*/health' => Http::response(['status' => 'ok']),
            // /healthz não casa com '*/health' — sem este stub o healthy()
            // tentaria conexão real (teste fica dependente do runner de pé)
            '*/healthz' => Http::response(['ok' => true]),
            '*/models/load' => Http::response(['status' => 'loading']),
            '*/models/unload' => Http::response(['status' => 'idle', 'roles' => []]),
            '*/models/status' => Http::response([
                'chatterbox' => ['status' => 'loading', 'roles' => ['tts']],
            ]),
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('models.switch'), ['role' => 'tts', 'engine' => 'chatterbox'])
            ->assertOk();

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
        // honesta em vez de esperar 240 s (ou fatal de 30 s no ini velho).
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

    public function test_carregar_com_servico_caido_responde_rapido_com_orientacao(): void
    {
        // Ambiente IA presente (debug=true pula o guard) mas serviço FORA do
        // ar: o switch dispara o início em segundo plano, espera pouco (15 s
        // em produção; instantâneo em testes) e devolve orientação — nunca
        // o fatal de max_execution_time da web.
        config(['app.debug' => true]);
        Http::fake(fn () => throw new ConnectionException('refused'));

        $response = $this->actingAs(User::factory()->create())
            ->postJson(route('models.switch'), ['role' => 'tts', 'engine' => 'chatterbox']);

        $response->assertStatus(503)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'segundo plano'));
        $this->assertNotNull($response->json('detail'));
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
