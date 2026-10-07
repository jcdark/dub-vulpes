<?php

namespace App\Jobs;

use App\Services\EngineResidency;
use App\Services\LocalModelManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Carga de modelo do registry (ai-runner/Seed-VC/OmniVoice) FORA do contexto
 * HTTP — mesmo desenho do BootDedicatedServer (Fish Speech): o usuário clica
 * em Carregar, a request grava o estado 'loading' no Cache, despacha este job
 * e devolve o card na hora; o worker (queue) sobe o serviço, espera o boot com
 * o timeout longo e carrega os pesos. O polling do card acompanha pelo
 * /models/status até o 'ready'.
 *
 * O tempo inteiro vive aqui: espera de boot (240–900 s) mais a carga em si
 * (download HF na primeira vez + pesos na VRAM) passam de 10 min — coisa que
 * nenhuma request sobrevive (max_execution_time do Apache na web; fatal de
 * wall clock no Windows).
 */
class LoadLocalModel implements ShouldQueue
{
    use Queueable;

    /** A carga pode levar dezenas de minutos (download + pesos); o worker do
     * desktop sobe com --timeout=3600, então há folga aqui dentro. */
    public int $timeout = 2700;

    public int $tries = 1;

    /** TTL do estado 'loading' no Cache: se o worker morrer no meio, o card
     * volta sozinho para o estado normal (down) em vez de girar eternamente. */
    public const LOADING_TTL_MINUTES = 30;

    /** Erro da última tentativa fica visível no card por este período. */
    public const ERROR_TTL_MINUTES = 15;

    public static function loadingKey(string $role, string $engine): string
    {
        return "fishdub.models.loading.{$role}.{$engine}";
    }

    public static function errorKey(string $role, string $engine): string
    {
        return "fishdub.models.load_error.{$role}.{$engine}";
    }

    public function __construct(
        protected string $engine,
        protected string $role,
    ) {
        //
    }

    public function handle(): void
    {
        $store = Cache::store('database');
        $loadingKey = self::loadingKey($this->role, $this->engine);
        $errorKey = self::errorKey($this->role, $this->engine);

        try {
            $manager = LocalModelManager::forEngine($this->role, $this->engine);

            // Registry sem runtime declarado (registry mudou sob nós): nada a
            // fazer — limpa o estado e sai
            if ($manager === null) {
                return;
            }

            // Regra de residência (1 TTS + 1 STS) também vale fora da request:
            // o modelo novo expulsa os demais do mesmo papel
            app(EngineResidency::class)->enforceSingle($this->role, $this->engine);

            $manager->load($this->engine, $this->role);

            $store->forget($errorKey);
        } catch (Throwable $e) {
            // Falha fica visível no card (status 'error') em vez de sumir no
            // log — o usuário tenta de novo pelo próprio botão Carregar
            $store->put($errorKey, [
                'message' => $e->getMessage(),
                'failed_at' => now()->timestamp,
            ], now()->addMinutes(self::ERROR_TTL_MINUTES));

            throw $e;
        } finally {
            $store->forget($loadingKey);
        }
    }

    public function engine(): string
    {
        return $this->engine;
    }

    public function role(): string
    {
        return $this->role;
    }
}
