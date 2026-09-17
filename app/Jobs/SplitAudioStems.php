<?php

namespace App\Jobs;

use App\Models\Chapter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Process;

/**
 * Separação Vocal/Instrumental (background) do áudio de um capítulo.
 * Preparado para rodar um script de IA (ex: Demucs/Spleeter) em background.
 */
class SplitAudioStems implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public Chapter $chapter,
    ) {}

    public function handle(): void
    {
        $input = storage_path('app/public/'.$this->chapter->original_video_path);
        $outputDir = storage_path("app/public/projects/{$this->chapter->project_id}/chapters/{$this->chapter->id}/stems");

        // Extrai o áudio e separa em stems com Demucs (placeholder — ajuste o
        // comando/ambiente conforme a infraestrutura de IA disponível).
        $result = Process::timeout($this->timeout)->run(
            sprintf(
                'demucs --two-stems=vocals -o %s %s',
                escapeshellarg($outputDir),
                escapeshellarg($input),
            ),
        );

        if ($result->failed()) {
            logger()->error('Split Vocal/Instrumental falhou', [
                'chapter' => $this->chapter->id,
                'error' => $result->errorOutput(),
            ]);

            return;
        }

        $duration = $this->chapter->duration_seconds;

        $this->createTrack('Vocal', 'vocal.wav', $duration);
        $this->createTrack('Background', 'background.wav', $duration);

        // Sinaliza o frontend via broadcast/polling (implementar canal quando
        // a infraestrutura de IA estiver no lugar).
    }

    private function createTrack(string $name, string $file, int $duration): void
    {
        $track = $this->chapter->tracks()->create([
            'type' => 'audio',
            'name' => $name,
            'position' => 0,
        ]);

        $track->clips()->create([
            'start_time' => 0,
            'end_time' => $duration,
            'media_path' => "projects/{$this->chapter->project_id}/chapters/{$this->chapter->id}/stems/{$file}",
        ]);
    }
}
