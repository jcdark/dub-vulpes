<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Wrapper HTTP do sidecar ai-runner (`php artisan fish:runner` /
 * `composer runner`). Cobre health, status do Model Registry, load/unload
 * com ref-count por papel e a geração TTS local.
 */
class LocalModelManager
{
    public function __construct(
        protected ?string $baseUrl = null,
    ) {
        $this->baseUrl ??= rtrim((string) config('fishdub.runner_url', 'http://127.0.0.1:8765'), '/');
    }

    /** Manager do sidecar que atende a engine informada no registry
     * (config/engines.php). null = servidor dedicado (Fish Speech) —
     * não é atendido por este wrapper. */
    public static function forEngine(string $role, string $engine): ?static
    {
        $runtime = config("engines.{$role}.{$engine}.runtime");

        if (! is_string($runtime) || $runtime === '') {
            return null;
        }

        $url = match ($runtime) {
            'seedvc' => config('fishdub.seedvc_url'),
            'omnivoice' => config('fishdub.omnivoice_url'),
            default => config('fishdub.runner_url', 'http://127.0.0.1:8765'),
        };

        return new static(rtrim((string) $url, '/'));
    }

    public function healthy(): bool
    {
        try {
            return $this->client()->timeout(2)->connectTimeout(1)->get('/healthz')->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{ok?: bool, device?: string, profile?: mixed} */
    public function health(): array
    {
        try {
            return $this->client()->timeout(5)->get('/healthz')->json() ?? [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string, array{status: string, roles: string[], error: ?string}> */
    public function status(): array
    {
        try {
            // connectTimeout curto: serviço local saudável conecta em
            // milissegundos; com o runner embaixo, cada 1s a menos aqui
            // sai direto do tempo de resposta do dashboard/TTS.
            return $this->client()->timeout(10)->connectTimeout(1)->get('/models/status')->json() ?? [];
        } catch (ConnectionException $e) {
            $this->connectionError($e);
        }
    }

    /**
     * @param  int|null  $bootTimeout  Espera máxima pelo boot do serviço na
     *      retomada automática (segundos). Endpoints HTTP interativos passam
     *      um valor curto — a request não pode ficar presa esperando o
     *      sidecar subir (na web o PHP do Apache morre no max_execution_time);
     *      geração (queue) usa o default longo (boot_timeout.*).
     */
    public function load(string $engine, string $role = 'tts', ?int $bootTimeout = null): array
    {
        return $this->post('/models/load', ['engine' => $engine, 'role' => $role], $bootTimeout);
    }

    /** @return array{status: string, roles: string[]} */
    public function unload(string $engine, string $role): array
    {
        try {
            return $this->post('/models/unload', ['engine' => $engine, 'role' => $role]);
        } catch (EngineUnknownException) {
            // Runner não conhece a engine = nunca esteve residente: no-op
            return ['status' => 'idle', 'roles' => []];
        } catch (RunnerUnavailableException) {
            // Serviço fora do ar = NADA residente para descarregar. No-op
            // SEM auto-iniciar: o enforceSingle descarrega os demais ao
            // trocar de motor — auto-subir um sidecar só para um unload
            // estourava o max_execution_time da web (p. ex. carregar Fish
            // Speech com o runner caído esperava o boot do runner).
            return ['status' => 'idle', 'roles' => []];
        }
    }

    /** Ids de engines deste registry (runner: engines ai_runner; seedvc:
     *  seed_vc; omnivoice: omnivoice). */
    public function registryEngines(): array
    {
        if ($this->targetsSeedvc()) {
            return ['seed_vc'];
        }

        if ($this->targetsOmnivoice()) {
            return ['omnivoice'];
        }

        $ids = [];
        foreach (['tts', 'sts'] as $role) {
            foreach (config("engines.{$role}", []) as $id => $config) {
                if (($config['runtime'] ?? null) === 'ai_runner') {
                    $ids[] = (string) $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Descarrega todos os modelos deste registry, exceto os informados —
     * carregar um modelo novo libera a VRAM dos anteriores (descarrega nos
     * dois papéis para zerar o ref-count). Serviço fora do ar = nada
     * residente: sai sem tentar subir nada (unload via post() auto-inicia).
     */
    public function unloadOthers(string ...$keep): void
    {
        if (! $this->healthy()) {
            return;
        }

        foreach ($this->registryEngines() as $id) {
            if (in_array($id, $keep, true)) {
                continue;
            }

            foreach (['tts', 'sts'] as $role) {
                try {
                    $this->unload($id, $role);
                } catch (RunnerUnavailableException) {
                    return;
                }
            }
        }
    }

    public function waitReady(string $engine, int $timeout = 600): bool
    {
        $deadline = time() + $timeout;

        do {
            try {
                $status = $this->status()[$engine] ?? [];
            } catch (RunnerUnavailableException) {
                // serviço ainda subindo (início automático): continua o polling
                $status = [];
            }
            $state = $status['status'] ?? null;

            if ($state === 'ready') {
                return true;
            }
            if ($state === 'error') {
                return false;
            }

            sleep(1);
        } while (time() < $deadline);

        return false;
    }

    /**
     * Gera TTS local: o runner escreve o wav em out_path e devolve metadados.
     *
     * @param  array{text: string, reference_path: string, out_path: string, exaggeration?: float, cfg_weight?: float}  $payload
     * @return array{out_path: string, sample_rate: int, duration: float}
     */
    public function tts(array $payload): array
    {
        return $this->generate('/tts', array_merge(['engine' => 'chatterbox'], $payload));
    }

    /**
     * TTS local com engine explícita do mesmo registry (ex.: qwen3_tts).
     *
     * @param  array<string, mixed>  $payload
     * @return array{out_path: string, sample_rate: int, duration: float}
     */
    public function ttsWith(string $engine, array $payload): array
    {
        return $this->generate('/tts', array_merge(['engine' => $engine], $payload));
    }

    /**
     * Voice design local (Qwen3-TTS VoiceDesign): descrição da voz em texto →
     * wav. O runner carrega o modelo na hora e libera a VRAM ao terminar.
     *
     * @param  array{text: string, instruct: string, language?: string, out_path: string}  $payload
     * @return array{out_path: string, sample_rate: int, duration: float}
     */
    public function voiceDesign(array $payload): array
    {
        return $this->generate('/voice-design', $payload);
    }

    /**
     * Converte o timbre do áudio (STS): o runner escreve o wav em out_path.
     *
     * @param  array{audio_path: string, reference_path: string, out_path: string}  $payload
     * @return array{out_path: string, sample_rate: int, duration: float}
     */
    public function sts(array $payload): array
    {
        return $this->generate('/sts', array_merge(['engine' => 'chatterbox_vc'], $payload));
    }

    /**
     * STS genérico: posta /sts no sidecar desta instância (a baseUrl define o
     * alvo — ai-runner para ChatterboxVC, sidecar seedvc para Seed-VC V2).
     *
     * @param  array<string, mixed>  $payload
     * @return array{out_path: string, sample_rate: int, duration: float}
     */
    public function convert(array $payload): array
    {
        return $this->generate('/sts', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function generate(string $path, array $payload): array
    {
        try {
            $response = $this->client()->timeout(900)->post($path, $payload);
        } catch (ConnectionException $e) {
            $response = $this->retryAfterAutoStart($path, $payload, $e);
        }

        $this->guard($response);

        return $response->json() ?? [];
    }

    protected function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)->acceptJson();
    }

    /** @return array<string, mixed> */
    protected function post(string $path, array $data, ?int $bootTimeout = null): array
    {
        try {
            $response = $this->client()->timeout(30)->post($path, $data);
        } catch (ConnectionException $e) {
            $response = $this->retryAfterAutoStart($path, $data, $e, $bootTimeout);
        }

        $this->guard($response);

        return $response->json() ?? [];
    }

    /**
     * Serviço caiu no meio do caminho: dispara o início automático
     * (ai-runner ou sidecar Seed-VC, conforme a baseUrl desta instância),
     * aguarda ficar saudável e repete a chamada uma única vez.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function retryAfterAutoStart(string $path, array $payload, ConnectionException $e, ?int $bootTimeout = null): Response
    {
        $supervisor = app(LocalServerSupervisor::class);

        if ($this->targetsSeedvc()) {
            $supervisor->ensureSeedvc();
            $supervisor->waitSeedvc($bootTimeout);
        } elseif ($this->targetsOmnivoice()) {
            $supervisor->ensureOmnivoice();
            $supervisor->waitOmnivoice($bootTimeout);
        } else {
            $supervisor->ensureRunner();
            $supervisor->waitRunner($bootTimeout);
        }

        try {
            return $this->client()->timeout(900)->post($path, $payload);
        } catch (ConnectionException $e) {
            $this->connectionError($e);
        }
    }

    protected function targetsSeedvc(): bool
    {
        return rtrim((string) config('fishdub.seedvc_url'), '/') === $this->baseUrl;
    }

    protected function targetsOmnivoice(): bool
    {
        return rtrim((string) config('fishdub.omnivoice_url'), '/') === $this->baseUrl;
    }

    protected function guard(Response $response): void
    {
        if ($response->status() === 404) {
            throw new EngineUnknownException('Engine local desconhecida no runner.');
        }

        if ($response->serverError()) {
            $detail = $response->json('detail') ?? mb_substr($response->body(), 0, 500);
            throw new RuntimeException('ai-runner: '.(is_string($detail) ? $detail : json_encode($detail)));
        }

        if ($response->failed()) {
            throw new RuntimeException('ai-runner respondeu HTTP '.$response->status().'.');
        }
    }

    protected function connectionError(ConnectionException $e): never
    {
        throw new RunnerUnavailableException(
            'Serviço local ('.parse_url((string) $this->baseUrl, PHP_URL_HOST).':'
            .parse_url((string) $this->baseUrl, PHP_URL_PORT).') indisponível — o início '
            .'automático falhou. Consulte storage/logs/runner.log e storage/logs/seedvc.log. '
            .'('.$e->getMessage().')',
        );
    }
}
