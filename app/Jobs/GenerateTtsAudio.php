<?php

namespace App\Jobs;

use App\Models\TtsGeneration;
use App\Models\Voice;
use App\Services\AudioLoudness;
use App\Services\EngineResidency;
use App\Services\GenerationStepPlanner;
use App\Services\LocalModelManager;
use App\Services\Sts\StsManager;
use App\Services\Sts\StsParams;
use App\Services\Tts\TtsManager;
use App\Services\VoiceReferenceTranscriber;
use App\Support\AudioFilename;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Geração de áudio da tela TTS fora do request (mesma UX do editor): o job
 * calcula o PLANO de etapas — ejeção do motor residente, carga do novo,
 * geração TTS e conversão STS — e cada etapa só entra quando é necessária.
 * A UI acompanha pelo polling do status e mostra o modal de progresso.
 *
 * Regra de residência (1 TTS + 1 STS): antes de carregar um motor local,
 * ejeta os demais TTS — sem isso o novo modelo carrega por cima do antigo
 * e estoura a VRAM (CUDA device-side assert).
 */
class GenerateTtsAudio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public TtsGeneration $generation,
    ) {}

    public function handle(): void
    {
        $generation = $this->generation;

        try {
            $engineName = (string) $generation->engine;

            // Plano calculado no início do job (os status de residência podem
            // mudar entre o POST e a execução) e publicado para a UI
            $planner = app(GenerationStepPlanner::class);
            $steps = $planner->plan($engineName, $generation->referenceVoice !== null, $generation->user);
            $generation->update([
                'steps' => $steps,
                'status' => 'loading',
                'stage' => $steps[0]['key'] ?? 'tts',
            ]);

            foreach ($steps as $step) {
                match ($step['key']) {
                    'eject' => $this->ejectOtherEngines($generation, $engineName, $planner),
                    'load' => $this->loadEngine($generation, $engineName, $planner),
                    'tts' => $this->generateAudio($generation),
                    'sts' => $this->convertWithSts($generation),
                    default => null,
                };
            }

            $generation->update([
                'status' => 'ready',
                'completed_at' => now(),
            ]);
        } catch (Throwable $e) {
            $generation->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'completed_at' => now(),
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        $this->generation->update([
            'status' => 'failed',
            'error' => mb_substr($e->getMessage(), 0, 2000),
            'completed_at' => now(),
        ]);
    }

    /** Regra de residência: o TTS desta geração fica como o único do papel. */
    protected function ejectOtherEngines(TtsGeneration $generation, string $engineName, GenerationStepPlanner $planner): void
    {
        $generation->update(['stage' => 'eject', 'status' => 'loading']);
        $planner->eject($engineName);
    }

    protected function loadEngine(TtsGeneration $generation, string $engineName, GenerationStepPlanner $planner): void
    {
        $generation->update(['stage' => 'load', 'status' => 'loading']);
        $planner->load($engineName);
    }

    /** Gera o mp3 pela engine e guarda o provisório em storage/app/tmp. */
    protected function generateAudio(TtsGeneration $generation): void
    {
        $generation->update(['status' => 'processing', 'stage' => 'tts']);

        $voice = Voice::findOrFail($generation->voice_id);

        // Drama-3/Fish Speech clonam por referência in-context: sem o texto
        // do clipe, transcreve o áudio ANTES de gerar (fica salvo na voz —
        // as próximas gerações vão direto)
        VoiceReferenceTranscriber::ensureForEngine($voice, (string) $generation->engine);

        $mp3 = app(TtsManager::class)
            ->engine((string) $generation->engine)
            ->withUser($generation->user)
            ->tts((string) $generation->text, $voice, 'normal');

        @mkdir(storage_path('app/tmp'), 0777, true);
        file_put_contents(storage_path("app/tmp/tts-gen-{$generation->id}.mp3"), $mp3);
        // Loudness padronizado (mesmo alvo dos clipes do editor)
        app(AudioLoudness::class)->normalize(storage_path("app/tmp/tts-gen-{$generation->id}.mp3"));

        $generation->update([
            'audio_path' => "tmp/tts-gen-{$generation->id}.mp3",
            // Nome do arquivo entregue: motor + voz + estratégia + hash único
            'filename' => AudioFilename::make(
                (string) $generation->engine,
                $voice->name,
                $generation->referenceVoice !== null,
            ),
        ]);
    }

    /**
     * Modo híbrido com voz de referência: converte o timbre do áudio TTS
     * (mesma cadeia do clip do editor). Intermediários em storage/app/tmp,
     * removidos ao final; o mp3 convertido substitui o provisório.
     */
    protected function convertWithSts(TtsGeneration $generation): void
    {
        $reference = $generation->referenceVoice;
        $voice = Voice::findOrFail($generation->voice_id);

        if ($reference === null || ! is_file($reference->absoluteAudioPath())) {
            return; // referência sumiu/deletada: fica o áudio TTS puro
        }

        $generation->update(['stage' => 'sts', 'status' => 'loading']);

        $user = $generation->user;
        $stsName = app(StsManager::class)->defaultEngine($user);
        $stsConfig = (array) config("engines.sts.{$stsName}", []);
        $stsManager = app(StsManager::class);

        if (($stsConfig['runtime'] ?? null) === 'seedvc') {
            $seedvc = app(LocalModelManager::class, [
                'baseUrl' => rtrim((string) config('fishdub.seedvc_url'), '/'),
            ]);
            // Regra de residência: 1 TTS + 1 STS — Seed-VC fica como o único
            // STS (ChatterboxVC sai) e o TTS permanece
            app(EngineResidency::class)->enforceSingle('sts', 'seed_vc');
            $seedvc->load('seed_vc', 'sts');
            if (! $seedvc->waitReady('seed_vc', 900)) {
                $error = $seedvc->status()['seed_vc']['error'] ?? null;
                throw new \RuntimeException($error ?? 'Timeout ao carregar o modelo Seed-VC.');
            }
        } elseif (($stsConfig['runtime'] ?? null) === 'ai_runner') {
            // STS residente (ChatterboxVC): carrega explicitamente para o
            // estágio aparecer como carga antes da conversão
            $local = app(LocalModelManager::class);
            app(EngineResidency::class)->enforceSingle('sts', $stsName);
            $local->load($stsName, 'sts');
            if (! $local->waitReady($stsName, 600)) {
                $error = $local->status()[$stsName]['error'] ?? null;
                throw new \RuntimeException($error ?? "Timeout ao carregar o modelo {$stsName}.");
            }
        }

        $generation->update(['status' => 'processing']);

        $tempDir = storage_path('app/tmp/tts-sts-'.uniqid('', true));
        if (! mkdir($tempDir, 0777, true) && ! is_dir($tempDir)) {
            throw new \RuntimeException('Falha ao criar diretório temporário.');
        }

        try {
            $input = $generation->absoluteAudioPath();
            if ($input === null || ! is_file($input)) {
                throw new \RuntimeException('Áudio TTS provisório não encontrado.');
            }

            $convertedWav = $stsManager
                ->engine($stsName, $user)
                ->convert(
                    $input,
                    $voice,
                    $reference->absoluteAudioPath(),
                    // Calibração atrelada à voz de referência (fallback: config)
                    app(StsParams::class)->effective($reference, $stsName),
                );

            $outputMp3 = $tempDir.DIRECTORY_SEPARATOR.'converted.mp3';
            // Loudness + mp3 numa ÚNICA geração lossy
            if (! app(AudioLoudness::class)->normalizeAndEncode($convertedWav, $outputMp3)) {
                $this->wavToMp3($convertedWav, $outputMp3);
            }

            $bytes = file_get_contents($outputMp3);
            if ($bytes === false || $bytes === '') {
                throw new \RuntimeException('A conversão STS não gerou áudio.');
            }

            file_put_contents((string) $generation->absoluteAudioPath(), $bytes);
            $generation->update(['reference_name' => $reference->name]);
        } finally {
            @unlink($convertedWav ?? '');
            if (isset($convertedWav) && is_dir(dirname($convertedWav)) && dirname($convertedWav) !== $tempDir) {
                @rmdir(dirname($convertedWav));
            }
            /** @var array<string> $files */
            $files = is_dir($tempDir) ? array_diff(scandir($tempDir), ['.', '..']) : [];
            foreach ($files as $file) {
                @unlink($tempDir.DIRECTORY_SEPARATOR.$file);
            }
            // Windows/antivírus pode segurar o diretório por um instante
            for ($attempt = 0; $attempt < 5; $attempt++) {
                if (@rmdir($tempDir) || ! is_dir($tempDir)) {
                    break;
                }
                usleep(150_000);
            }
        }
    }

    /** wav → mp3 128k (padrão de áudio do projeto). */
    protected function wavToMp3(string $wavPath, string $mp3Path): void
    {
        $process = new Process([
            (string) config('fishdub.ffmpeg', 'ffmpeg'), '-y', '-i', $wavPath,
            '-codec:a', 'libmp3lame', '-b:a', '128k',
            $mp3Path,
        ]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($mp3Path)) {
            throw new \RuntimeException('Falha ao converter wav para mp3: '.mb_substr($process->getErrorOutput(), 0, 500));
        }
    }
}
