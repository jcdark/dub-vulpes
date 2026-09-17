<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Project;
use App\Models\ReferenceVoice;
use App\Models\Track;
use App\Models\User;
use App\Models\Voice;
use App\Models\VoiceBinding;
use App\Services\FishAudioApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Biblioteca de vozes de referência (timbre-alvo do STS por track):
 * cadastro com áudio + avatar, autocomplete escopado por usuário e vínculo
 * via tracks.update.
 */
class ReferenceVoiceTest extends TestCase
{
    use RefreshDatabase;

    /** WAV mono 16-bit válido (duração real lida pelo ffprobe). */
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

    public function test_store_salva_audio_e_avatar_em_referencias(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('referenceVoices.store'), [
            'name' => 'Narrador original',
            'reference_audio' => UploadedFile::fake()->createWithContent('ref.wav', $this->wavBytes(8)),
            'avatar' => UploadedFile::fake()->image('avatar.png', 48, 48),
        ]);

        $response->assertOk()->assertJsonPath('ok', true);

        $voice = ReferenceVoice::query()
            ->where('user_id', $user->id)
            ->where('name', 'Narrador original')
            ->first();
        $this->assertNotNull($voice);
        $this->assertStringStartsWith('referencias/ref-', (string) $voice->audio_path);
        $this->assertStringStartsWith('referencias/avatars/av-', (string) $voice->avatar_path);

