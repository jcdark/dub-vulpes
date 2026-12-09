<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ClipGeneration;
use App\Models\Project;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\TrackClipHistory;
use App\Models\User;
use App\Models\Voice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Fluxo assíncrono da T4: o POST cria ClipGeneration e despacha o job
 * (fila sync nos testes → executa inline e termina ready).
 */
class GenerateClipAudioTest extends TestCase
{
    use RefreshDatabase;

    protected FakeEngineProvider $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->fake = new FakeEngineProvider;
        config(['engines.tts.fish' => [
            'label' => 'Fish Audio',
            'kind' => 'cloud',
            'provider' => fn () => $this->fake,
        ]]);
    }

    /** @return array{User, Project, Chapter, Track, Track, TrackClip} */
    protected function seedChapter(): array
    {
        $user = User::factory()->create();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Projeto']);
        $chapter = Chapter::create([
            'project_id' => $project->id,
            'name' => 'Capítulo 1',
            'original_video_path' => '',
            'duration_seconds' => 120,
        ]);
        $subtitleTrack = Track::create(['chapter_id' => $chapter->id, 'type' => 'subtitle', 'name' => 'Legenda']);
        $audioTrack = Track::create(['chapter_id' => $chapter->id, 'type' => 'audio', 'name' => 'Locução']);
        $clip = TrackClip::create([
            'track_id' => $subtitleTrack->id,
            'start_time' => 1.0,
            'end_time' => 4.0,
            'content' => 'Olá mundo',
        ]);

        return [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip];
    }

    public function test_generate_flow_completes_and_updates_clip(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-1']);

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá mundo', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id],
        );

        $generationId = $response->json('generation');
        $this->assertNotNull($generationId);

        $generation = ClipGeneration::find($generationId);
        $this->assertSame('ready', $generation->status, (string) $generation->error);

        $audioClip = $audioTrack->clips()->first();
        $this->assertNotNull($audioClip);
        $this->assertTrue(Storage::disk('public')->exists($audioClip->media_path));
        $this->assertTrue((bool) $clip->fresh()->is_generated);
    }

    public function test_regenerate_archives_previous_audio_in_history(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-1']);

        $audioClip = $audioTrack->clips()->create([
            'start_time' => 1.0,
            'end_time' => 2.0,
            'content' => 'antigo',
            'media_path' => 'projects/1/old.mp3',
            'is_generated' => true,
        ]);

        $this->actingAs($user)->postJson(
            route('clips.regenerateAudio', [$project, $chapter, $audioTrack, $audioClip]),
            ['text' => 'novo texto', 'voice_id' => $voice->id],
        )->assertOk();

        $this->assertSame(1, TrackClipHistory::where('track_clip_id', $audioClip->id)->count());
        $audioClip->refresh();
        $this->assertSame('novo texto', $audioClip->content);
        $this->assertNotSame('projects/1/old.mp3', $audioClip->media_path);
    }

    public function test_model_da_geracao_e_persistido_no_clip_generation(): void
    {
        // Regra do dono (05/11/2026): modelo de geração Fish Audio escolhido
        // nos radios do modal — s3-pro / s3-pro-free / s2-pro / s2.1-pro / drama-3
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-1']);

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'engine' => 'fish', 'model' => 'drama-3'],
        )->assertOk();

        $this->assertSame('drama-3', ClipGeneration::find($response->json('generation'))->model);
    }

    public function test_model_invalido_e_rejeitado(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-1']);

        $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'model' => 'nao-existe'],
        )->assertStatus(422);

        $this->assertSame(0, $this->fake->calls);
    }

    public function test_model_do_regenerate_e_persistido(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-1']);

        $audioClip = $audioTrack->clips()->create([
            'start_time' => 1.0,
            'end_time' => 2.0,
            'content' => 'antigo',
            'media_path' => 'projects/1/old.mp3',
            'is_generated' => true,
        ]);

        $response = $this->actingAs($user)->postJson(
            route('clips.regenerateAudio', [$project, $chapter, $audioTrack, $audioClip]),
            ['text' => 'novo texto', 'voice_id' => $voice->id, 'engine' => 'fish', 'model' => 's2-pro'],
        )->assertOk();

        $this->assertSame('s2-pro', ClipGeneration::find($response->json('generation'))->model);
    }

    public function test_provider_failure_marks_generation_failed_with_message(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-1']);
        $this->fake->failInTts = new \RuntimeException('API fora do ar');

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('failed', $generation->status);
        $this->assertStringContainsString('API fora do ar', (string) $generation->error);
    }

    public function test_local_engine_ejeta_residente_carrega_e_gera_com_plano_de_etapas(): void
    {
        // /v1/health precisa vir ANTES de '*/health': o wildcard casa os dois,
        // e Fish Speech "saúde ok" poria etapas de ejeção a mais no plano
        // (idem no teste abaixo). Antes do load: qwen3 residente (será
        // ejetado) e chatterbox (alvo) não; após o load o waitReady vê o
        // alvo pronto — resposta estática deixaria o polling em loop até o
        // timeout de 600s.
        $chatterboxLoaded = false;
        Http::fake([
            '*/v1/health' => Http::response(['status' => 'down'], 503),
            '*/health' => Http::response(['status' => 'ok']),
            // /healthz não casa com '*/health' (ver ModelsSwitchTest)
            '*/healthz' => Http::response(['ok' => true]),
            '*/models/load' => function () use (&$chatterboxLoaded) {
                $chatterboxLoaded = true;

                return Http::response(['status' => 'loading']);
            },
            '*/models/unload' => Http::response(['status' => 'idle', 'roles' => []]),
            '*/models/status' => function () use (&$chatterboxLoaded) {
                return Http::response($chatterboxLoaded ? [
                    'chatterbox' => ['status' => 'ready', 'roles' => ['tts']],
                    'qwen3' => ['status' => 'idle', 'roles' => []],
                ] : [
                    'qwen3' => ['status' => 'ready', 'roles' => ['tts']],
                    'chatterbox' => ['status' => 'idle', 'roles' => []],
                ]);
            },
        ]);

        config(['engines.tts.chatterbox' => [
            'label' => 'Chatterbox (local)',
            'kind' => 'local',
            'runtime' => 'ai_runner',
            'provider' => fn () => $this->fake,
        ]]);

        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz local',
            'reference_audio_path' => 'voices/1/reference.wav',
        ]);

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'engine' => 'chatterbox'],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('ready', $generation->status, (string) $generation->error);
        $this->assertSame('tts', $generation->stage);

        // Plano: ejetar o residente (qwen3) → carregar o alvo → gerar
        $steps = $generation->plannedSteps();
        $this->assertSame(['eject', 'load', 'tts'], array_column($steps, 'key'));
        $this->assertContains('Qwen3-TTS', $steps[0]['engines']);
        $this->assertSame('Chatterbox (local)', $steps[1]['engine']);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/models/load')
            && $request['engine'] === 'chatterbox');

        // Regra 1 TTS + 1 STS: carregar o TTS desta geração descarrega os
        // demais TTS do registry (VRAM) sem tocar no STS (chatterbox_vc)
        Http::assertSent(fn ($request) => str_contains($request->url(), '/models/unload')
            && $request['engine'] === 'qwen3');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/models/unload')
            && $request['engine'] === 'chatterbox_vc');
    }

    public function test_local_engine_ja_carregado_nao_gera_etapa_de_carga(): void
    {
        Http::fake([
            // Fish Speech fora do ar (precisa vir antes de '*/health')
            '*/v1/health' => Http::response(['status' => 'down'], 503),
            '*/health' => Http::response(['status' => 'ok']),
            '*/healthz' => Http::response(['ok' => true]),
            '*/models/load' => Http::response(['status' => 'loading']),
            '*/models/unload' => Http::response(['status' => 'idle', 'roles' => []]),
            '*/models/status' => Http::response([
                'chatterbox' => ['status' => 'ready', 'roles' => ['tts']],
            ]),
        ]);

        config(['engines.tts.chatterbox' => [
            'label' => 'Chatterbox (local)',
            'kind' => 'local',
            'runtime' => 'ai_runner',
            'provider' => fn () => $this->fake,
        ]]);

        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz local',
            'reference_audio_path' => 'voices/1/reference.wav',
        ]);

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id, 'engine' => 'chatterbox'],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('ready', $generation->status, (string) $generation->error);

        // Motor já residente: sem etapa de carga (e sem eject — nada pronto)
        $steps = $generation->plannedSteps();
        $this->assertSame(['tts'], array_column($steps, 'key'));
    }

    public function test_status_route_returns_payload(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Voz', 'fish_audio_voice_id' => 'ref-1']);

        $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id],
        )->assertOk();

        $generation = ClipGeneration::latest('id')->first();

        $this->actingAs($user)
            ->getJson(route('clips.generateAudio.status', $generation->id))
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('stage', 'tts')
            ->assertJsonPath('strategy', 'tts');

        // Motor de nuvem: plano com uma única etapa (a geração em si)
        $this->assertSame(
            [['key' => 'tts', 'engine' => 'Fish Audio']],
            $this->actingAs($user)
                ->getJson(route('clips.generateAudio.status', $generation->id))
                ->json('steps'),
        );

        // steps=NULL (janela entre o POST e o worker pegar o job, ou job de
        // versão antiga): o status NÃO pode explodir (500) — devolve lista vazia
        $generation->forceFill(['steps' => null])->saveQuietly();
        $this->actingAs($user)
            ->getJson(route('clips.generateAudio.status', $generation->id))
            ->assertOk()
            ->assertJsonPath('steps', []);
    }
}
