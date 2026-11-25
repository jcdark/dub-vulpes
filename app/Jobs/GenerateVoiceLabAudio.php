<?php

namespace App\Jobs;

use App\Services\AudioLoudness;
use App\Services\EngineResidency;
use App\Services\LocalModelManager;
use App\Services\Sts\StsManager;
use App\Services\VoiceSimilarity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

/**
 * Conversão de timbre do Voice Lab ("Modificação de Voz"): transforma o
 * áudio de origem com o timbre de uma voz de referência (ou da referência
 * misturada experimental). Espelha o ConvertClipVoiceSts — porém SEM
 * gravar nada em banco: o status vive no cache (database store) com TTL e
 * o áudio pronto é entregue UMA vez no polling (base64 + apagar), porque a
 * tela é efêmera por design (regra do dono, 18/11/2026).
 */
class GenerateVoiceLabAudio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public string $jobId,
        public string $cacheKey,
        public string $engine,
        public string $sourcePath,
        public string $referencePath,
        public array $params,
    ) {}

    public function handle(): void
    {
        // Estado do job sumiu do cache (TTL expirado/limpo): ninguém vai
        // coletar a entrega — não gasta GPU convertendo à toa
        if (Cache::store('database')->get($this->cacheKey) === null) {
            return;
        }

        try {
            $this->patch(['status' => 'processing', 'stage' => null, 'error' => null]);

            // Seed-VC tem sidecar próprio (venv dedicada): ejetar os demais
            // STS e carregar o modelo antes de converter — mesma sequência
            // do ConvertClipVoiceSts
            if ((string) config("engines.sts.{$this->engine}.runtime", '') === 'seedvc') {
                $this->patch(['status' => 'loading', 'stage' => 'load']);
                app(EngineResidency::class)->enforceSingle('sts', $this->engine);

                $seedvc = app(LocalModelManager::class, [
                    'baseUrl' => rtrim((string) config('fishdub.seedvc_url'), '/'),
                ]);
                $seedvc->load('seed_vc', 'sts');
                if (! $seedvc->waitReady('seed_vc', 900)) {
                    $error = $seedvc->status()['seed_vc']['error'] ?? null;
                    throw new \RuntimeException($error ?? 'Timeout ao carregar o modelo Seed-VC.');
                }
            }

            $this->patch(['status' => 'processing', 'stage' => 'sts']);

            $convertedWav = app(StsManager::class)->engine($this->engine)
                ->convert($this->sourcePath, null, $this->referencePath, $this->params);

            try {
                // Loudness + mp3 numa única geração lossy — o resultado fica
                // no tmp do próprio lab (voice-lab-*) e é apagado na entrega
                $mp3Path = dirname($this->sourcePath).DIRECTORY_SEPARATOR.'generated-'.uniqid('', true).'.mp3';
                if (! app(AudioLoudness::class)->normalizeAndEncode($convertedWav, $mp3Path)) {
                    $this->wavToMp3($convertedWav, $mp3Path);
                }

                // Medidor de semelhança (original × gerada) — falha NUNCA
                // derruba a entrega; o card sai sem a métrica
                $similarity = app(VoiceSimilarity::class)->compare($this->sourcePath, $mp3Path);

                $this->patch([
                    'status' => 'ready',
                    'stage' => null,
                    'audio_path' => $mp3Path,
                    'similarity' => $similarity !== null ? round($similarity, 3) : null,
                ]);
            } finally {
                @unlink($convertedWav);
                @rmdir(dirname($convertedWav));
            }
        } catch (\Throwable $e) {
            $this->patch([
                'status' => 'failed',
                'stage' => null,
                'error' => mb_substr($e->getMessage(), 0, 2000),
            ]);
        }
    }

    public function failed(\Throwable $e): void
    {
        $this->patch([
            'status' => 'failed',
            'stage' => null,
            'error' => mb_substr($e->getMessage(), 0, 2000),
        ]);
    }

    /** Mescla os valores no estado do job no cache (sem banco; TTL renovado). */
    private function patch(array $values): void
    {
        $state = Cache::store('database')->get($this->cacheKey);
        if ($state === null) {
            return; // expirou/abandonado — o lixo de tmp é varrido pelo prepare
        }

        Cache::store('database')->put($this->cacheKey, [...$state, ...$values], now()->addSeconds(7200));
    }

    private function wavToMp3(string $wavPath, string $mp3Path): void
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