        Storage::disk('public')->assertExists($voice->audio_path);
        Storage::disk('public')->assertExists($voice->avatar_path);
    }

    public function test_store_rejeita_clipe_curto(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('referenceVoices.store'), [
                'name' => 'Curto demais',
                'reference_audio' => UploadedFile::fake()->createWithContent('ref.wav', $this->wavBytes(1)),
            ])
            ->assertStatus(422);

        $this->assertSame(0, ReferenceVoice::count());
    }

    public function test_index_busca_por_nome_escopo_do_usuario(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Narrador original', 'audio_path' => 'referencias/a.wav']);
        ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Vilão', 'audio_path' => 'referencias/b.wav']);
        ReferenceVoice::create(['user_id' => $other->id, 'name' => 'Narrador do outro', 'audio_path' => 'referencias/c.wav']);

        $this->actingAs($user)
            ->getJson(route('referenceVoices.index', ['q' => 'narrador']))
            ->assertOk()
            ->tap(function ($response) {
                $names = collect($response->json('voices'))->pluck('name');
                $this->assertContains('Narrador original', $names);
                $this->assertNotContains('Vilão', $names);
                $this->assertNotContains('Narrador do outro', $names);
            });

        // sem q: todas as do usuário (máx. 10)
        $this->actingAs($user)
            ->getJson(route('referenceVoices.index'))
            ->assertOk()
            ->assertJsonCount(2, 'voices');
    }

    public function test_recent_lista_vozes_vinculadas_a_tracks_mais_novas_primeiro(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $antiga = ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Antiga', 'audio_path' => 'referencias/a.wav']);
        $nova = ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Nova', 'audio_path' => 'referencias/b.wav']);
        $nuncaUsada = ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Nunca usada', 'audio_path' => 'referencias/c.wav']);
        $doOutro = ReferenceVoice::create(['user_id' => $other->id, 'name' => 'De outro', 'audio_path' => 'referencias/d.wav']);

        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create(['project_id' => $project->id, 'name' => 'Capítulo', 'original_video_path' => '', 'duration_seconds' => 10]);

        // Faixa antiga usa "Antiga"; faixa nova usa "Nova" — a ordem do recent
        // vem do updated_at da track (mais recente primeiro)
        $trackAntiga = Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'T1', 'reference_voice_id' => $antiga->id]);
        $trackNova = Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'T2', 'reference_voice_id' => $nova->id]);
        $trackAntiga->forceFill(['updated_at' => now()->subDay()])->saveQuietly();

        // Track do outro usuário usando a voz dele: fora do escopo
        $otherProject = Project::create(['user_id' => $other->id, 'name' => 'Outro']);
        $otherChapter = Chapter::create(['project_id' => $otherProject->id, 'name' => 'Cap', 'original_video_path' => '', 'duration_seconds' => 10]);
        Track::create(['chapter_id' => $otherChapter->id, 'type' => 'audio', 'name' => 'T3', 'reference_voice_id' => $doOutro->id]);

        $names = $this->actingAs($user)
            ->getJson(route('referenceVoices.recent'))
            ->assertOk()
            ->json('voices');

        // Só as vinculadas ao usuário, sem repetição, mais recente primeiro
        $this->assertSame(['Nova', 'Antiga'], array_column($names, 'name'));
    }

    public function test_recent_vazia_sem_vozes_vinculadas(): void
    {
        $user = User::factory()->create();
        ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Solteira', 'audio_path' => 'referencias/a.wav']);

        $this->actingAs($user)
            ->getJson(route('referenceVoices.recent'))
            ->assertOk()
            ->assertJsonCount(0, 'voices');
    }

    public function test_tracks_update_vincula_e_remove_voz_de_referencia(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo',
            'original_video_path' => '',
            'duration_seconds' => 60,
        ]);
        $track = Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'Locução']);

        $mine = ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Minha', 'audio_path' => 'referencias/a.wav']);
        $foreign = ReferenceVoice::create(['user_id' => User::factory()->create()->id, 'name' => 'De outro', 'audio_path' => 'referencias/b.wav']);

        // vínculo válido
        $this->actingAs($user)
            ->patch(route('tracks.update', [$project, $chapter, $track]), ['reference_voice_id' => $mine->id])
            ->assertRedirect();

        $this->assertSame($mine->id, $track->refresh()->reference_voice_id);

        // referência de outro usuário é rejeitada
        $this->actingAs($user)
            ->patch(route('tracks.update', [$project, $chapter, $track]), ['reference_voice_id' => $foreign->id])
            ->assertSessionHasErrors('reference_voice_id');

        // remoção do vínculo (null)
        $this->actingAs($user)
            ->patch(route('tracks.update', [$project, $chapter, $track]), ['reference_voice_id' => null])
            ->assertRedirect();

        $this->assertNull($track->refresh()->reference_voice_id);
    }

    /** Stub do FishAudioApi: getModel devolve o modelo configurado. */
    private function stubFishApi(array $model): FishAudioApi
    {
        $api = new class('', 'https://api.fish.audio.test') extends FishAudioApi
        {
            public array $stub = [];

            public function getModel(string $id): array
            {
                return $this->stub;
            }
        };
        $api->stub = $model;
        $this->app->instance(FishAudioApi::class, $api);

        return $api;
    }

    public function test_from_fish_baixa_amostra_e_capa_e_cria_referencia(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $this->stubFishApi([
            'title' => 'Narrador Fish',
            'cover_image' => 'covers/cover.jpg',
            'samples' => [['audio' => 'https://public-platform.r2.fish.audio/amostra.mp3']],
        ]);

        Http::fake([
            'public-platform.r2.fish.audio/amostra.mp3' => Http::response($this->wavBytes(12), 200),
            'public-platform.r2.fish.audio/covers/cover.jpg' => Http::response(
                str_repeat('JPEG-BYTES-', 12),
                200,
            ),
        ]);

        $this->actingAs($user)
            ->post(route('referenceVoices.fromFish'), ['fish_voice_id' => 'abc123'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('voice.name', 'Narrador Fish')
            ->assertJsonPath('voice.avatar_url', 'https://public-platform.r2.fish.audio/covers/cover.jpg');

        $voice = ReferenceVoice::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($voice);
        $this->assertStringStartsWith('referencias/ref-', (string) $voice->audio_path);
        $this->assertStringEndsWith('.mp3', (string) $voice->audio_path);
        // Capa do Fish fica como URL (CDN), não como arquivo local
        $this->assertSame('https://public-platform.r2.fish.audio/covers/cover.jpg', $voice->avatar_path);

        Storage::disk('public')->assertExists($voice->audio_path);
    }

    public function test_from_fish_usa_nome_enviado_e_aceita_task_id_da_amostra(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $this->stubFishApi([
            'title' => 'Título no Fish',
            'samples' => [['task_id' => 'task-999']], // amostra só via task_id
        ]);

        Http::fake([
            'platform.r2.fish.audio/task/task-999.mp3' => Http::response($this->wavBytes(10), 200),
        ]);

        $this->actingAs($user)
            ->post(route('referenceVoices.fromFish'), [
                'fish_voice_id' => 'abc123',
                'name' => 'Meu nome customizado',
            ])
            ->assertOk()
            ->assertJsonPath('voice.name', 'Meu nome customizado');

        $voice = ReferenceVoice::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($voice);
        $this->assertNull($voice->avatar_path); // sem capa no modelo
        Storage::disk('public')->assertExists($voice->audio_path);
    }

    public function test_from_fish_sem_amostra_retorna_erro(): void
    {
        $user = User::factory()->create();
        $this->stubFishApi(['title' => 'Sem amostra']);

        $this->actingAs($user)
            ->post(route('referenceVoices.fromFish'), ['fish_voice_id' => 'abc'])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertSame(0, ReferenceVoice::count());
    }

    public function test_from_fish_rejeita_amostra_fora_da_duracao(): void
    {
        $user = User::factory()->create();
        $this->stubFishApi([
            'title' => 'Amostra curtinha',
            'samples' => [['audio' => 'https://public-platform.r2.fish.audio/curta.mp3']],
        ]);

        Http::fake([
            'public-platform.r2.fish.audio/curta.mp3' => Http::response($this->wavBytes(1), 200),
        ]);

        $this->actingAs($user)
            ->post(route('referenceVoices.fromFish'), ['fish_voice_id' => 'abc'])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertSame(0, ReferenceVoice::count());
    }

    public function test_from_elevenlabs_baixa_previa_e_cria_referencia(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $voice = Voice::forceCreate(['user_id' => $user->id, 'name' => 'Voz Eleven']);
        VoiceBinding::create([
            'voice_id' => $voice->id,
            'provider' => 'elevenlabs',
            'provider_voice_id' => 'el-123',
            'status' => 'ready',
            'metadata' => ['preview_url' => 'https://cdn.elevenlabs.test/preview.mp3'],
        ]);

        Http::fake([
            'cdn.elevenlabs.test/preview.mp3' => Http::response(
                $this->wavBytes(9),
                200,
                ['Content-Type' => 'audio/wav'],
            ),
        ]);

        $this->actingAs($user)
            ->post(route('referenceVoices.fromElevenLabs'), [
                'voice_id' => $voice->id,
                'name' => 'Ref Eleven',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('voice.name', 'Ref Eleven');

        $reference = ReferenceVoice::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($reference);
        $this->assertStringStartsWith('referencias/ref-', (string) $reference->audio_path);
        $this->assertStringEndsWith('.wav', (string) $reference->audio_path);
        Storage::disk('public')->assertExists($reference->audio_path);
    }

    public function test_from_elevenlabs_sem_previa_retorna_erro(): void
    {
        $user = User::factory()->create();

        $voice = Voice::forceCreate(['user_id' => $user->id, 'name' => 'Sem prévia']);
        VoiceBinding::create([
            'voice_id' => $voice->id,
            'provider' => 'elevenlabs',
            'provider_voice_id' => 'el-456',
            'status' => 'ready',
            'metadata' => [],
        ]);

        $this->actingAs($user)
            ->post(route('referenceVoices.fromElevenLabs'), ['voice_id' => $voice->id])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertSame(0, ReferenceVoice::count());
    }

    public function test_from_local_copia_referencia_idioma_e_avatar(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $voice = Voice::forceCreate([
            'user_id' => $user->id,
            'name' => 'Voz Local',
            'language' => 'pt-BR',
            'avatar' => 'voices/0/avatar.png',
            'reference_audio_path' => 'voices/0/reference.wav',
        ]);
        Storage::disk('public')->put('voices/0/reference.wav', $this->wavBytes(12));

        $this->actingAs($user)
            ->post(route('referenceVoices.fromLocal'), [
                'voice_id' => $voice->id,
                'name' => 'Ref da local',
                'language' => 'pt-PT',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('voice.name', 'Ref da local');

        $reference = ReferenceVoice::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($reference);
        $this->assertSame('pt-PT', $reference->language);
        $this->assertStringStartsWith('referencias/ref-', (string) $reference->audio_path);
        Storage::disk('public')->assertExists($reference->audio_path);
        // A voz local continua existindo com o clipe original
        $this->assertNotNull($voice->fresh());
        Storage::disk('public')->assertExists('voices/0/reference.wav');
    }

    public function test_from_local_sem_referencia_retorna_erro(): void
    {
        $user = User::factory()->create();
        $voice = Voice::forceCreate(['user_id' => $user->id, 'name' => 'Sem clipe']);

        $this->actingAs($user)
            ->post(route('referenceVoices.fromLocal'), ['voice_id' => $voice->id])
            ->assertStatus(404)
            ->assertJsonPath('ok', false);

        $this->assertSame(0, ReferenceVoice::count());
    }

    public function test_update_e_exclui_voz_de_referencia(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $stranger = User::factory()->create();

        $voice = ReferenceVoice::create([
            'user_id' => $user->id,
            'name' => 'Antiga',
            'language' => 'pt',
            'avatar_path' => 'referencias/avatars/av-1.jpg',
            'audio_path' => 'referencias/ref-1.mp3',
        ]);
        Storage::disk('public')->put('referencias/ref-1.mp3', 'AUDIO');
        Storage::disk('public')->put('referencias/avatars/av-1.jpg', 'IMG');

        // estranho não edita
        $this->actingAs($stranger)
            ->patchJson(route('referenceVoices.update', $voice), ['name' => 'Hack'])
            ->assertForbidden();

        $this->actingAs($user)
            ->patchJson(route('referenceVoices.update', $voice), [
                'name' => 'Nova',
                'language' => 'pt-BR',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('voice.name', 'Nova');

        $voice->refresh();
        $this->assertSame('Nova', $voice->name);
        $this->assertSame('pt-BR', $voice->language);

        // avatar em URL externa (capa Fish) não é arquivo local
        $voice->update(['avatar_path' => 'https://public-platform.r2.fish.audio/capa.jpg']);

        $this->actingAs($user)
            ->deleteJson(route('referenceVoices.destroy', $voice))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertNull($voice->fresh());
        Storage::disk('public')->assertMissing('referencias/ref-1.mp3');
        // o avatar local antigo ficou órfão ao virar URL externa — o delete
        // só remove o arquivo quando o avatar_path ainda aponta pra ele
    }
}
