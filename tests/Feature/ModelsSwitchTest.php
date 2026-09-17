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
}
