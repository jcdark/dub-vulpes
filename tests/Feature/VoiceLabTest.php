<?php

namespace Tests\Feature;

use App\Models\ReferenceVoice;
use App\Models\User;
use App\Models\Voice;
use App\Services\AudioProbe;
use App\Services\Sts\ChatterboxVcSts;
use App\Services\VoiceSimilarity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Voice Lab ("Modificação de Voz"): tela efêmera de conversão de timbre —
 * nada pode ser salvo em banco; o áudio gerado é entregue UMA vez no
 * polling e o arquivo some. Testa o fluxo completo com STS fake escrevendo
 * um wav REAL (o ffmpeg/loudnorm roda de verdade, como no app).
 */
class VoiceLabTest extends TestCase
{
    use RefreshDatabase;

    /** WAV real (16 kHz mono s16, ~1,5 s de onda quadrada) — ffmpeg processa de verdade. */
    private function wavBytes(): string
    {
        $period = pack('v', 2000).(str_repeat(pack('v', -2000), 16).str_repeat(pack('v', 2000), 16));
        $data = str_repeat($period, 750); // 32 × 750 = 24 000 amostras = 1,5 s @16 kHz

        return 'RIFF'
            .pack('V', 36 + strlen($data))
            .'WAVEfmt '
            .pack('V', 16)
            .pack('v', 1) // PCM
            .pack('v', 1) // mono
            .pack('V', 16000)
            .pack('V', 32000)
            .pack('v', 2)
            .pack('v', 16)
            .'data'
            .pack('V', strlen($data))
            .$data;
    }

    /** Duração fixa para os probes (o áudio fake não tem duração real). */
    private function fakeProbe(float $duration = 30.0): void
    {
        $this->app->instance(AudioProbe::class, new class($duration) extends AudioProbe {
            public function __construct(private float $duration) {}

            public function duration(string $absolutePath): float
            {
                return $this->duration;
            }
        });
    }

    /** STS fake: "converte" gravando um wav real em tmp (o resto do fluxo é real). */
    private function fakeSts(string $wavBytes): void
    {
        $this->app->instance(ChatterboxVcSts::class, new class($wavBytes) extends ChatterboxVcSts {
            public function __construct(private string $wavBytes) {}

            public function convert(string $audioPath, ?Voice $voice, ?string $referencePath = null, array $params = []): string
            {
                $dir = storage_path('app/tmp/sts-test-'.uniqid('', true));
                @mkdir($dir, 0777, true);
                $wav = $dir.DIRECTORY_SEPARATOR.'converted.wav';
                file_put_contents($wav, $this->wavBytes);

                return $wav;
            }
        });
    }

    private function fakeSimilarity(float $value): void
    {
        $this->app->instance(VoiceSimilarity::class, new class($value) extends VoiceSimilarity {
            public function __construct(private float $value) {}

            public function compare(string $audioA, string $audioB): ?float
            {
                return $this->value;
            }
        });
    }

    /** Snapshot dos dirs do lab no tmp REAL para apagar só os criados no teste. */
    private function snapshotVoiceLabDirs(): array
    {
        return glob(storage_path('app/tmp'.DIRECTORY_SEPARATOR.'voice-lab-*')) ?: [];
    }

    private function cleanupVoiceLabDirs(array $before): void
    {
        foreach (glob(storage_path('app/tmp'.DIRECTORY_SEPARATOR.'voice-lab-*')) ?: [] as $dir) {
            if (! in_array($dir, $before, true)) {
                $this->deleteDirectory($dir);
            }
        }
    }

