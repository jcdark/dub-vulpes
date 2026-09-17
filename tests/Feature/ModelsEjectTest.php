<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ejeção manual de modelos locais (POST /models/eject): descarrega a engine
 * no sidecar correto pelo papel declarado; servidores dedicados (runtime
 * null, ex.: Fish Speech) têm o processo encerrado — idempotente quando o
 * servidor já está fora do ar.
 */
class ModelsEjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_eject_descarrega_engine_do_runner(): void
    {
        Http::fake(['*/models/unload' => Http::response(['status' => 'idle', 'roles' => []])]);

        $user = User::factory()->create();
        $this->actingAs($user)
            ->postJson('/models/eject', ['engine' => 'chatterbox'])
            ->assertOk();

        Http::assertSent(function ($request) {
            return str_contains((string) $request->url(), '/models/unload')
                && $request['engine'] === 'chatterbox'
                && $request['role'] === 'tts';
        });
    }

    public function test_eject_do_seed_vc_vai_ao_sidecar_dedicado(): void
    {
        Http::fake(['*/models/unload' => Http::response(['status' => 'idle', 'roles' => []])]);

        $user = User::factory()->create();
        $this->actingAs($user)
            ->postJson('/models/eject', ['engine' => 'seed_vc'])
            ->assertOk();

        Http::assertSent(function ($request) {
            return str_contains((string) $request->url(), '/models/unload')
                && $request['engine'] === 'seed_vc'
                && $request['role'] === 'sts';
        });
    }

    public function test_eject_encerra_servidor_dedicado(): void
    {
        // Fish Speech: ejeção = encerrar o processo do servidor; sem processo
        // escutando a porta é sucesso idempotente (nada a fazer)
        $user = User::factory()->create();
        $this->actingAs($user)
            ->postJson('/models/eject', ['engine' => 'fish_speech_v1'])
            ->assertOk();
    }
}
