<?php

namespace Tests\Feature;

use App\Models\ReferenceVoice;
use App\Models\TtsBook;
use App\Models\TtsBookAudio;
use App\Models\TtsGeneration;
use App\Models\User;
use App\Models\Voice;
use App\Services\AudioProbe;
use App\Services\LocalModelManager;
use App\Services\SettingsRepository;
use App\Services\Sts\StsManager;
use App\Services\Sts\StsProvider;
use App\Services\Tts\TtsManager;
use App\Services\Tts\TtsProvider;
use App\Support\SettingKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class TtsScreenTest extends TestCase
{
    use RefreshDatabase;

    public function test_books_crud_escopado_por_usuario(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('tts.books.store'), ['name' => 'Livro 1'])
            ->assertOk()
            ->assertJsonPath('book.name', 'Livro 1');

        // nome duplicado não cria outro
        $this->actingAs($user)
            ->postJson(route('tts.books.store'), ['name' => 'Livro 1'])
            ->assertOk();
        $this->assertSame(1, TtsBook::where('user_id', $user->id)->count());

        $this->actingAs($user)
            ->getJson(route('tts.books'))
            ->assertOk()
            ->assertJsonCount(1, 'books');

        // livro do outro usuário é inacessível
        $book = TtsBook::where('user_id', $user->id)->first();
        $this->actingAs($other)
            ->getJson(route('tts.books.audios', $book))
            ->assertForbidden();
    }

    public function test_salva_audio_em_livro_e_exclui_com_o_arquivo(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $book = TtsBook::create(['user_id' => $user->id, 'name' => 'Livro 1']);

        $this->actingAs($user)
            ->post(route('tts.books.audios.store', $book), [
                'title' => 'Capítulo 1 — Abertura',
                'audio' => UploadedFile::fake()->createWithContent('tts.mp3', 'MP3-BYTES'),
                'engine' => 'Fish Audio',
                'voice_name' => 'Narrador',
                'reference_name' => 'Voz da Ana',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('audio.title', 'Capítulo 1 — Abertura');

        $audio = TtsBookAudio::query()->where('tts_book_id', $book->id)->first();
        $this->assertNotNull($audio);
        $this->assertStringStartsWith("tts-books/{$book->id}/audio-", (string) $audio->audio_path);
        Storage::disk('public')->assertExists($audio->audio_path);

        // lista os áudios do livro
        $this->actingAs($user)
            ->getJson(route('tts.books.audios', $book))
            ->assertOk()
            ->assertJsonCount(1, 'audios');

        // excluir o áudio remove o arquivo
        $this->actingAs($user)
            ->deleteJson(route('tts.audios.destroy', $audio))
            ->assertOk();
        $this->assertNull($audio->fresh());
        Storage::disk('public')->assertMissing($audio->audio_path);
    }

    public function test_excluir_livro_apaga_audios_e_arquivos(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $book = TtsBook::create(['user_id' => $user->id, 'name' => 'Livro 1']);

        $audio = $book->audios()->create([
            'title' => 'Intro',
            'audio_path' => "tts-books/{$book->id}/audio-x.mp3",
        ]);
        Storage::disk('public')->put($audio->audio_path, 'MP3');

        $this->actingAs($user)
            ->deleteJson(route('tts.books.destroy', $book))
            ->assertOk();

        $this->assertNull($book->fresh());
        $this->assertSame(0, TtsBookAudio::count());
        Storage::disk('public')->assertMissing($audio->audio_path);
    }

    public function test_engines_traz_avatar_das_vozes_e_flag_do_modo_hibrido(): void
    {
        $user = User::factory()->create();
        Voice::create([
            'user_id' => $user->id,
            'name' => 'Narrador',
            'avatar' => 'voices/9/avatar.png',
            'fish_audio_voice_id' => 'fish-1',
        ]);

        $response = $this->actingAs($user)->getJson(route('tts.engines'));
        $response->assertOk();

        $fish = collect($response->json('engines'))->firstWhere('id', 'fish');
        $this->assertNotNull($fish);
        $this->assertSame('Narrador', $fish['voices'][0]['name']);
        $this->assertNotNull($fish['voices'][0]['avatar_url']);
        // sem a estratégia tts_sts o híbrido vem desligado
        $this->assertFalse($response->json('hybrid.enabled'));
    }

    /** TTS fake: devolve o mp3 "puro" e aceita qualquer voz. */
    private function fakeTtsManager(?string $throwing = null): TtsManager
    {
        $provider = new class($throwing) implements TtsProvider
        {
            public function __construct(private ?string $throwing) {}

            public function name(): string
            {
                return 'fake_tts';
            }

            public function styles(): array
            {
                return ['normal' => 'Normal'];
            }

            public function isConfigured(?User $user): bool
            {
                return true;
            }

            public function installed(): bool
            {
                return true;
            }

            public function tts(string $text, Voice $voice, string $style): string
            {
                if ($this->throwing !== null) {
                    throw new \RuntimeException($this->throwing);
                }

                return 'TTS-MP3-RAW';
            }

            public function assertVoice(Voice $voice): void {}

            public function listVoices(?User $user): array
            {
                return [];
            }

            public function withUser(?User $user): static
            {
                return $this;
            }
        };

        return new class($provider) extends TtsManager
        {
            public function __construct(private TtsProvider $provider) {}

            public function engine(?string $name = null): TtsProvider
            {
                return $this->provider;
            }
        };
    }

    /** STS fake: grava um wav PCM válido e devolve o caminho. */
    private function fakeStsManager(): StsManager
    {
        $sampleRate = 8000;
        $dataSize = $sampleRate * 2;
        $wav = 'RIFF'.pack('V', 36 + $dataSize).'WAVEfmt '.pack('V', 16)
            .pack('v', 1).pack('v', 1)
            .pack('V', $sampleRate).pack('V', $sampleRate * 2)
            .pack('v', 2).pack('v', 16)
            .'data'.pack('V', $dataSize).str_repeat("\x00", $dataSize);

        $provider = new class($wav) implements StsProvider
        {
            public string $wavPath = '';

            public function __construct(private string $wav) {}

            public function name(): string
            {
                return 'fake_sts';
            }

            public function isReady(): bool
            {
                return true;
            }

            public function installed(): bool
            {
                return true;
            }

            public function convert(string $audioPath, ?Voice $voice, ?string $referencePath = null, array $params = []): string
            {
                if ($referencePath === null || ! str_ends_with($referencePath, 'ref-ana.mp3')) {
                    throw new \RuntimeException('referência errada: '.(string) $referencePath);
                }
                $this->wavPath = $audioPath.'.wav';
                file_put_contents($this->wavPath, $this->wav);

                return $this->wavPath;
            }
        };

        return new class($provider) extends StsManager
        {
            public function __construct(private StsProvider $provider) {}

            public function defaultEngine(?User $user = null): string
            {
                return 'fake_sts';
            }

            public function has(string $name): bool
            {
                return true;
            }

            public function available(?User $user = null): array
            {
                return [];
            }

            public function engine(?string $name = null, ?User $user = null): StsProvider
            {
                return $this->provider;
            }
        };
    }

    public function test_generate_com_voz_de_referencia_converte_via_sts(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        app(SettingsRepository::class)->set($user, SettingKeys::GENERATION_STRATEGY, 'tts_sts');

        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Narrador',
            'fish_audio_voice_id' => 'fish-1',
        ]);
        $reference = ReferenceVoice::create([
            'user_id' => $user->id,
            'name' => 'Timbre da Ana',
            'audio_path' => 'referencias/ref-ana.mp3',
        ]);
        Storage::disk('public')->put('referencias/ref-ana.mp3', 'REF-AUDIO');

        $this->app->instance(TtsManager::class, $this->fakeTtsManager());
        $this->app->instance(StsManager::class, $this->fakeStsManager());

        // POST cria a geração e despacha o job (fila sync: termina inline)
        $response = $this->actingAs($user)->postJson(route('tts.generate'), [
            'engine' => 'fish',
            'voice_id' => $voice->id,
            'text' => 'Texto de teste',
            'reference_voice_id' => $reference->id,
        ]);
        $response->assertOk();
        $generationId = $response->json('generation');

        $status = $this->actingAs($user)
            ->getJson(route('tts.generations.status', $generationId))
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('reference_name', 'Timbre da Ana');

        $this->assertNotSame('TTS-MP3-RAW', base64_decode((string) $status->json('audio_base64')));

        // etapa STS entrou no plano (motor híbrido com referência escolhida)
        $steps = collect($status->json('steps'))->pluck('key')->all();
        $this->assertSame(['tts', 'sts'], $steps);

        // áudio provisório entregue uma única vez e apagado na entrega
        $this->assertNull(TtsGeneration::find($generationId)?->audio_path);
        $this->assertFileDoesNotExist(storage_path("app/tmp/tts-gen-{$generationId}.mp3"));
        $again = $this->actingAs($user)->getJson(route('tts.generations.status', $generationId));
        $this->assertNull($again->json('audio_base64'));

        // intermediários do storage/app/tmp foram limpos
        $this->assertSame([], glob(storage_path('app/tmp/tts-sts-*')) ?: []);
    }

    public function test_generate_sem_referencia_nao_chama_sts(): void
    {
        $user = User::factory()->create();
        app(SettingsRepository::class)->set($user, SettingKeys::GENERATION_STRATEGY, 'tts_sts');

        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Narrador',
            'fish_audio_voice_id' => 'fish-1',
        ]);

        $this->app->instance(TtsManager::class, $this->fakeTtsManager());
        // StsManager de verdade quebraria (engine inexistente) se fosse chamado

        $response = $this->actingAs($user)->postJson(route('tts.generate'), [
            'engine' => 'fish',
            'voice_id' => $voice->id,
            'text' => 'Texto de teste',
        ]);
        $response->assertOk();

        $status = $this->actingAs($user)
            ->getJson(route('tts.generations.status', $response->json('generation')))
            ->assertOk()
            ->assertJsonPath('status', 'ready');

        $this->assertSame('TTS-MP3-RAW', base64_decode((string) $status->json('audio_base64')));
        $this->assertNull($status->json('reference_name'));
        // sem referência não existe etapa STS no plano
        $this->assertSame(['tts'], collect($status->json('steps'))->pluck('key')->all());

        // steps=NULL (janela entre POST e worker pegar o job): status NÃO pode
        // dar 500 — devolve lista de etapas vazia
        $generation = TtsGeneration::find($response->json('generation'));
        $generation->forceFill(['steps' => null])->saveQuietly();
        $this->actingAs($user)
            ->getJson(route('tts.generations.status', $generation->id))
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('steps', []);
    }

    /**
     * Motor local com outro TTS residente: o plano deve conter EJEÇÃO do
     * motor atual + CARGA do novo antes do TTS — a regra de residência
     * (1 TTS + 1 STS) que evita estourar a VRAM ao trocar de motor.
     */
    public function test_generate_motor_local_ejeta_residente_e_carrega_o_novo(): void
    {
        $user = User::factory()->create();

        // Fish Speech fora do ar: sem isso, um servidor dedicado real na
        // máquina entraria no plano de ejeção e a lista de engines mudaria
        Http::fake([
            '*/v1/health' => Http::response(['status' => 'down'], 503),
            // Drama-3 (8768) pelo mesmo motivo: um servidor audio.cpp real
            // rodando na máquina entraria na ejeção e mudaria o plano
            '*/health' => Http::response(['status' => 'down'], 503),
            // Sidecar OmniVoice (8767) pelo mesmo motivo: um sidecar real com
            // o modelo carregado entraria na ejeção e mudaria o plano
            '*/healthz' => Http::response(['status' => 'down'], 503),
        ]);

        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Narrador',
            'reference_audio_path' => 'voices/ref.wav',
        ]);

        // chatterbox residente no runner; qwen3 (alvo) ainda não carregado
        $this->app->instance(LocalModelManager::class, new class extends LocalModelManager
        {
            /** @var array<int, array{string, string}> */
            public array $unloaded = [];

            /** @var array<int, array{string, string}> */
            public array $loaded = [];

            public function healthy(): bool
            {
                return true;
            }

            public function status(): array
            {
                return [
                    'chatterbox' => ['status' => 'ready', 'roles' => ['tts'], 'error' => null],
                    'qwen3' => ['status' => 'idle', 'roles' => [], 'error' => null],
                ];
            }

            public function load(string $engine, string $role = 'tts', ?int $bootTimeout = null): array
            {
                $this->loaded[] = [$engine, $role];

                return ['engine' => $engine, 'role' => $role];
            }

            public function unload(string $engine, string $role): array
            {
                $this->unloaded[] = [$engine, $role];

                return ['status' => 'idle', 'roles' => []];
            }

            public function waitReady(string $engine, int $timeout = 600): bool
            {
                return true;
            }
        });

        $this->app->instance(TtsManager::class, $this->fakeTtsManager());

        $response = $this->actingAs($user)->postJson(route('tts.generate'), [
            'engine' => 'qwen3',
            'voice_id' => $voice->id,
            'text' => 'Texto de teste',
        ]);
        $response->assertOk();

        $status = $this->actingAs($user)
            ->getJson(route('tts.generations.status', $response->json('generation')))
            ->assertOk()
            ->assertJsonPath('status', 'ready');

        // plano: ejeta o residente, carrega o alvo, gera
        $steps = $status->json('steps');
        $this->assertSame('eject', $steps[0]['key']);
        $this->assertSame(['Chatterbox Multilingual V3'], $steps[0]['engines']);
        $this->assertSame('load', $steps[1]['key']);
        $this->assertSame('Qwen3-TTS', $steps[1]['engine']);
        $this->assertSame('tts', $steps[2]['key']);

        /** @var LocalModelManager $local */
        $local = app(LocalModelManager::class);
        $this->assertContains(['chatterbox', 'tts'], $local->unloaded);
        $this->assertContains(['qwen3', 'tts'], $local->loaded);

        $this->assertSame('TTS-MP3-RAW', base64_decode((string) $status->json('audio_base64')));
    }

    public function test_generate_com_falha_registra_erro_no_status(): void
    {
        $user = User::factory()->create();

        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Narrador',
            'fish_audio_voice_id' => 'fish-1',
        ]);

        $this->app->instance(TtsManager::class, $this->fakeTtsManager(throwing: 'boom na geração'));

        $response = $this->actingAs($user)->postJson(route('tts.generate'), [
            'engine' => 'fish',
            'voice_id' => $voice->id,
            'text' => 'Texto de teste',
        ]);
        $response->assertOk();

        $this->actingAs($user)
            ->getJson(route('tts.generations.status', $response->json('generation')))
            ->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error', 'boom na geração');
    }

    public function test_status_de_geracao_escopado_por_usuario(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $voice = Voice::create([
            'user_id' => $user->id,
            'name' => 'Narrador',
            'fish_audio_voice_id' => 'fish-1',
        ]);
        $this->app->instance(TtsManager::class, $this->fakeTtsManager());

        $response = $this->actingAs($user)->postJson(route('tts.generate'), [
            'engine' => 'fish',
            'voice_id' => $voice->id,
            'text' => 'Texto de teste',
        ]);
        $generationId = $response->json('generation');

        $this->actingAs($other)
            ->getJson(route('tts.generations.status', $generationId))
            ->assertStatus(404);
    }

    /** Dois mp3s reais (ffmpeg sine) para o teste de export do livro. */
    private function makeMp3(string $path, float $seconds): void
    {
        $process = new Process([
            'ffmpeg', '-y', '-f', 'lavfi', '-t', (string) $seconds,
            '-i', 'sine=frequency=440:sample_rate=44100',
            '-codec:a', 'libmp3lame', '-b:a', '64k', $path,
        ]);
        $process->setTimeout(60);
        $process->run();
    }

    public function test_reordena_audios_do_livro_e_persiste_posicao(): void
    {
        $user = User::factory()->create();
        $book = TtsBook::create(['user_id' => $user->id, 'name' => 'Livro 1']);
        $first = $book->audios()->create(['title' => 'Um', 'audio_path' => 'tts-books/1/a.mp3', 'position' => 1]);
        $second = $book->audios()->create(['title' => 'Dois', 'audio_path' => 'tts-books/1/b.mp3', 'position' => 2]);
        $third = $book->audios()->create(['title' => 'Três', 'audio_path' => 'tts-books/1/c.mp3', 'position' => 3]);

        $this->actingAs($user)
            ->postJson(route('tts.books.audios.reorder', $book), [
                'ids' => [$third->id, $first->id, $second->id],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        // áudio de outro livro é rejeitado
        $other = TtsBook::create(['user_id' => $user->id, 'name' => 'Livro 2']);
        $foreign = $other->audios()->create(['title' => 'X', 'audio_path' => 'tts-books/2/x.mp3', 'position' => 1]);
        $this->actingAs($user)
            ->postJson(route('tts.books.audios.reorder', $book), ['ids' => [$foreign->id]])
            ->assertStatus(422);

        // listagem devolve na ordem salva
        $ordered = $this->actingAs($user)
            ->getJson(route('tts.books.audios', $book))
            ->assertOk()
            ->json('audios');
        $this->assertSame(['Três', 'Um', 'Dois'], array_column($ordered, 'title'));
    }

    public function test_export_do_livro_junta_audios_com_silencio(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        // codec padrão do sistema: FLAC 48 kHz
        $book = TtsBook::create(['user_id' => $user->id, 'name' => 'Livro Um']);
        foreach ([2.0, 3.0] as $index => $seconds) {
            $path = "tts-books/{$book->id}/audio-{$index}.mp3";
            Storage::disk('public')->makeDirectory("tts-books/{$book->id}");
            $this->makeMp3(Storage::disk('public')->path($path), $seconds);
            $book->audios()->create([
                'title' => "Parte {$index}",
                'audio_path' => $path,
                'position' => $index + 1,
            ]);
        }

        $response = $this->actingAs($user)->get(route('tts.books.export', $book));
        $response->assertOk();

        // flac (padrão de áudio das Configurações → Multimídia) com nome do livro
        $response->assertDownload('livro-um.flac');

        // 2 s + 1 s de silêncio + 3 s ≈ 6 s
        $duration = app(AudioProbe::class)->duration($response->getFile()->getPathname());
        $this->assertGreaterThan(5.5, $duration);
        $this->assertLessThan(6.5, $duration);
        $this->apagarTempDoExport($response);

        // livro vazio → 422
        $empty = TtsBook::create(['user_id' => $user->id, 'name' => 'Vazio']);
        $this->actingAs($user)
            ->getJson(route('tts.books.export', $empty))
            ->assertStatus(422);
    }

    /**
     * Regressão: a montagem chamava o ffmpeg pelo nome simples, que só
     * resolve no PATH do usuário (CLI). Pela web (Apache como serviço do
     * Windows) o PATH é o do sistema, sem a pasta do ffmpeg, e o export
     * falhava com "'ffmpeg' não é reconhecido como um comando".
     */
    public function test_export_do_livro_usa_o_ffmpeg_da_config_sem_ele_no_path(): void
    {
        // Só reproduz o cenário com caminho absoluto na config (FISHDUB_FFMPEG)
        $ffmpeg = (string) config('fishdub.ffmpeg', 'ffmpeg');
        if (! is_file($ffmpeg)) {
            $this->markTestSkipped('FISHDUB_FFMPEG sem caminho absoluto para o binário.');
        }

        Storage::fake('public');
        $user = User::factory()->create();

        $book = TtsBook::create(['user_id' => $user->id, 'name' => 'Livro Sem Path']);
        $audioPath = "tts-books/{$book->id}/audio-0.mp3";
        Storage::disk('public')->makeDirectory("tts-books/{$book->id}");
        $this->makeMp3(Storage::disk('public')->path($audioPath), 1.0);
        $book->audios()->create(['title' => 'Parte 0', 'audio_path' => $audioPath, 'position' => 1]);

        $this->semFfmpegNoPath(function () use ($user, $book): void {
            $response = $this->actingAs($user)->get(route('tts.books.export', $book));
            $response->assertOk()->assertDownload('livro-sem-path.flac');
            $this->apagarTempDoExport($response);
        });
    }

    /**
     * Em teste o download não chega a ser enviado, então o
     * deleteFileAfterSend do controller não roda — sem isto cada execução
     * da suíte deixa um book.flac para trás em storage/app/tmp.
     */
    private function apagarTempDoExport($response): void
    {
        $file = $response->getFile()->getPathname();
        @unlink($file);
        @rmdir(dirname($file));
    }

    /**
     * Roda o callback com um PATH sem pasta útil no processo (como o do
     * Apache rodando como serviço do Windows) e restaura o original ao fim.
     */
    private function semFfmpegNoPath(callable $callback): void
    {
        $windows = DIRECTORY_SEPARATOR === '\\';
        $name = $windows ? 'Path' : 'PATH';
        $previous = getenv($name);
        // pasta inexistente: nenhum binário resolve pelo nome
        $semFfmpeg = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fishdub-sem-ffmpeg-no-path';

        try {
            // o filho herda getenv() (+ $_ENV, quando o php.ini o popula): troca nos dois
            putenv("{$name}={$semFfmpeg}");
            self::trocarPath($_ENV, $semFfmpeg, $windows);

            $callback();
        } finally {
            $previous === false ? putenv($name) : putenv("{$name}={$previous}");
            self::trocarPath($_ENV, (string) $previous, $windows);
        }
    }

    /** Substitui o valor do PATH (chave de qualquer caixa no Windows) num array de variáveis. */
    private static function trocarPath(array &$variables, string $value, bool $windows): void
    {
        foreach ($variables as $key => $unused) {
            $isPath = $windows ? strcasecmp((string) $key, 'PATH') === 0 : $key === 'PATH';
            if ($isPath) {
                $variables[$key] = $value;
            }
        }
    }
}