    private function deleteDirectory(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    public function test_index_entrega_engines_e_referencias_do_usuario(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Referência A', 'audio_path' => 'referencias/ref-a.wav']);
        ReferenceVoice::create(['user_id' => $other->id, 'name' => 'Do outro usuário', 'audio_path' => 'referencias/ref-b.wav']);

        $this->actingAs($user)
            ->get(route('voiceLab.index'))
            ->assertOk()
            ->assertInertia(
                fn (Assert $page) => $page
                    ->component('VoiceLab/Index')
                    ->has('stsEngines')
                    ->has('referenceVoices', 1)
                    ->has('localEngines')
                    ->where('defaultStsEngine', 'chatterbox_vc')
                    ->etc()
            );
    }

    public function test_prepare_grava_audio_efemero_e_varre_lixo_antigo(): void
    {
        $this->fakeProbe();
        $user = User::factory()->create();

        $oldDir = storage_path('app/tmp/voice-lab-velho');
        @mkdir($oldDir, 0777, true);
        touch($oldDir, time() - 3 * 3600);

        $this->actingAs($user)
            ->post(route('voiceLab.prepare'), [
                'audio' => UploadedFile::fake()->createWithContent('origem.mp3', 'MP3-FALSO'),
            ])
            ->assertOk()
            ->assertJsonPath('duration', 30);

        // lixo com mais de 2 h foi varrido no prepare
        $this->assertDirectoryDoesNotExist($oldDir);

        // fora da faixa 5–300 s: 422
        $this->fakeProbe(2.0);
        $this->actingAs($user)
            ->post(route('voiceLab.prepare'), [
                'audio' => UploadedFile::fake()->createWithContent('curto.mp3', 'MP3-FALSO'),
            ])
            ->assertStatus(422);
    }

    public function test_generate_executa_conversao_e_entrega_audio_uma_unica_vez(): void
    {
        $this->fakeProbe();
        $this->fakeSts($this->wavBytes());
        $this->fakeSimilarity(0.37);

        Storage::fake('public');
        Storage::disk('public')->put('referencias/ref-test.wav', $this->wavBytes());

        $user = User::factory()->create();
        $reference = ReferenceVoice::create([
            'user_id' => $user->id,
            'name' => 'Referência Teste',
            'audio_path' => 'referencias/ref-test.wav',
        ]);

        $before = $this->snapshotVoiceLabDirs();
        try {
            $sourceId = $this->actingAs($user)
                ->post(route('voiceLab.prepare'), [
                    'audio' => UploadedFile::fake()->createWithContent('origem.mp3', 'MP3-FALSO'),
                ])
                ->assertOk()
                ->json('id');

            // QUEUE_CONNECTION=sync: o job roda DENTRO do POST
            $response = $this->actingAs($user)
                ->postJson(route('voiceLab.generate'), [
                    'source_id' => $sourceId,
                    'engine' => 'chatterbox_vc',
                    'reference_voice_id' => $reference->id,
                    // chave fora do schema tem de ser descartada
                    'params' => ['inference_cfg_rate' => 0.3, 'hack' => 9],
                ])
                ->assertOk()
                ->assertJsonStructure(['job']);

            $jobId = $response->json('job');
            $state = Cache::store('database')->get("voice-lab-job.{$jobId}");
            $this->assertIsArray($state);
            $this->assertSame('ready', $state['status']);
            $this->assertSame(0.37, $state['similarity']);
            // knobs: padrão da config + o override do schema; "hack" descartado
            $this->assertSame(['inference_cfg_rate' => 0.3], $state['params']);
            $this->assertStringStartsWith('modificacao-voz-', (string) $state['filename']);

            // arquivo pronto aguarda a entrega única...
            $audioPath = (string) $state['audio_path'];
            $this->assertFileExists($audioPath);

            $status = $this->actingAs($user)
                ->getJson(route('voiceLab.generations.status', $jobId))
                ->assertOk();
            $this->assertArrayHasKey('audio_base64', $status->json());
            $this->assertSame('Referência Teste', $status->json('reference_label'));
            $this->assertSame('Chatterbox VC', $status->json('engine_label'));

            // ...e some depois da entrega (efêmero por design)
            $this->assertFileDoesNotExist($audioPath);
            $second = $this->actingAs($user)
                ->getJson(route('voiceLab.generations.status', $jobId))
                ->assertOk();
            $this->assertArrayNotHasKey('audio_base64', $second->json());

            // status do job de OUTRO usuário é 404
            $this->actingAs(User::factory()->create())
                ->getJson(route('voiceLab.generations.status', $jobId))
                ->assertNotFound();
        } finally {
            $this->cleanupVoiceLabDirs($before);
        }
    }

    public function test_mistura_monta_referencia_composta_e_converte(): void
    {
        $this->fakeProbe();
        $this->fakeSts($this->wavBytes());
        $this->fakeSimilarity(0.28);

        Storage::fake('public');
        Storage::disk('public')->put('referencias/ref-a.wav', $this->wavBytes());
        Storage::disk('public')->put('referencias/ref-b.wav', $this->wavBytes());

        $user = User::factory()->create();
        $a = ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Voz Alpha', 'audio_path' => 'referencias/ref-a.wav']);
        $b = ReferenceVoice::create(['user_id' => $user->id, 'name' => 'Voz Beta', 'audio_path' => 'referencias/ref-b.wav']);

        $before = $this->snapshotVoiceLabDirs();
        try {
            $sourceId = $this->actingAs($user)
                ->post(route('voiceLab.prepare'), [
                    'audio' => UploadedFile::fake()->createWithContent('origem.mp3', 'MP3-FALSO'),
                ])
                ->json('id');

            $jobId = $this->actingAs($user)
                ->postJson(route('voiceLab.generate'), [
                    'source_id' => $sourceId,
                    'engine' => 'chatterbox_vc',
                    'mix' => ['voice_a_id' => $a->id, 'voice_b_id' => $b->id, 'ratio' => 25],
                ])
                ->assertOk()
                ->json('job');

            $state = Cache::store('database')->get("voice-lab-job.{$jobId}");
            $this->assertSame('ready', $state['status']);
            // rótulo da mistura: nomes reais + proporção
            $this->assertSame('Voz Alpha 25% + Voz Beta 75%', $state['reference_label']);
            $this->assertSame(0.28, $state['similarity']);

            // vozes de outro usuário não entram na mistura
            $other = User::factory()->create();
            $outraVoz = ReferenceVoice::create(['user_id' => $other->id, 'name' => 'Alheia', 'audio_path' => 'referencias/ref-a.wav']);
            $this->actingAs($user)
                ->postJson(route('voiceLab.generate'), [
                    'source_id' => $sourceId,
                    'engine' => 'chatterbox_vc',
                    'mix' => ['voice_a_id' => $a->id, 'voice_b_id' => $outraVoz->id, 'ratio' => 50],
                ])
                ->assertStatus(422);
        } finally {
            $this->cleanupVoiceLabDirs($before);
        }
    }
}
