<?php

namespace App\Jobs;

use App\Services\LocalServerSupervisor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Boot do servidor dedicado (Fish Speech v1/v2) FORA do contexto HTTP:
 * processos lançados durante a requisição do Apache podem morrer com o fim
 * dela — na queue o spawn nasce do worker (console), onde sobrevivem (o
 * ai-runner e o Seed-VC comprovam). O status passa a 'ready' pelo polling
 * do dashboard quando o processo terminar de carregar os pesos.
 */
class BootDedicatedServer implements ShouldQueue
{
    use Queueable;

    public function __construct(protected string $engine)
    {
        //
    }

    public function handle(LocalServerSupervisor $supervisor): void
    {
        $version = ['fish_speech_v1' => 'v1', 'fish_speech_v2' => 'v2'][$this->engine] ?? null;

        if ($version !== null) {
            $supervisor->ensureFishSpeech($version);

            return;
        }

        if ($this->engine === 'drama3') {
            $supervisor->ensureDrama3();
        }
    }
}
