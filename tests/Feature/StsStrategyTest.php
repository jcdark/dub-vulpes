<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ClipGeneration;
use App\Models\Project;
use App\Models\ReferenceVoice;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\TrackClipHistory;
use App\Models\User;
use App\Models\Voice;
use App\Services\SettingsRepository;
use App\Support\SettingKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Estratégia mista TTS+STS (T5) e conversão manual de timbre por clip.
 */
class StsStrategyTest extends TestCase
{
    use RefreshDatabase;

    /** WAV mono 16-bit válido (convertido para mp3 pelo job com ffmpeg real). */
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

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        // Provider TTS fake (cloud) para o lado TTS da estratégia
        $this->fake = new FakeEngineProvider;
        config(['engines.tts.fish' => [
            'label' => 'Fish Audio',
            'kind' => 'cloud',
            'provider' => fn () => $this->fake,
        ]]);
    }

    protected FakeEngineProvider $fake;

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

    /**
     * Stubs dos endpoints de residência/carga do runner (/healthz,
     * /models/load|unload|status). Com fake por padrão, chamada fora do
     * padrão escapa para a rede real — sem estes stubs o teste passa a
     * depender do runner 8765/8766 estar no ar (e "passa" pelo load falhando
     * na conexão, não pelo caminho que quer exercitar).
     *
     * @param  array<string, mixed>  $extra  padrões extras (ex.: o de /sts)
     */
    protected function fakeRunner(array $extra = []): void
    {
        $ready = ['status' => 'ready', 'roles' => ['sts'], 'error' => null];

        Http::fake(array_merge([
            '*/healthz' => Http::response(['ok' => true]),
            '*/models/load' => Http::response(['status' => 'ready']),
            '*/models/unload' => Http::response(['status' => 'idle', 'roles' => []]),
            '*/models/status' => Http::response([
                'chatterbox' => $ready,
                'chatterbox_vc' => $ready,
                'seed_vc' => $ready,
            ]),
        ], $extra));
    }

    /** Fake do runner: /sts escreve um wav real no out_path do request. */
    protected function fakeStsSuccess(): void
    {
        $this->fakeRunner(['*/sts' => function ($request) {
            file_put_contents($request['out_path'], $this->wavBytes(2));

            return Http::response(['out_path' => $request['out_path'], 'sample_rate' => 8000, 'duration' => 2.0]);
        }]);
    }

    public function test_tts_sts_strategy_converts_and_archives_pure_tts(): void
    {
        $this->fakeStsSuccess();

        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz canônica',
            'fish_audio_voice_id' => 'ref-1',
            'reference_audio_path' => 'voices/1/reference.wav',
        ]);
        Storage::disk('public')->put('voices/1/reference.wav', $this->wavBytes(12));

        app(SettingsRepository::class)->set($user, SettingKeys::GENERATION_STRATEGY, 'tts_sts');

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá mundo', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('ready', $generation->status, (string) $generation->error);
        $this->assertNull($generation->warning);
        // Estágio final da híbrida: passou pelo TTS e chegou ao STS
        $this->assertSame('sts', $generation->stage);

        $this->actingAs($user)
            ->getJson(route('clips.generateAudio.status', $generation->id))
            ->assertOk()
            ->assertJsonPath('stage', 'sts')
            ->assertJsonPath('strategy', 'tts_sts');

        $audioClip = $audioTrack->clips()->first();
        // Nome do arquivo: "{motor}_{voz}_{TTS+STS}_{hash}.mp3"
        $this->assertStringContainsString('TTS+STS', (string) $audioClip->media_path);
        $this->assertTrue(Storage::disk('public')->exists($audioClip->media_path));

        // O áudio TTS puro foi arquivado no histórico antes da conversão
        $this->assertSame(1, TrackClipHistory::where('track_clip_id', $audioClip->id)->count());
        $this->assertStringContainsString('_TTS_', (string) TrackClipHistory::where('track_clip_id', $audioClip->id)->first()->media_path);
    }

    public function test_tts_sts_usa_voz_de_referencia_da_track(): void
    {
        $this->fakeStsSuccess();

        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();

        // Voz cloud-only (SEM clipe canônico): a referência vem da track
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Cloud only',
            'fish_audio_voice_id' => 'ref-1',
        ]);

        Storage::disk('public')->put('referencias/ref-track.wav', $this->wavBytes(8));
        $reference = ReferenceVoice::create([
            'user_id' => $user->id,
            'name' => 'Referência da track',
            'audio_path' => 'referencias/ref-track.wav',
        ]);
        $audioTrack->update(['reference_voice_id' => $reference->id]);

        app(SettingsRepository::class)->set($user, SettingKeys::GENERATION_STRATEGY, 'tts_sts');

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá mundo', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('ready', $generation->status, (string) $generation->error);
        // a referência da track evita o aviso "sem referência"
        $this->assertNull($generation->warning);

        $this->assertStringContainsString('TTS+STS', (string) $audioTrack->clips()->first()->media_path);

        // o STS converteu com o áudio de referências/ da track (e não o da voz)
        Http::assertSent(fn ($request) => str_contains($request->url(), '/sts')
            && str_contains((string) $request['reference_path'], 'referencias'));
    }

    public function test_tts_sts_without_reference_warns_and_keeps_tts_only(): void
    {
        $this->fakeRunner(['*/sts' => Http::response(['detail' => 'não deveria chamar'], 500)]);

        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Cloud only', 'fish_audio_voice_id' => 'ref-1']);

        app(SettingsRepository::class)->set($user, SettingKeys::GENERATION_STRATEGY, 'tts_sts');

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('ready', $generation->status);
        $this->assertSame('sts_indisponivel_sem_referencia', $generation->warning);
        $this->assertStringNotContainsString('-sts', (string) $audioTrack->clips()->first()->media_path);
    }

    public function test_sts_failure_falls_back_to_tts_with_warning(): void
    {
        $this->fakeRunner(['*/sts' => Http::response(['detail' => 'CUDA OOM'], 500)]);

        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz canônica',
            'fish_audio_voice_id' => 'ref-1',
            'reference_audio_path' => 'voices/1/reference.wav',
        ]);
        Storage::disk('public')->put('voices/1/reference.wav', $this->wavBytes(12));

        app(SettingsRepository::class)->set($user, SettingKeys::GENERATION_STRATEGY, 'tts_sts');

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            ['text' => 'Olá', 'voice_id' => $voice->id, 'target_track_id' => $audioTrack->id],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('ready', $generation->status);
        $this->assertStringStartsWith('sts_fallback', (string) $generation->warning);

        // O clip fica com o áudio TTS (sem conversão)
        $this->assertStringNotContainsString('-sts', (string) $audioTrack->clips()->first()->media_path);
    }

    public function test_convert_voice_replaces_audio_and_applies_voice(): void
    {
        $this->fakeStsSuccess();

        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Nova voz',
            'reference_audio_path' => 'voices/2/reference.wav',
        ]);
        Storage::disk('public')->put('voices/2/reference.wav', $this->wavBytes(12));

        $audioClip = $audioTrack->clips()->create([
            'start_time' => 1.0,
            'end_time' => 2.5,
            'content' => 'original',
            'media_path' => 'projects/1/chapters/1/audio/original.mp3',
            'is_generated' => true,
        ]);
        Storage::disk('public')->put('projects/1/chapters/1/audio/original.mp3', 'BYTES');

        $response = $this->actingAs($user)->postJson(
            route('clips.convertVoice', [$project, $chapter, $audioTrack, $audioClip]),
            ['voice_id' => $voice->id],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('ready', $generation->status, (string) $generation->error);
        $this->assertSame('sts_only', $generation->strategy);

        $audioClip->refresh();
        $this->assertNotSame('projects/1/chapters/1/audio/original.mp3', $audioClip->media_path);
        $this->assertSame($voice->id, $audioClip->voice_id);
        $this->assertSame(1.0, (float) $audioClip->start_time);
        $this->assertSame(1, TrackClipHistory::where('track_clip_id', $audioClip->id)->count());
    }

    public function test_convert_voice_usa_voz_de_referencia_da_track_sem_escolher_voz(): void
    {
        $this->fakeStsSuccess();

        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();

        Storage::disk('public')->put('referencias/ref-track.wav', $this->wavBytes(8));
        $reference = ReferenceVoice::create([
            'user_id' => $user->id,
            'name' => 'Referência da track',
            'audio_path' => 'referencias/ref-track.wav',
        ]);
        $audioTrack->update(['reference_voice_id' => $reference->id]);

        $audioClip = $audioTrack->clips()->create([
            'start_time' => 1.0,
            'end_time' => 2.5,
            'content' => 'original',
            'media_path' => 'projects/1/chapters/1/audio/original.mp3',
            'is_generated' => true,
        ]);
        Storage::disk('public')->put('projects/1/chapters/1/audio/original.mp3', 'BYTES');

        $response = $this->actingAs($user)->postJson(
            route('clips.convertVoice', [$project, $chapter, $audioTrack, $audioClip]),
            [],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('ready', $generation->status, (string) $generation->error);
        $this->assertNull($generation->voice_id);

        // o STS converteu com o áudio de referências/ da track
        Http::assertSent(fn ($request) => str_contains($request->url(), '/sts')
            && str_contains((string) $request['reference_path'], 'referencias'));

        $audioClip->refresh();
        $this->assertNotSame('projects/1/chapters/1/audio/original.mp3', $audioClip->media_path);
        $this->assertNull($audioClip->voice_id);
    }

    public function test_convert_voice_requires_reference(): void
    {
        [$user, $project, $chapter, $subtitleTrack, $audioTrack, $clip] = $this->seedChapter();
        $voice = Voice::create(['user_id' => $user->id, 'name' => 'Sem referência']);

        $audioClip = $audioTrack->clips()->create([
            'start_time' => 1.0,
            'end_time' => 2.5,
            'content' => 'x',
            'media_path' => 'projects/1/x.mp3',
        ]);

        $this->actingAs($user)
            ->postJson(route('clips.convertVoice', [$project, $chapter, $audioTrack, $audioClip]), ['voice_id' => $voice->id])
            ->assertStatus(422);
    }
}
