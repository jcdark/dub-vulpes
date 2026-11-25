<?php

namespace App\Jobs;

use App\Models\ClipGeneration;
use App\Models\Track;
use App\Models\TrackClip;
use App\Models\Voice;
use App\Services\AudioLoudness;
use App\Services\AudioProbe;
use App\Services\ClipHistory;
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
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Geração de áudio de clip (todas as engines, nuvem e local) fora do request:
 * replica exatamente a lógica síncrona original (casamento por start_time
 * ±1 ms, histórico, is_generated) e adiciona o estágio de carga de modelo
 * local via Model Registry do ai-runner. A estratégia tts_sts entra na T5.
 */
class GenerateClipAudio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public function __construct(
        public ClipGeneration $generation,
    ) {}

    public function handle(): void
    {
        $generation = $this->generation;

        try {
            // Engine explícita da geração; sem ela, o motor local preferido da voz
            $engineName = (string) ($generation->engine ?: $generation->voice?->local_engine);
            $voice = Voice::findOrFail($generation->voice_id);
            $clip = $generation->clip_id ? TrackClip::find($generation->clip_id) : null;
            $chapter = $clip?->track?->chapter;
            if (! $clip || ! $chapter) {
                throw new \RuntimeException('Clip de origem não encontrado.');
            }

            // Estratégia mista (T5): o timbre-alvo é EXCLUSIVAMENTE a voz de
            // referência vinculada à track de áudio (botão direito no
            // cabeçalho). Sem referência na track NÃO há STS — o clipe
            // canônico da própria voz é o mesmo timbre que o TTS já gerou
            // (regra do dono, 05/11/2026)
            $stsReferencePath = null;
            $stsReference = null; // modelo da voz de referência (calibração STS)
            if ($generation->strategy === 'tts_sts') {
                $referenceTrack = $generation->target_track_id
                    ? Track::find($generation->target_track_id)
                    : $clip?->track;

                $trackReference = $referenceTrack?->referenceVoice;
                if ($trackReference && is_file($trackReference->absoluteAudioPath())) {
                    $stsReferencePath = $trackReference->absoluteAudioPath();
                    $stsReference = $trackReference;
                }
            }

            // Plano de etapas (mesma UX da tela TTS): ejeção/carga do motor
            // só entram quando necessárias; STS só quando há referência
            $planner = app(GenerationStepPlanner::class);
            $steps = $planner->plan($engineName, $stsReferencePath !== null, $generation->user);
            $generation->update([
                'steps' => $steps,
                'status' => 'loading',
                'stage' => $steps[0]['key'] ?? 'tts',
            ]);

            $mediaPath = null;
            $warning = null;

            foreach ($steps as $step) {
                switch ($step['key']) {
                    case 'eject':
                        $generation->update(['stage' => 'eject', 'status' => 'loading']);
                        $planner->eject($engineName);
                        break;

                    case 'load':
                        $generation->update(['stage' => 'load', 'status' => 'loading']);
                        $planner->load($engineName);
                        break;

                    case 'tts':
                        $generation->update(['status' => 'processing', 'stage' => 'tts']);

                        $provider = app(TtsManager::class)->engine($engineName)->withUser($generation->user);

                        // Modelo de geração escolhido no modal (só Fish Audio
                        // tem radios de modelo) vence o setting do usuário
                        if ($generation->model !== null && method_exists($provider, 'withModel')) {
                            $provider = $provider->withModel($generation->model);
                        }

                        // Prosódia do modal (velocidade/tom, 19/11/2026) — só
                        // o Fish Audio expõe; engines sem suporte ignoram
                        $prosody = array_filter(
                            ['speed' => $generation->speed, 'pitch' => $generation->pitch],
                            static fn ($v) => $v !== null,
                        );
                        if ($prosody !== [] && method_exists($provider, 'withProsody')) {
                            $provider = $provider->withProsody($prosody);
                        }

                        // Drama-3/Fish Speech clonam por referência in-context:
                        // sem o texto do clipe, transcreve o áudio ANTES de
                        // gerar (fica salvo na voz — as próximas vão direto)
                        VoiceReferenceTranscriber::ensureForEngine($voice, $engineName);

                        $provider->assertVoice($voice);

                        // 1. Gera o binário mp3 pela engine
                        $audio = $provider->tts((string) $generation->text, $voice, $generation->style ?? 'normal');

                        // 2. Salva o arquivo na pasta do projeto (mesmo padrão do fluxo síncrono)
                        $folder = "projects/{$chapter->project_id}/chapters/{$chapter->id}/audio";
                        $filename = AudioFilename::make($engineName, $voice->name, false);
                        $mediaPath = "{$folder}/{$filename}";
                        Storage::disk('public')->put($mediaPath, $audio);

                        // Loudness padronizado (EBU R128): TTS saía em volumes
                        // diferentes entre motores — alvo -16 LUFS em tudo
                        app(AudioLoudness::class)->normalize(Storage::disk('public')->path($mediaPath));

                        // 3. Duração real via ffprobe
                        $duration = app(AudioProbe::class)->duration(Storage::disk('public')->path($mediaPath));

                        if ($generation->kind === 'regenerate') {
                            // Arquiva o estado atual e atualiza o próprio clip
                            ClipHistory::archive($clip);

                            $startTime = (float) $clip->start_time;
                            $clip->update([
                                'content' => $generation->text,
                                'media_path' => $mediaPath,
                                'media_offset' => 0,
                                'voice_id' => $generation->voice_id,
                                'is_generated' => true,
                                'end_time' => $duration > 0 ? $startTime + $duration : $clip->end_time,
                            ]);
                        } else {
                            // Geração a partir da legenda: casa o clip de áudio
                            // da faixa do locutor pelo start_time (tolerância 1 ms)
                            $targetTrack = Track::findOrFail($generation->target_track_id);
                            $startTime = (float) $clip->start_time;

                            $audioClip = $targetTrack->clips()
                                ->whereBetween('start_time', [$startTime - 0.001, $startTime + 0.001])
                                ->first();

                            if ($audioClip && ($audioClip->content !== null || $audioClip->media_path !== null)) {
                                ClipHistory::archive($audioClip);
                            }

                            if ($audioClip) {
                                $audioClip->update([
                                    'content' => $generation->text,
                                    'media_path' => $mediaPath,
                                    'media_offset' => 0,
                                    'voice_id' => $generation->voice_id,
                                    'is_generated' => true,
                                    'end_time' => $duration > 0 ? $startTime + $duration : $audioClip->end_time,
                                ]);
                            } else {
                                $targetTrack->clips()->create([
                                    'start_time' => $startTime,
                                    'end_time' => $startTime + ($duration > 0 ? $duration : 3),
                                    'content' => $generation->text,
                                    'media_path' => $mediaPath,
                                    'media_offset' => 0,
                                    'voice_id' => $generation->voice_id,
                                    'is_generated' => true,
                                ]);
                            }

                            $clip->update(['is_generated' => true]);
                        }
                        break;

                    case 'sts':
                        $generation->update(['stage' => 'sts', 'status' => 'loading']);

                        try {
                            // Motor STS do usuário (ChatterboxVC × Seed-VC V2);
                            // o seed_vc vive em sidecar próprio com carga dedicada
                            $stsName = app(StsManager::class)->defaultEngine($generation->user);
                            $stsConfig = (array) config("engines.sts.{$stsName}", []);

                            if (($stsConfig['runtime'] ?? null) === 'seedvc') {
                                $seedvc = app(LocalModelManager::class, [
                                    'baseUrl' => rtrim((string) config('fishdub.seedvc_url'), '/'),
                                ]);
                                // Regra de residência: 1 TTS + 1 STS — o Seed-VC
                                // fica como o único STS (ChatterboxVC sai) e o TTS
                                // desta geração permanece
                                app(EngineResidency::class)->enforceSingle('sts', 'seed_vc');
                                $seedvc->load('seed_vc', 'sts');
                                if (! $seedvc->waitReady('seed_vc', 900)) {
                                    $error = $seedvc->status()['seed_vc']['error'] ?? null;
                                    throw new \RuntimeException($error ?? 'Timeout ao carregar o modelo Seed-VC.');
                                }
                            } elseif (($stsConfig['runtime'] ?? null) === 'ai_runner') {
                                // STS residente (ChatterboxVC): carrega
                                // explicitamente para a etapa aparecer como carga
                                $local = app(LocalModelManager::class);
                                app(EngineResidency::class)->enforceSingle('sts', $stsName);
                                $local->load($stsName, 'sts');
                                if (! $local->waitReady($stsName, 600)) {
                                    $error = $local->status()[$stsName]['error'] ?? null;
                                    throw new \RuntimeException($error ?? "Timeout ao carregar o modelo {$stsName}.");
                                }
                            }

                            $generation->update(['status' => 'processing']);

                            $sts = app(StsManager::class)->engine($stsName, $generation->user);

                            $current = TrackClip::where('media_path', $mediaPath)->first();
                            if (! $current) {
                                throw new \RuntimeException('Clip com o áudio TTS não encontrado.');
                            }

                            $convertedWav = $sts->convert(
                                Storage::disk('public')->path($mediaPath),
                                $voice,
                                $stsReferencePath,
                                // Calibração atrelada à voz de referência (fallback: config)
                                app(StsParams::class)->effective($stsReference, $stsName),
                            );

                            try {
                                $folder = dirname($mediaPath);
                                $stsMp3 = $folder.'/'.AudioFilename::make($engineName, $voice->name, true);
                                // Loudness + mp3 numa ÚNICA geração lossy (wav
                                // → mp3 → re-encode do loudnorm adicionava artefato)
                                if (! app(AudioLoudness::class)->normalizeAndEncode($convertedWav, Storage::disk('public')->path($stsMp3))) {
                                    $this->wavToMp3($convertedWav, Storage::disk('public')->path($stsMp3));
                                }

                                $stsDuration = app(AudioProbe::class)->duration(Storage::disk('public')->path($stsMp3));

                                ClipHistory::archive($current); // TTS puro → histórico

                                $current->update([
                                    'media_path' => $stsMp3,
                                    'end_time' => $stsDuration > 0
                                        ? (float) $current->start_time + $stsDuration
                                        : $current->end_time,
                                ]);

                                $mediaPath = $stsMp3;
                            } finally {
                                @unlink($convertedWav);
                                @rmdir(dirname($convertedWav));
                            }
                        } catch (\Throwable $e) {
                            // fallback gracioso: o clip fica com o áudio TTS
                            $warning = 'sts_fallback: '.mb_substr($e->getMessage(), 0, 200);
                            $generation->update(['status' => 'processing']);
                        }
                        break;
                }
            }

            // Estratégia tts_sts sem referência utilizável: segue só-TTS com aviso
            if ($generation->strategy === 'tts_sts' && $stsReferencePath === null) {
                $warning ??= 'sts_indisponivel_sem_referencia';
            }

            $generation->update([
                'status' => 'ready',
                'media_path' => $mediaPath,
                'warning' => $warning,
                'completed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $generation->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'completed_at' => now(),
            ]);
        }
    }

    public function failed(\Throwable $e): void
    {
        $this->generation->update([
            'status' => 'failed',
            'error' => mb_substr($e->getMessage(), 0, 2000),
            'completed_at' => now(),
        ]);
    }

    /** wav → mp3 128k (padrão de áudio do projeto). */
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
