<?php

namespace Tests\Feature;

use App\Jobs\TranscribeVoiceReference;
use App\Models\User;
use App\Models\Voice;
use App\Services\VoiceReferenceTranscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Transcrição do clipe de referência de uma voz (WhisperX na fila): botão
 * "Transcrever áudio" do modal de edição e preenchimento automático ANTES de
 * gerar com Drama-3/Fish Speech — engines que clonam por referência
 * in-context e precisam do texto do clipe (example_text).
 */
class VoiceReferenceTranscribeTest extends TestCase
{
    use RefreshDatabase;

    public function test_endpoint_despacha_job_e_status_acompanha(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz sem texto',
            'reference_audio_path' => 'voices/1/reference.wav',
        ]);

        $this->actingAs($user)
            ->postJson(route('voices.transcribeReference', $voice))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'queued');

        Queue::assertPushed(TranscribeVoiceReference::class);

        // Status queued (chave no cache escrita pelo endpoint)
        $this->actingAs($user)
            ->getJson(route('voices.transcribeReference.status', $voice))
            ->assertOk()
            ->assertJsonPath('status', 'queued');

        // Job concluiu: texto salvo na voz e status done devolve o texto
        Cache::store('database')->put(
            TranscribeVoiceReference::statusKey($voice->id),
            ['status' => 'done'],
            now()->addMinutes(15),
        );
        $voice->update(['example_text' => 'Transcrição automática do clipe.']);

        $this->actingAs($user)
            ->getJson(route('voices.transcribeReference.status', $voice))
            ->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('example_text', 'Transcrição automática do clipe.');
    }

    public function test_status_sem_chave_reflete_o_texto_atual_da_voz(): void
    {
        $user = User::factory()->create();
        $comTexto = Voice::create([
            'user_id' => $user->id,
            'name' => 'Com texto',
            'reference_audio_path' => 'voices/2/reference.wav',
            'example_text' => 'Já transcrita',
        ]);
        $semTexto = Voice::create([
            'user_id' => $user->id,
            'name' => 'Sem texto',
            'reference_audio_path' => 'voices/3/reference.wav',
        ]);

        $this->actingAs($user)
            ->getJson(route('voices.transcribeReference.status', $comTexto))
            ->assertOk()
            ->assertJsonPath('status', 'done');

        $this->actingAs($user)
            ->getJson(route('voices.transcribeReference.status', $semTexto))
            ->assertOk()
            ->assertJsonPath('status', 'idle');
    }

    public function test_endpoint_403_para_voz_de_outro_usuario_e_422_sem_clipe(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $outra = Voice::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Alheia',
            'reference_audio_path' => 'voices/9/reference.wav',
        ]);
        $semClipe = Voice::create([
            'user_id' => $user->id,
            'name' => 'Sem clipe',
        ]);

        $this->actingAs($user)
            ->postJson(route('voices.transcribeReference', $outra))
            ->assertStatus(403);

        $this->actingAs($user)
            ->postJson(route('voices.transcribeReference', $semClipe))
            ->assertStatus(422);
    }

    public function test_ensure_for_engine_so_atua_onde_precisa(): void
    {
        // Engine sem exigência de texto (chatterbox): não transcreve nem
        // explode sem clipe
        $semClipe = Voice::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Nuvem',
        ]);
        VoiceReferenceTranscriber::ensureForEngine($semClipe, 'chatterbox');
        $this->assertNull($semClipe->example_text);

        // Drama-3 com texto já preenchido: nada a fazer (geração vai direto)
        $comTexto = Voice::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Pronta',
            'reference_audio_path' => 'voices/5/reference.wav',
            'example_text' => 'Texto já existente',
        ]);
        VoiceReferenceTranscriber::ensureForEngine($comTexto, 'drama3');
        $this->assertSame('Texto já existente', $comTexto->fresh()->example_text);
    }

    public function test_ensure_for_engine_exige_clipe_para_drama3(): void
    {
        $voice = Voice::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Sem clipe',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('clipe de referência');

        VoiceReferenceTranscriber::ensureForEngine($voice, 'drama3');
    }
}
