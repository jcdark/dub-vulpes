<?php

namespace App\Services\Music;

use App\Services\LocalServerSupervisor;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Cliente HTTP do ComfyUI headless do módulo de músicas (engine Sing YuE2,
 * porta 8189 — mesmos endpoints do skill /cover): health (/system_stats),
 * submit (/prompt) e poll (/history/{id}). O autostart segue o padrão do
 * Drama3Provider: servidor fora do ar → LocalServerSupervisor sobe
 * (`fish:comfyui`, placa da policy) e a requisição é repetida uma vez.
 *
 * HTTP 400 no /prompt = campos avançados faltando no node — o CORPO da
 * resposta é sempre logado (nunca erro silencioso).
 */
class YuE2Provider
{
    public function name(): string
    {
        return 'yue2';
    }

    /** Estado do servidor com VRAM por placa (null quando fora do ar). */
    public function health(): ?array
    {
        try {
            $response = $this->client()->timeout(5)->connectTimeout(2)->get('/system_stats');
            if (! $response->successful()) {
                return null;
            }

            return $response->json() ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** VRAM livre (MB) da placa que o ComfyUI está usando (checagem pré-geração). */
    public function vramFreeMb(): ?int
    {
        $stats = $this->health();
        $devices = $stats['devices'] ?? [];

        if (! is_array($devices) || $devices === []) {
            return null;
        }

        $vram = $devices[0]['vram_free'] ?? null;
        if (! is_numeric($vram)) {
            return null;
        }

        return (int) round(((float) $vram) / (1024 * 1024));
    }

    /**
     * Submete o workflow (formato API) e devolve o prompt_id.
     *
     * @param  array<string, mixed>  $workflow
     */
    public function submit(array $workflow): string
    {
        $payload = [
            'prompt' => $workflow,
            'client_id' => (string) \Illuminate\Support\Str::uuid(),
        ];

        try {
            $response = $this->client()->timeout(60)->post('/prompt', $payload);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // Servidor fora do ar: tenta subir automaticamente (o EXE não tem
            // terminal) e repete uma única vez quando saudável
            $supervisor = app(LocalServerSupervisor::class);
            $supervisor->ensureComfyui();

            if (! $supervisor->waitComfyui()) {
                throw new RuntimeException(
                    'O servidor ComfyUI não ficou disponível — o início automático falhou. '
                    .'Consulte storage/logs/comfyui.log. ('.$e->getMessage().')',
                );
            }

            try {
                $response = $this->client()->timeout(60)->post('/prompt', $payload);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                throw new RuntimeException('ComfyUI não respondeu ao /prompt: '.$e->getMessage());
            }
        }

        $this->guard($response, 'submit do workflow');

        $promptId = $response->json('prompt_id');
        if (! is_string($promptId) || $promptId === '') {
            throw new RuntimeException('O ComfyUI não devolveu prompt_id: '.mb_substr($response->body(), 0, 500));
        }

        return $promptId;
    }

    /**
     * Entrada do /history/{id} (null quando ainda não existe — workflow na
     * fila). Pronto quando status.completed == true.
     *
     * @return array<string, mixed>|null
     */
    public function result(string $promptId): ?array
    {
        try {
            $response = $this->client()->timeout(30)->get('/history/'.$promptId);
        } catch (\Throwable $e) {
            throw new RuntimeException('Falha ao consultar o histórico do ComfyUI: '.$e->getMessage());
        }

        $this->guard($response, 'consulta do histórico');

        return $response->json($promptId);
    }

    /** Aguarda a conclusão do prompt (poll ~3 s, GUIA §4) — true pronto,
     *  false erro no workflow; lança quando o tempo se esgota. */
    public function awaitResult(string $promptId, ?callable $stage = null): array
    {
        $deadline = time() + 1680; // sobra margem dentro do timeout do job (1800 s)
        $interval = max(1, (int) config('fishdub.comfyui.poll_interval', 3));

        while (time() < $deadline) {
            sleep($interval);
            $stage?->('running');

            $entry = $this->result($promptId);

            if ($entry === null) {
                continue; // ainda na fila
            }

            $status = $entry['status'] ?? [];

            if (($status['status_str'] ?? null) === 'error') {
                throw new RuntimeException(
                    'O workflow do YuE2 terminou com erro: '
                    .mb_substr((string) json_encode($status, JSON_UNESCAPED_UNICODE), 0, 1000),
                );
            }

            if ($status['completed'] ?? false) {
                return $entry;
            }
        }

        throw new RuntimeException('Timeout esperando a geração do YuE2 no ComfyUI (~28 min).');
    }

    /**
     * Arquivos de saída do node informado (lista {subfolder, filename}) —
     * padrão do gera_cover_yue2.py (ARQUIVO[nid]: subfolder/filename).
     *
     * @return array<int, array{filename: string, subfolder: string}>
     */
    public function outputs(array $historyEntry, ?string $nodeId = null): array
    {
        $outputs = $historyEntry['outputs'] ?? [];

        $files = [];
        foreach ($outputs as $nid => $value) {
            if ($nodeId !== null && (string) $nid !== $nodeId) {
                continue;
            }

            foreach ((array) $value as $list) {
                if (! is_array($list)) {
                    continue;
                }
                foreach ($list as $item) {
                    if (is_array($item) && isset($item['filename'])) {
                        $files[] = [
                            'filename' => (string) $item['filename'],
                            'subfolder' => (string) ($item['subfolder'] ?? ''),
                        ];
                    }
                }
            }
        }

        return $files;
    }

    /** Texto de saída de um node (partitura ABC do SheetSage2, node 4). */
    public function textOutput(array $historyEntry, string $nodeId): ?string
    {
        $value = $historyEntry['outputs'][$nodeId] ?? null;
        if (! is_array($value)) {
            return null;
        }

        foreach ($value as $key => $list) {
            if (is_array($list)) {
                foreach ($list as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        return $item;
                    }
                }
            } elseif (is_string($list) && trim($list) !== '') {
                return $list;
            }

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    protected function guard(Response $response, string $what): void
    {
        if ($response->failed()) {
            // HTTP 400 = campos avançados faltando no node — o corpo explica
            Log::warning('ComfyUI falhou no '.$what.': HTTP '.$response->status().' — '.$response->body());

            throw new RuntimeException(
                'O ComfyUI respondeu HTTP '.$response->status().' no '.$what.': '
                .mb_substr($response->body(), 0, 1000),
            );
        }
    }

    protected function client(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('fishdub.comfyui.url'), '/'));
    }
}
