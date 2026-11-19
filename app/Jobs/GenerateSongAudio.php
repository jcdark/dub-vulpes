<?php

namespace App\Jobs;

use App\Models\Song;
use App\Models\SongGeneration;
use App\Services\AudioProbe;
use App\Services\EngineResidency;
use App\Services\LocalServerSupervisor;
use App\Services\Music\LyricsBuilder;
use App\Services\Music\YuE2Provider;
use App\Services\Music\YuE2Workflow;
use App\Support\ComfyuiServer;
use App\Support\SongGpuLock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Geração do cover YuE2 (S3 do módulo de músicas): snapshot da letra e dos
 * params → ejeção de motores de voz residentes → checagem de VRAM da placa
 * do ComfyUI com RE-BOOT na placa de apoio quando cheia (stage `relocating`,
 * REGRAS §5) → submit do workflow → poll /history → cópia do mp3 para o
 * storage da canção. Os brutos do YuE2 são entregues SEM normalização
 * (REGRAS §4) e o resultado vai para a coluna de resultados.
 */
class GenerateSongAudio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    /** Arquivo de entrada preparado no input dir do ComfyUI (apagado no fim). */
    private ?string $stagedInput = null;

    public function __construct(
        public SongGeneration $generation,
    ) {
        $this->generation = $generation->withoutRelations();
    }

    /** Plano de etapas para o modal de progresso (chaves = stage). */
    public static function plan(): array
    {
        return [
            ['key' => 'preparing'],
            ['key' => 'ejecting'],
            ['key' => 'vram'],
            ['key' => 'submitting'],
            ['key' => 'running'],
            ['key' => 'retrieving'],
        ];
    }

    public function handle(): void
    {
        /** @var SongGeneration|null $generation */
        $generation = SongGeneration::query()->find($this->generation->id);
        if ($generation === null) {
            return; // apagada enquanto esperava a fila
        }

        /** @var Song|null $song */
        $song = Song::query()->find($generation->song_id);
        if ($song === null) {
            $generation->update(['status' => 'failed', 'error' => 'A canção não existe mais.']);

            return;
        }

        $lock = SongGpuLock::acquire('geração YuE2');

        try {
            $provider = app(YuE2Provider::class);

            $this->patch($generation, ['status' => 'processing', 'stage' => 'preparing']);

            // 1. Preparando: snapshot da letra + partitura (use_score) + params
            $lyricsText = app(LyricsBuilder::class)->build($song);
            $lyricsPath = "projects/{$song->project_id}/songs/{$song->id}/letra/letra-{$generation->id}.txt";
            Storage::disk('public')->put($lyricsPath, $lyricsText);
            $generation->update(['lyrics_txt_path' => $lyricsPath]);

            $abcString = null;
            $params = $generation->params ?? [];
            if (! empty($params['use_score']) && $song->score_abc_path && Storage::disk('public')->exists($song->score_abc_path)) {
                $abcString = (string) Storage::disk('public')->get($song->score_abc_path);
                $generation->update(['abc_path' => $song->score_abc_path]);
            }

            // 2. Ejetando: motores de voz residentes (TTS/STS) soltam a VRAM
            //    da placa do ComfyUI antes de gerar (padrão EngineResidency)
            $this->patch($generation, ['stage' => 'ejecting']);
            $residency = app(EngineResidency::class);
            $residency->enforceSingle('tts', '__none__');
            $residency->enforceSingle('sts', '__none__');

            // 3. VRAM: placa corrente do ComfyUI comporta a geração? Senão,
            //    re-boot na placa de apoio compatível (fallback da REGRAS §5)
            $this->patch($generation, ['stage' => 'vram']);
            $device = $this->ensureVram($provider, $generation);

            // 4. Entrada do áudio: cópia convertida para o input dir do ComfyUI
            $inputFile = $this->stageInputAudio($song, $generation);

            $workflow = YuE2Workflow::cover([
                'audio' => $inputFile,
                'style' => (string) ($params['style'] ?? ''),
                'lyrics' => $lyricsText,
                'abc' => $abcString ?? ['4', 0],
                'seed' => (int) ($params['seed'] ?? 20261121),
                'mode' => (string) ($params['mode'] ?? 'melody'),
                'max_duration' => (float) ($params['max_duration'] ?? 360),
                'temperature' => (float) ($params['temperature'] ?? 0.7),
                'top_p' => (float) ($params['top_p'] ?? 0.85),
                'top_k' => (int) ($params['top_k'] ?? 50),
                'repetition_penalty' => (float) ($params['repetition_penalty'] ?? 1.2),
                'steps' => (int) ($params['steps'] ?? 32),
                'cfg' => (float) ($params['cfg'] ?? 1.0),
                'sampler' => (string) ($params['sampler'] ?? 'dpm_2'),
                'scheduler' => (string) ($params['scheduler'] ?? 'sgm_uniform'),
                'filename_prefix' => "fishdub/song-{$song->id}/gen-{$generation->id}",
            ]);

            $this->patch($generation, ['stage' => 'submitting']);
            $promptId = $provider->submit($workflow);

            $this->patch($generation, ['stage' => 'running']);
            $entry = $provider->awaitResult($promptId, fn () => $this->patch($generation, ['stage' => 'running']));

            // 5. Recuperando: primeiro arquivo de áudio do node 10
            $this->patch($generation, ['stage' => 'retrieving']);
            $files = $provider->outputs($entry, '10');
            $output = $files[0] ?? throw new \RuntimeException(
                'O workflow concluiu sem arquivo de áudio na saída (node 10).',
            );

            $outputDir = str_replace('/', DIRECTORY_SEPARATOR, (string) config('fishdub.comfyui.output_dir'));
            $absolute = $outputDir.DIRECTORY_SEPARATOR.ltrim(str_replace('/', DIRECTORY_SEPARATOR, $output['subfolder']), '/')
                .DIRECTORY_SEPARATOR.$output['filename'];
            if (! is_file($absolute)) {
                throw new \RuntimeException('O mp3 do ComfyUI não foi encontrado em '.$absolute);
            }

            $audioPath = "projects/{$song->project_id}/songs/{$song->id}/geracoes/{$generation->id}.mp3";
            Storage::disk('public')->writeStream($audioPath, fopen($absolute, 'rb'));

            $duration = app(AudioProbe::class)->duration(Storage::disk('public')->path($audioPath));

            // WARNING "token budget": saída esticada além do esperado — duração
            // medida registrada como warning para o dono (REGRAS §7)
            $expected = (float) ($params['max_duration'] ?? 0);
            $warning = $expected > 0 && $duration > $expected + 10
                ? 'A saída veio mais longa que o esperado ('.round($duration, 1).'s × '
                    .round($expected, 1).'s) — possível WARNING de token budget. Confira o desfecho.'
                : null;

            $generation->update([
                'status' => 'ready',
                'stage' => null,
                'audio_path' => $audioPath,
                'duration_seconds' => $duration > 0 ? round($duration, 3) : null,
                'warning' => $warning,
                'completed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $generation->update([
                'status' => 'failed',
                'stage' => null,
                'error' => mb_substr($e->getMessage(), 0, 2000),
            ]);
        } finally {
            $lock->release();
            $this->cleanupInputAudio();
        }
    }

    public function failed(\Throwable $e): void
    {
        $generation = SongGeneration::query()->find($this->generation->id);
        if ($generation !== null) {
            $generation->update([
                'status' => 'failed',
                'stage' => null,
                'error' => mb_substr($e->getMessage(), 0, 2000),
            ]);
        }
    }

    /** VRAM da placa corrente comporta? Sem placa viável → erro claro
     *  (nunca CPU — REGRAS §5). Devolve o nome da placa em uso. */
    private function ensureVram(YuE2Provider $provider, SongGeneration $generation): string
    {
        $supervisor = app(LocalServerSupervisor::class);
        $minMb = (int) config('fishdub.comfyui.vram_min_mb', 6144);
        $current = ComfyuiServer::read();

        $freeMb = $provider->vramFreeMb();

        if ($freeMb !== null && $freeMb >= $minMb) {
            return $current['device_name'] ?? ('cuda:'.($current['device'] ?? '?'));
        }

        // Placa de apoio: a primeira compatível com espaço na ordem do torch
        $fallback = $this->fallbackDevice($minMb, $current['device'] ?? null);

        if ($fallback === null) {
            $this->patch($generation, ['stage' => 'vram']);
            throw new \RuntimeException(
                'Nenhuma placa comporta a geração do YuE2 (precisa de ~'.$minMb
                .' MB de VRAM livres'.($freeMb !== null ? '; a atual tem '.$freeMb.' MB' : '')
                .'). Libere VRAM na placa principal — o módulo nunca cai para CPU.',
            );
        }

        $this->patch($generation, ['stage' => 'relocating']);
        $supervisor->stopComfyui();
        $supervisor->ensureComfyui($fallback['index']);

        if (! $supervisor->waitComfyui()) {
            throw new \RuntimeException(
                'O ComfyUI não voltou na placa de apoio ('.($fallback['name'] ?? '?')
                .') — consulte storage/logs/comfyui.log.',
            );
        }

        return $fallback['name'] ?? ('cuda:'.$fallback['index']);
    }

    /** Placa de apoio compatível (ordem do torch, vram_free_mb) — null quando
     *  nenhuma outra comporta. */
    private function fallbackDevice(int $minMb, ?int $current): ?array
    {
        $output = shell_exec(
            '"'.addcslashes((string) config('fishdub.python', 'python'), '"').'" -I '
            .escapeshellarg(resource_path('python').DIRECTORY_SEPARATOR.'cuda_device_order.py').' 2>&1',
        );

        if (! is_string($output) || trim($output) === '') {
            return null;
        }

        $json = null;
        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            $candidate = trim($line);
            if ($candidate !== '' && str_starts_with($candidate, '[')) {
                $json = $candidate;
            }
        }

        $gpus = json_decode($json ?? '', true);
        if (! is_array($gpus)) {
            return null;
        }

        foreach ($gpus as $gpu) {
            $index = $gpu['index'] ?? null;
            $free = $gpu['vram_free_mb'] ?? null;
            if (! is_numeric($index) || ! is_numeric($free)) {
                continue;
            }
            if ((int) $index === $current) {
                continue; // a atual já está sem espaço
            }
            if ((int) $free >= $minMb) {
                return ['index' => (int) $index, 'name' => (string) ($gpu['name'] ?? 'cuda:'.$index)];
            }
        }

        return null;
    }

    /** Copia o áudio ATIVO da canção para o input dir do ComfyUI como WAV
     *  44,1 kHz estéreo (mesma forma do skill: LoadAudio referencia pelo
     *  nome). O arquivo é apagado no finally do job. */
    private function stageInputAudio(Song $song, SongGeneration $generation): string
    {
        $source = $song->activeAudioPath();

        if (! $source || ! Storage::disk('public')->exists($source)) {
            throw new \RuntimeException('A canção não tem áudio ativo para gerar o cover.');
        }

        $inputDir = str_replace('/', DIRECTORY_SEPARATOR, (string) config('fishdub.comfyui.input_dir'));
        if (! is_dir($inputDir)) {
            throw new \RuntimeException('O input dir do ComfyUI não existe: '.$inputDir);
        }

        $name = 'fishdub-song-'.$song->id.'-gen-'.$generation->id.'.wav';
        $target = $inputDir.DIRECTORY_SEPARATOR.$name;

        $ffmpeg = (string) config('fishdub.ffmpeg', 'ffmpeg');
        $process = new Process([$ffmpeg, '-y', '-i', Storage::disk('public')->path($source), '-ar', '44100', '-ac', '2', $target]);
        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($target)) {
            throw new \RuntimeException('Falha ao preparar o áudio de entrada do ComfyUI: '
                .mb_substr($process->getErrorOutput(), 0, 500));
        }

        $this->stagedInput = $target;

        return $name;
    }

    private function cleanupInputAudio(): void
    {
        if ($this->stagedInput !== null) {
            @unlink($this->stagedInput);
            $this->stagedInput = null;
        }
    }

    /** Mescla no registro (e renova o plano de etapas quando vazio). */
    private function patch(SongGeneration $generation, array $values): void
    {
        if ($generation->steps === null) {
            $values['steps'] = self::plan();
        }

        $generation->forceFill($values)->save();
    }
}
