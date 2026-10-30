<?php

namespace Tests\Feature;

use App\Jobs\TranscribeVoiceReference;
use App\Models\User;
use App\Models\Voice;
use App\Services\VoiceReferenceTranscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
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
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz sem texto',
            'reference_audio_path' => 'voices/1/reference.wav',
        ]);
        Storage::disk('public')->put('voices/1/reference.wav', 'CLIP');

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
        // Sem clipe E sem binding (Fish/ElevenLabs): nenhuma fonte de áudio
        $semAudio = Voice::create([
            'user_id' => $user->id,
            'name' => 'Sem áudio',
        ]);

        $this->actingAs($user)
            ->postJson(route('voices.transcribeReference', $outra))
            ->assertStatus(403);

        $this->actingAs($user)
            ->postJson(route('voices.transcribeReference', $semAudio))
            ->assertStatus(422);
    }

    public function test_reference_audio_baixa_amostra_elevenlabs_quando_sem_clipe(): void
    {
        Queue::fake();
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Importada ElevenLabs',
        ]);
        $voice->bindings()->create([
            'provider' => 'elevenlabs',
            'provider_voice_id' => 'IKne3meq5aSn9XLyUdCD',
            'status' => 'ready',
            'metadata' => ['preview_url' => 'https://storage.googleapis.com/eleven-public-prod/premade/x.mp3'],
        ]);

        Http::fake([
            'storage.googleapis.com/*' => Http::response('FAKE-MP3-BYTES'),
        ]);

        // O player do modal: sem clipe local, a amostra vira o clipe canônico
        $this->actingAs($user)
            ->get(route('voices.reference-audio', $voice))
            ->assertOk();

        $voice->refresh();
        $this->assertNotNull($voice->reference_audio_path);
        $this->assertSame('FAKE-MP3-BYTES', Storage::disk('public')->get($voice->reference_audio_path));
    }

    public function test_reference_audio_baixa_amostra_fish_servida_no_bucket_r2(): void
    {
        // Voz clonada direto no Fish online: a amostra vem pré-assinada do
        // bucket R2 da Fish (r2.cloudflarestorage.com), fora do domínio fish.audio
        Queue::fake();
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Clonada no Fish',
            'fish_audio_voice_id' => 'c0ee5bc1981c473fbb8780b5f9fe5de2',
        ]);

        Http::fake([
            'fish.audio/api/v1/model/c0ee5bc1*' => Http::response([
                'samples' => [['task_id' => '34181b5d', 'audio' => null]],
            ]),
            'c97f3361a1c971323738e24f451a0225.r2.cloudflarestorage.com/*' => Http::response('R2-MP3-BYTES'),
        ]);

        $this->actingAs($user)
            ->postJson(route('voices.transcribeReference', $voice))
            ->assertOk();

        $voice->refresh();
        $this->assertNotNull($voice->reference_audio_path);
        $this->assertSame('R2-MP3-BYTES', Storage::disk('public')->get($voice->reference_audio_path));
        Queue::assertPushed(TranscribeVoiceReference::class);
    }

    public function test_reference_audio_serve_o_clipe_local_existente(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Com clipe',
            'reference_audio_path' => 'voices/7/reference.mp3',
        ]);
        Storage::disk('public')->put('voices/7/reference.mp3', 'CLIP-BYTES');

        $response = $this->actingAs($user)
            ->get(route('voices.reference-audio', $voice));
        $response->assertOk();
        $this->assertSame('CLIP-BYTES', file_get_contents($response->getFile()->getPathname()));
    }

    public function test_transcrever_baixa_a_amostra_antes_de_despachar(): void
    {
        Queue::fake();
        Storage::fake('public');
        $user = User::factory()->create();
        // Voz clonada no Fish online SEM clipe local: só a prévia da nuvem
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Clonada online',
        ]);
        $voice->bindings()->create([
            'provider' => 'elevenlabs',
            'provider_voice_id' => 'pv-123',
            'status' => 'ready',
            'metadata' => ['preview_url' => 'https://api.elevenlabs.io/v1/voices/pv-123/previews/audio'],
        ]);

        Http::fake([
            'api.elevenlabs.io/*' => Http::response('ONLINE-SAMPLE'),
        ]);

        $this->actingAs($user)
            ->postJson(route('voices.transcribeReference', $voice))
            ->assertOk()
            ->assertJsonPath('status', 'queued');

        Queue::assertPushed(TranscribeVoiceReference::class);
        $voice->refresh();
        $this->assertNotNull($voice->reference_audio_path);
        $this->assertSame('ONLINE-SAMPLE', Storage::disk('public')->get($voice->reference_audio_path));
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
