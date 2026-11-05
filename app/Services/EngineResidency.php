<?php

namespace App\Services;

/**
 * Regra de residência dos motores locais: no máximo 1 TTS + 1 STS em
 * memória. Carregar/usar uma engine de um papel encerra as demais do
 * MESMO papel — registry do sidecar (ai-runner/Seed-VC) ou servidor
 * dedicado (Fish Speech) — sem tocar nas engines do outro papel: um TTS
 * novo não derruba o STS em uso, e vice-versa.
 */
class EngineResidency
{
    public function __construct(protected LocalServerSupervisor $supervisor) {}

    /** Encerra as engines registradas para o papel, exceto a informada. */
    public function enforceSingle(string $role, string $keep): void
    {
        foreach (config("engines.{$role}", []) as $id => $config) {
            $id = (string) $id;

            if ($id === $keep) {
                continue;
            }

            $runtime = $config['runtime'] ?? null;

            if ($runtime === null) {
                // Servidores dedicados: o modelo vive no processo
                if ($id === 'drama3') {
                    $this->supervisor->stopDrama3();

                    continue;
                }

                $version = ['fish_speech_v1' => 'v1', 'fish_speech_v2' => 'v2'][$id] ?? null;
                if ($version !== null) {
                    $this->supervisor->stopFishSpeech($version);
                }

                continue;
            }

            $manager = $this->managerFor($runtime);

            // Serviço fora do ar = nada residente: o unload subiria o
            // serviço à toa (post() tem início automático)
            if (! $manager->healthy()) {
                continue;
            }

            // Descarrega nos dois papéis para zerar o ref-count do registry
            foreach (['tts', 'sts'] as $engineRole) {
                try {
                    $manager->unload($id, $engineRole);
                } catch (EngineUnknownException) {
                    // Runner sem essa engine: nunca esteve residente
                } catch (RunnerUnavailableException) {
                    return;
                }
            }
        }
    }

    protected function managerFor(string $runtime): LocalModelManager
    {
        if ($runtime === 'seedvc') {
            return app(LocalModelManager::class, [
                'baseUrl' => rtrim((string) config('fishdub.seedvc_url'), '/'),
            ]);
        }

        if ($runtime === 'omnivoice') {
            return app(LocalModelManager::class, [
                'baseUrl' => rtrim((string) config('fishdub.omnivoice_url'), '/'),
            ]);
        }

        return app(LocalModelManager::class);
    }
}
