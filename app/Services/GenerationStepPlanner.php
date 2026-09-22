<?php

namespace App\Services;

use App\Http\Controllers\ModelsController;
use App\Models\User;
use App\Services\Sts\StsManager;
use App\Support\EnginePaths;
use RuntimeException;

/**
 * Plano de etapas de uma geração com troca de motor local (tela TTS e
 * editor): ejetar o motor residente, carregar o novo, gerar o áudio e
 * aplicar o STS. Cada etapa só entra quando é necessária — o status
 * passivo dos motores (nunca sobe serviço) decide ejeção e carga.
 *
 * Regra de residência (1 TTS + 1 STS): antes de carregar um motor local,
 * ejeta os demais TTS — sem isso o novo modelo carrega por cima do antigo
 * e estoura a VRAM (CUDA device-side assert).
 */
class GenerationStepPlanner
{
    /**
     * Etapas necessárias para gerar com o motor informado.
     *
     * @param  bool  $withSts  a geração aplicará conversão de timbre (STS)
     * @return array<int, array<string, mixed>>
     */
    public function plan(string $engineName, bool $withSts, ?User $user = null): array
    {
        $steps = [];
        $engineConfig = (array) config("engines.tts.{$engineName}", []);
        $label = (string) ($engineConfig['label'] ?? $engineName);

        if (($engineConfig['kind'] ?? 'cloud') === 'local') {
            // Status passivo (nunca sobe serviço): decide ejeção e carga.
            // Ejeção só existe PARA a carga — alvo já residente não ejeta
            // nem carrega nada, gera direto.
            $status = app(ModelsController::class)->allStatus();

            if (($status[$engineName]['status'] ?? null) !== 'ready') {
                $eject = [];
                foreach (config('engines.tts', []) as $id => $config) {
                    $id = (string) $id;
                    if ($id === $engineName || ($status[$id]['status'] ?? null) !== 'ready') {
                        continue;
                    }
                    $eject[] = (string) ($config['label'] ?? $id);
                }
                if ($eject !== []) {
                    $steps[] = ['key' => 'eject', 'engines' => $eject];
                }

                $steps[] = ['key' => 'load', 'engine' => $label];
            }
        }

        $steps[] = ['key' => 'tts', 'engine' => $label];

        if ($withSts) {
            $steps[] = ['key' => 'sts', 'engine' => $this->stsLabel($user)];
        }

        return $steps;
    }

    /** Regra de residência: o TTS desta geração fica como o único do papel. */
    public function eject(string $engineName): void
    {
        app(EngineResidency::class)->enforceSingle('tts', $engineName);
    }

    /**
     * Carrega o motor antes de gerar: registry do ai-runner (load + polling
     * de status) ou servidor dedicado Fish Speech (o modelo carrega no boot
     * do processo — subir o servidor É a carga).
     */
    public function load(string $engineName): void
    {
        $engineConfig = (array) config("engines.tts.{$engineName}", []);

        if (($engineConfig['runtime'] ?? null) === 'ai_runner') {
            $local = app(LocalModelManager::class);
            $local->load($engineName, 'tts');
            if (! $local->waitReady($engineName, 600)) {
                $error = $local->status()[$engineName]['error'] ?? null;
                throw new RuntimeException($error ?? "Timeout ao carregar o modelo {$engineName}.");
            }

            return;
        }

        if (($engineConfig['runtime'] ?? null) === 'omnivoice') {
            // Sidecar dedicado (porta 8767): mesmo contrato de load/status
            $local = app(LocalModelManager::class, [
                'baseUrl' => rtrim((string) config('fishdub.omnivoice_url'), '/'),
            ]);
            $local->load($engineName, 'tts');
            if (! $local->waitReady($engineName, 900)) {
                $error = $local->status()[$engineName]['error'] ?? null;
                throw new RuntimeException($error ?? "Timeout ao carregar o modelo {$engineName}.");
            }

            return;
        }

        $version = ['fish_speech_v1' => 'v1', 'fish_speech_v2' => 'v2'][$engineName] ?? null;
        if ($version === null) {
            return;
        }

        // Defesa contra gerações antigas persistidas com engine desabilitada
        // (enabled=false, ex.: Fish Speech V2 em desenvolvimento): falha com
        // erro claro em vez de subir o servidor dedicado
        if (config("engines.tts.{$engineName}.enabled", true) === false) {
            throw new RuntimeException("Engine {$engineName} está desabilitada no sistema.");
        }

        if (! EnginePaths::fishSpeechInstalled($version)) {
            throw new RuntimeException("Engine {$engineName} não instalada — instale em Configurações → Engines.");
        }

        // O servidor dedicado novo expulsa os demais TTS antes de subir
        $this->eject($engineName);

        $supervisor = app(LocalServerSupervisor::class);
        $supervisor->ensureFishSpeech($version);
        if (! $supervisor->waitFishSpeech($version, 600)) {
            throw new RuntimeException("Timeout ao carregar o modelo {$engineName} (servidor dedicado).");
        }
    }

    /** Label do motor STS padrão do usuário (etapa "aplicar timbre"). */
    public function stsLabel(?User $user): string
    {
        $stsName = app(StsManager::class)->defaultEngine($user);

        return (string) (config("engines.sts.{$stsName}.label") ?? $stsName);
    }
}
