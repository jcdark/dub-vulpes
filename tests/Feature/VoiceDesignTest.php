<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Criar Voz" multi-motor (POST /voices/design): fish (padrão/retrocompatível
 * via stub), elevenlabs (normalização dos previews) e os locais — qwen3 no
 * ai-runner (8765) e omnivoice no sidecar próprio (8767), candidatos lidos
 * do wav gravado.
 */
class VoiceDesignTest extends TestCase
{
    use RefreshDatabase;

    public function test_design_rejeita_engine_desconhecida(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)
            ->postJson(route('voices.design'), ['engine' => 'madeup', 'instruction' => 'Voz'])
            ->assertStatus(422);
    }

    public function test_design_com_qwen3_chama_o_runner_e_normaliza_candidatas(): void
    {
        Http::fake(function ($request) {
            if (str_contains((string) $request->url(), '/voice-design')) {
                $outPath = $request['out_path'];
                file_put_contents($outPath, 'RIFF-wav-bytes');

                return Http::response(['out_path' => $outPath, 'sample_rate' => 24000, 'duration' => 6.5]);
            }

            return Http::response([], 200);
        });

        $user = User::factory()->create();
        $this->actingAs($user)
            ->postJson(route('voices.design'), [
                'engine' => 'qwen3',
                'instruction' => 'Voz feminina jovem e animada',
                'reference_text' => 'Olá, tudo bem?',
                'n' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('engine', 'qwen3')
            ->assertJsonCount(2, 'candidates')
            ->assertJsonPath('candidates.0.duration_ms', 6500);

        Http::assertSent(function ($request) {
            return str_contains((string) $request->url(), '/voice-design')
                && $request['instruct'] === 'Voz feminina jovem e animada'
                && $request['text'] === 'Olá, tudo bem?';
        });
    }

    public function test_design_com_omnivoice_posta_no_sidecar_e_normaliza_candidatas(): void
    {
        Http::fake(function ($request) {
            if (str_contains((string) $request->url(), '/voice-design')) {
                $outPath = $request['out_path'];
                file_put_contents($outPath, 'RIFF-wav-bytes');

                return Http::response(['out_path' => $outPath, 'sample_rate' => 24000, 'duration' => 6.5]);
            }

            return Http::response([], 200);
        });

        $user = User::factory()->create();
        $response = $this->actingAs($user)
            ->postJson(route('voices.design'), [
                'engine' => 'omnivoice',
                'instruction' => 'Mulher jovem, voz suave, sotaque brasileiro',
                'n' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('engine', 'omnivoice')
            ->assertJsonCount(2, 'candidates')
            ->assertJsonPath('candidates.0.duration_ms', 6500);

        $this->assertStringStartsWith('omnivoice-', (string) $response->json('candidates.0.id'));

        Http::assertSent(function ($request) {
            return str_contains((string) $request->url(), ':8767/voice-design')
                && $request['instruct'] === 'Mulher jovem, voz suave, sotaque brasileiro'
                && $request['text'] === 'Olá! Esta é uma prévia da voz criada a partir da sua descrição.';
        });
    }

    public function test_design_com_elevenlabs_normaliza_previews(): void
    {
        config(['engines.globals.elevenlabs' => 'sk_test_key_1234567890']);

        Http::fake([
            'api.elevenlabs.io/*' => Http::response([
                'previews' => [
                    [
                        'generated_voice_id' => 'pv1',
                        'audio_base64' => base64_encode('PREVIEW-1'),
                        'duration_secs' => 7.2,
                    ],
                ],
            ]),
        ]);

        $user = User::factory()->create();
        $this->actingAs($user)
            ->postJson(route('voices.design'), [
                'engine' => 'elevenlabs',
                'instruction' => 'Locutor cinematográfico, grave e pausado',
            ])
            ->assertOk()
            ->assertJsonPath('engine', 'elevenlabs')
            ->assertJsonPath('candidates.0.id', 'pv1')
            ->assertJsonPath('candidates.0.duration_ms', 7200)
            ->assertJsonPath('candidates.0.audio_base64', base64_encode('PREVIEW-1'));
    }

    public function test_design_aceita_previa_de_600_caracteres_e_rejeita_601(): void
    {
        // ~600 chars ≈ 30s+ de fala (pedido do dono, 09/11/2026)
        Http::fake(function ($request) {
            if (str_contains((string) $request->url(), '/voice-design')) {
                $outPath = $request['out_path'];
                file_put_contents($outPath, 'RIFF-wav-bytes');

                return Http::response(['out_path' => $outPath, 'sample_rate' => 24000, 'duration' => 31.2]);
            }

            return Http::response([], 200);
        });

        $user = User::factory()->create();
        // mb_* porque o limite do Laravel conta CARACTERES (str_pad conta bytes)
        $long = mb_substr(str_repeat('Cena final de dublagem com emoção intensa. ', 30), 0, 600);

        $this->actingAs($user)
            ->postJson(route('voices.design'), [
                'engine' => 'qwen3',
                'instruction' => 'Voz feminina dramática de anime',
                'reference_text' => $long,
            ])
            ->assertOk()
            ->assertJsonPath('candidates.0.duration_ms', 31200);

        Http::assertSent(fn ($request) => str_contains((string) $request->url(), '/voice-design')
            && str_starts_with((string) $request['text'], 'Cena final')
            && mb_strlen((string) $request['text']) === 600);

        $this->actingAs($user)
            ->postJson(route('voices.design'), [
                'engine' => 'qwen3',
                'instruction' => 'Voz feminina dramática de anime',
                'reference_text' => $long.'x',
            ])
            ->assertStatus(422);
    }

    public function test_design_elevenlabs_sem_chave_retorna_erro(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)
            ->postJson(route('voices.design'), ['engine' => 'elevenlabs', 'instruction' => 'Voz'])
            ->assertStatus(422);
    }
}
