<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ClipGeneration;
use App\Models\Project;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\User;
use App\Models\Voice;
use App\Services\LocalModelManager;
use App\Services\SettingsRepository;
use App\Services\Sts\SeedVcSts;
use App\Services\Sts\StsManager;
use App\Services\Tts\ChatterboxProvider;
use App\Services\Tts\Exceptions\VoiceNotBoundException;
use App\Services\Tts\FishSpeechV1LocalProvider;
use App\Services\Tts\OmnivoiceProvider;
use App\Services\Tts\TtsManager;
use App\Support\SettingKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Motores locais adicionais: Fish Speech V1/V2 (TTS, servidor dedicado) e
 * Seed-VC V2 (STS, sidecar próprio com contrato do ai-runner).
 */
class LocalEnginesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // engines/ em diretório temporário: os testes não dependem do que
        // está (ou não) instalado na máquina que roda a suíte
        config(['fishdub.engines_base' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'fishdub-engines-test-'.uniqid()]);
    }

    /** WAV mono 16-bit válido. */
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

    public function test_chatterbox_envia_idioma_portugues(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz local',
            'reference_audio_path' => 'voices/3/reference.wav',
        ]);
        Storage::disk('public')->put('voices/3/reference.wav', $this->wavBytes(12));

        Http::fake(['*/tts' => function ($request) {
            file_put_contents($request['out_path'], $this->wavBytes(2));

            return Http::response(['out_path' => $request['out_path'], 'sample_rate' => 24000, 'duration' => 2.0]);
        }]);

        $audio = (new ChatterboxProvider)->withUser($user)->tts('Olá mundo', $voice, 'normal');
        $this->assertNotSame('', $audio);

        // Multilingual V3: idioma da síntese vai no payload (default pt)
        Http::assertSent(fn ($request) => str_contains($request->url(), '/tts')
            && $request['language'] === 'pt');
    }

    public function test_registry_declara_engines_locais_adicionais(): void
    {
        $this->assertSame('local', config('engines.tts.fish_speech_v1.kind'));
        $this->assertNull(config('engines.tts.fish_speech_v1.runtime'));
        $this->assertSame('local', config('engines.tts.fish_speech_v2.kind'));
        $this->assertNull(config('engines.tts.fish_speech_v2.runtime'));
        $this->assertSame('local', config('engines.sts.seed_vc.kind'));
        $this->assertSame('seedvc', config('engines.sts.seed_vc.runtime'));
        $this->assertSame('ai_runner', config('engines.sts.chatterbox_vc.runtime'));
        $this->assertSame('local', config('engines.tts.omnivoice.kind'));
        $this->assertSame('omnivoice', config('engines.tts.omnivoice.runtime'));
        $this->assertSame(OmnivoiceProvider::class, config('engines.tts.omnivoice.provider'));

        // Labels sem o sufixo "(local)": a UI acrescenta por kind — não duplicar
        foreach (['chatterbox', 'fish_speech_v1', 'fish_speech_v2'] as $id) {
            $this->assertStringNotContainsString('local', (string) config("engines.tts.{$id}.label"));
        }
        foreach (['chatterbox_vc', 'seed_vc'] as $id) {
            $this->assertStringNotContainsString('local', (string) config("engines.sts.{$id}.label"));
        }
        $this->assertSame('Chatterbox Multilingual V3', config('engines.tts.chatterbox.label'));
        $this->assertSame('Chatterbox VC', config('engines.sts.chatterbox_vc.label'));
    }

    public function test_tts_manager_available_includes_fish_speech_v1_e_oculta_v2(): void
    {
        Http::fake();

        $user = User::factory()->create();
        $ids = collect(app(TtsManager::class)->available($user))->pluck('id');

        $this->assertContains('fish_speech_v1', $ids);

        // fish_speech_v2 (S2-Pro): pendente de desenvolvimento — enabled=false
        // o tira dos selects e da página de Configurações
        $this->assertNotContains('fish_speech_v2', $ids);

        // `configured` local é filesystem (installed), nunca health-check:
        // sem engines/ instaladas → não configurada, e nenhuma requisição sai
        $v1 = collect(app(TtsManager::class)->available($user))->firstWhere('id', 'fish_speech_v1');
        $this->assertFalse($v1['configured']);
        Http::assertNothingSent();
    }

    /**
     * Endpoint do select "Motor em que a voz será gerada" (modal Clonar Voz,
     * tela TTS e filtro da página Vozes): engines desabilitadas não aparecem.
     */
    public function test_tts_engines_endpoint_oculta_engine_desabilitada(): void
    {
        Http::fake([
            '*8086/v1/health' => Http::response(null, 500),
            '*8087/v1/health' => Http::response(null, 500),
        ]);

        $user = User::factory()->create();

        $ids = collect($this->actingAs($user)
            ->getJson(route('tts.engines'))
            ->assertOk()
            ->json('engines'))
            ->pluck('id');

        $this->assertContains('fish', $ids);
        $this->assertContains('fish_speech_v1', $ids);
        $this->assertNotContains('fish_speech_v2', $ids);
    }

    public function test_sts_available_tambem_nao_faz_rede(): void
    {
        Http::fake();

        $engines = app(StsManager::class)->available(User::factory()->create());

        $this->assertSame(['chatterbox_vc', 'seed_vc'], array_column($engines, 'id'));
        $this->assertTrue($engines[0]['configured']); // ai-runner acompanha o app
        $this->assertFalse($engines[1]['configured']); // engines/seed-vc ausente
        Http::assertNothingSent();
    }

    public function test_manager_recupera_depois_do_inicio_automatico(): void
    {
        $attempt = 0;
        Http::fake(['*/tts' => function ($request) use (&$attempt) {
            // primeira tentativa: serviço fora do ar; depois do retry ele sobe
            if (++$attempt === 1) {
                throw new ConnectionException('Connection refused');
            }
            file_put_contents($request['out_path'], $this->wavBytes(2));

            return Http::response(['out_path' => $request['out_path'], 'sample_rate' => 24000, 'duration' => 2.0]);
        }]);

        $out = storage_path('app/tmp/autostart-test-'.uniqid().'.wav');
        @mkdir(dirname($out), 0777, true);

        $result = app(LocalModelManager::class)->tts([
            'text' => 'Olá',
            'reference_path' => 'x.wav',
            'out_path' => $out,
        ]);

        $this->assertSame(24000, $result['sample_rate']);
        $this->assertFileExists($out);

        @unlink($out);
    }

    public function test_fish_speech_tts_envia_referencia_e_texto_do_clipe(): void
    {
        config(['fishdub.fishspeech.v1.url' => 'http://127.0.0.1:8086']);

        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz local',
            'reference_audio_path' => 'voices/9/reference.mp3',
            'example_text' => 'Texto transcrito da referência',
        ]);
        Storage::disk('public')->put('voices/9/reference.mp3', 'REF-BYTES');

        Http::fake(['*8086/v1/tts' => Http::response('FISHSPEECH-MP3', 200)]);

        $audio = (new FishSpeechV1LocalProvider)->withUser($user)->tts('Olá mundo', $voice, 'dramatico');

        $this->assertSame('FISHSPEECH-MP3', $audio);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '8086/v1/tts')) {
                return false;
            }

            return $request['text'] === 'Olá mundo'
                && $request['format'] === 'mp3'
                && $request['references'][0]['text'] === 'Texto transcrito da referência'
                && str_contains((string) $request['references'][0]['audio'], base64_encode('REF-BYTES'))
                && $request['top_p'] === 0.9; // preset dramático
        });
    }

    public function test_fish_speech_exige_referencia_e_texto_do_clipe(): void
    {
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Sem texto',
            'reference_audio_path' => 'voices/9/reference.mp3',
        ]);

        $this->expectException(VoiceNotBoundException::class);
        (new FishSpeechV1LocalProvider)->assertVoice($voice);
    }

    public function test_seed_vc_converte_no_sidecar_dedicado(): void
    {
        config(['fishdub.seedvc_url' => 'http://127.0.0.1:8766']);

        Storage::fake('public');
        $user = User::factory()->create();
        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz canônica',
            'reference_audio_path' => 'voices/7/reference.mp3',
        ]);
        Storage::disk('public')->put('voices/7/reference.mp3', 'REF');

        Storage::disk('public')->put('projects/1/chapters/1/audio/source.mp3', 'SRC');
        $source = Storage::disk('public')->path('projects/1/chapters/1/audio/source.mp3');

        Http::fake(['*8766/sts' => function ($request) {
            file_put_contents($request['out_path'], $this->wavBytes(2));

            return Http::response(['out_path' => $request['out_path'], 'sample_rate' => 22050, 'duration' => 2.0]);
        }]);

        $wav = (new SeedVcSts)->convert($source, $voice);

        $this->assertFileExists($wav);

        Http::assertSent(fn ($request) => str_contains($request->url(), '8766/sts')
            && $request['diffusion_steps'] === 25
            && $request['reference_path'] === Storage::disk('public')->path('voices/7/reference.mp3'));

        @unlink($wav);
        @rmdir(dirname($wav));
    }

    public function test_sts_manager_respeita_default_do_usuario(): void
    {
        $user = User::factory()->create();

        $this->assertSame('chatterbox_vc', app(StsManager::class)->defaultEngine($user));

        app(SettingsRepository::class)->set($user, SettingKeys::DEFAULT_STS_ENGINE, 'seed_vc');

        $this->assertSame('seed_vc', app(StsManager::class)->defaultEngine($user));
        $this->assertInstanceOf(SeedVcSts::class, app(StsManager::class)->engine(null, $user));
    }

    public function test_estrategia_tts_sts_usa_seed_vc_do_usuario(): void
    {
        config(['fishdub.seedvc_url' => 'http://127.0.0.1:8766']);

        Storage::fake('public');

        // TTS por Fish Speech V1 (servidor dedicado, sem estágio no ai-runner)
        Http::fake([
            '*8086/v1/health' => Http::response(['status' => 'ok']),
            '*8086/v1/tts' => Http::response('FISHSPEECH-MP3', 200),
            '*8766/models/load' => Http::response(['status' => 'loading']),
            '*8766/models/status' => Http::response([
                'seed_vc' => ['status' => 'ready', 'roles' => ['sts'], 'error' => null],
            ]),
            '*8766/sts' => function ($request) {
                file_put_contents($request['out_path'], $this->wavBytes(2));

                return Http::response(['out_path' => $request['out_path'], 'sample_rate' => 22050, 'duration' => 2.0]);
            },
        ]);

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

        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Voz local',
            'reference_audio_path' => 'voices/5/reference.mp3',
            'example_text' => 'Texto da referência',
        ]);
        Storage::disk('public')->put('voices/5/reference.mp3', 'REF');

        app(SettingsRepository::class)->set($user, SettingKeys::GENERATION_STRATEGY, 'tts_sts');
        app(SettingsRepository::class)->set($user, SettingKeys::DEFAULT_STS_ENGINE, 'seed_vc');

        $response = $this->actingAs($user)->postJson(
            route('clips.generateAudio', [$project, $chapter, $subtitleTrack, $clip]),
            [
                'text' => 'Olá mundo',
                'voice_id' => $voice->id,
                'target_track_id' => $audioTrack->id,
                'engine' => 'fish_speech_v1',
            ],
        );

        $generation = ClipGeneration::find($response->json('generation'));
        $this->assertSame('ready', $generation->status, (string) $generation->error);
        $this->assertNull($generation->warning);

        // TTS saiu do servidor Fish Speech; STS foi para o sidecar seed_vc
        Http::assertSent(fn ($request) => str_contains($request->url(), '8086/v1/tts'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '8766/sts'));

        // fish_speech não é carregado nem processado pelo ai-runner (o
        // contato permitido é a limpeza de VRAM: /health + /models/unload)
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1:8765/models/load')
            || str_contains($request->url(), '127.0.0.1:8765/tts')
            || str_contains($request->url(), '127.0.0.1:8765/sts'));

        // O clip final tem o áudio convertido (estratégia TTS+STS no nome)
        $this->assertStringContainsString('TTS+STS', (string) $audioTrack->clips()->first()->media_path);
    }

    public function test_models_status_agrega_servidores_locais(): void
    {
        Http::fake([
            '*/models/status' => Http::response([
                'chatterbox' => ['status' => 'ready', 'roles' => ['tts'], 'error' => null],
            ]),
            '*8086/v1/health' => Http::response(['status' => 'ok']),
            '*8087/v1/health' => Http::response(null, 500),
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson(route('models.status'))
            ->assertOk()
            ->assertJsonPath('chatterbox.status', 'ready')
            ->assertJsonPath('fish_speech_v1.status', 'ready')
            // fish_speech_v2: engine desabilitada (enabled=false) e sem
            // processo saudável — nem deve aparecer no status
            ->assertJsonMissingPath('fish_speech_v2');
    }

    public function test_models_status_com_servicos_fora_do_ar_nao_manda_comandos_ao_usuario(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson(route('models.status'));

        $response->assertOk()
            // ai-runner inativo (instalado): status passivo 'down' — consultar
            // a tela NÃO pode subir o serviço; nada de comando artisan
            ->assertJsonPath('chatterbox.status', 'down')
            ->assertJsonPath('chatterbox_vc.status', 'down')
            ->assertJsonPath('chatterbox.message', fn (string $message) => str_contains($message, 'ai-runner'))
            // Fish Speech/Seed-VC não instalados: aponta a instalação
            ->assertJsonPath('fish_speech_v1.status', 'error')
            ->assertJsonPath('seed_vc.status', 'error');

        $this->assertStringNotContainsString('fish:fishspeech', (string) $response->getContent());
        $this->assertStringNotContainsString('fish:seedvc', (string) $response->getContent());
    }

    public function test_settings_defaults_aceita_sts_engine(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patch(route('settings.engines.defaults'), ['default_sts_engine' => 'seed_vc'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('seed_vc', app(SettingsRepository::class)->get($user, SettingKeys::DEFAULT_STS_ENGINE));

        // engine desconhecida é rejeitada
        $this->actingAs($user)
            ->patch(route('settings.engines.defaults'), ['default_sts_engine' => 'inexistente'])
            ->assertSessionHasErrors('default_sts_engine');
    }
}
