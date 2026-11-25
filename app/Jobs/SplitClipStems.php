<?php

namespace App\Jobs;

use App\Models\ChapterSplit;
use App\Support\HfToken;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Separa o áudio de um clip em Vocal/Background usando o script Python
 * `audio-split.py --effects true` (Demucs). O script processa a mídia que
 * estiver no diretório de trabalho e grava os resultados em `extraction/`
 * com os sufixos `_Vocal` e `_Background`. Ao concluir, o stem desejado é
 * movido para o projeto e uma nova faixa de áudio é criada com o clip.
 */
class SplitClipStems implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public function __construct(
        public ChapterSplit $split,
    ) {}

    public function handle(): void
    {
        $clip = $this->split->clip;
        $chapter = $this->split->chapter;

        if (! $clip || ! $clip->media_path) {
            $this->fail(new \RuntimeException('O clip não possui arquivo de áudio.'));

            return;
        }

        $source = Storage::disk('public')->path($clip->media_path);
        if (! file_exists($source)) {
            $this->fail(new \RuntimeException('Arquivo de áudio do clip não encontrado.'));

            return;
        }

        // Diretório de trabalho: o script processa a mídia do cwd e grava
        // em ./extraction
        $workDir = storage_path('app/tmp/split-'.$this->split->id.'-'.uniqid('', true));
        if (! mkdir($workDir, 0777, true) && ! is_dir($workDir)) {
            $this->fail(new \RuntimeException('Falha ao criar diretório temporário.'));

            return;
        }

        $ext = strtolower(pathinfo($clip->media_path, PATHINFO_EXTENSION)) ?: 'wav';
        $inputName = 'input.'.$ext;
        $baseName = 'input';
        copy($source, $workDir.DIRECTORY_SEPARATOR.$inputName);

        try {
            // O script fica em resources/python
            $scriptDir = realpath(resource_path('python'));
            // O script usa o ffmpeg/ffprobe da CLI: a pasta vem da config
            // (o nome simples só resolve no PATH do usuário, não no de um
            // serviço) — ele mesmo injeta a pasta no PATH antes de usar
            $ffmpegDir = dirname((string) config('fishdub.ffmpeg', 'ffmpeg'));

            $process = new Process(
                [config('fishdub.python'), $scriptDir.DIRECTORY_SEPARATOR.'audio-split.py', '--effects', 'true'],
                $workDir,
                [
                    'FISHDUB_HF_TOKEN' => HfToken::resolve(),
                    'FISHDUB_ENV_PROFILE' => storage_path('app/env-profile.json'),
                    'FISHDUB_FFMPEG_DIR' => $ffmpegDir !== '.' && is_dir($ffmpegDir) ? $ffmpegDir : '',
                ],
            );
            $process->setTimeout($this->timeout);
            $process->run();

            if (! $process->isSuccessful()) {
                throw new \RuntimeException('Falha ao executar audio-split.py: '.mb_substr($process->getErrorOutput() ?: $process->getOutput(), 0, 1000));
            }

            $scriptOutput = $process->getErrorOutput()."\n".$process->getOutput();
            $vocalFile = $workDir.DIRECTORY_SEPARATOR.'extraction'.DIRECTORY_SEPARATOR.$baseName.'_Vocal.wav';
            $backgroundFile = $workDir.DIRECTORY_SEPARATOR.'extraction'.DIRECTORY_SEPARATOR.$baseName.'_Background.wav';

            $wanted = $this->split->mode === 'vocal'
                ? ['vocal' => $vocalFile]
                : ($this->split->mode === 'instrumental'
                    ? ['background' => $backgroundFile]
                    : ['vocal' => $vocalFile, 'background' => $backgroundFile]);

            $folder = "projects/{$chapter->project_id}/chapters/{$chapter->id}/audio";

            foreach ($wanted as $stem => $absolute) {
                if (! file_exists($absolute)) {
                    $tail = trim(mb_substr($scriptOutput, -800)) ?: 'sem saída do script';
                    throw new \RuntimeException("Arquivo do stem não foi gerado: {$stem} | script: {$tail}");
                }

                $filename = pathinfo($clip->media_path, PATHINFO_FILENAME)
                    .'-'.$stem.'-'.uniqid('', true).'.wav';
                $relativePath = $folder.'/'.$filename;

                Storage::disk('public')->writeStream(
                    $relativePath,
                    fopen($absolute, 'rb'),
                );

                // O stem cobre a mídia inteira do clip original; o novo clip
                // espelha a posição/tamanho do clip de origem
                $track = $chapter->tracks()->create([
                    'type' => 'audio',
                    'name' => $stem === 'vocal'
                        ? trim(($clip->track?->name ?? '').' (Vocal)')
                        : trim(($clip->track?->name ?? '').' (Instrumental)'),
                    'position' => (int) $chapter->tracks()->max('position') + 1,
                ]);

                $track->clips()->create([
                    'start_time' => (float) $clip->start_time,
                    'end_time' => (float) $clip->end_time,
                    'media_path' => $relativePath,
                    'media_offset' => (float) $clip->media_offset,
                ]);
            }

            $this->split->update([
                'status' => 'ready',
                'completed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->split->update([
                'status' => 'failed',
                'error' => $e->getMessage(),
                'completed_at' => now(),
            ]);
        } finally {
            $this->cleanup($workDir);
        }
    }

    public function failed(\Throwable $e): void
    {
        $this->split->update([
            'status' => 'failed',
            'error' => $e->getMessage(),
            'completed_at' => now(),
        ]);
    }

    private function cleanup(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
