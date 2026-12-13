<?php

namespace App\Services;

use App\Services\Engines\EngineCredentials;
use RuntimeException;

class FishAudioApi
{
    public function __construct(
        protected string $apiKey,
        protected string $baseUrl,
        protected bool $verifySsl = true,
        protected ?string $caBundle = null,
        protected ?string $model = null,
    ) {}

    public static function make(?string $apiKey = null, ?string $model = null): self
    {
        // Decisão do dono (10/09/2026): fish usa apenas a chave salva na
        // aplicação (setting do usuário) — a FISH_API_KEY do .env é ignorada.
        $apiKey ??= app(EngineCredentials::class)->resolve(auth()->user(), 'fish');

        return new static(
            $apiKey ?? '',
            config('fish.base_url'),
            (bool) config('fish.verify_ssl', true),
            config('fish.ca_bundle'),
            $model,
        );
    }

    protected function modelHeader(): string
    {
        // O modelo do usuário (setting fish_model) prevalece; o default cai
        // no enum oficial da API (minúsculas)
        return 'model: '.self::normalizeModel($this->model);
    }

    /**
     * Modelo efetivo: o valor salvo pelo usuário quando AINDA existe na
     * whitelist do config; qualquer outra coisa (null ou valor aposentado
     * pela Fish — ex.: s2.1-pro-free, que saiu quando o S3-Pro entrou em
     * 12/2026) volta para o default do config. Um ID morto no header faria
     * a API cair no default DELA em silêncio.
     */
    public static function normalizeModel(?string $model): string
    {
        $default = (string) config('fish.model', 's2.1-pro');
        $allowed = array_keys((array) config('fish.models', []));

        return $model !== null && in_array($model, $allowed, true) ? $model : $default;
    }

    /**
     * Generate candidate voices from a prompt (voice design).
     *
     * @param  array{instruction: string, reference_text?: ?string, language?: ?string, n?: int, speed?: float, num_step?: int, guidance_scale?: float, instruct_guidance_scale?: float, seed?: ?int}  $fields
     */
    public function voiceDesign(array $fields): array
    {
        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => $this->baseUrl.'/v1/voice-design',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($fields),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$this->apiKey,
                'Content-Type: application/json',
                'model: voice-design-1',
            ],
        ] + $this->sslOptions());

        $response = curl_exec($curl);
        $err = curl_error($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($err) {
            throw new RuntimeException('Fish Audio API error: '.$err);
        }
        if ($status >= 400) {
            throwHttpError($status, $response);
        }

        return json_decode((string) $response, true) ?? [];
    }

    /**
     * List models (voices) from Fish Audio.
     *
     * @param  array{page_size?: int, page_number?: int, sort_by?: string, title?: string, tag?: string, language?: string, self?: bool}  $params
     */
    public function listModels(array $params = []): array
    {
        $allowed = ['page_size', 'page_number', 'sort_by', 'title', 'tag', 'language', 'self', 'author_id', 'title_language'];
        $query = array_filter(
            array_intersect_key($params, array_flip($allowed)),
            fn ($value) => $value !== null && $value !== '',
        );

        $response = $this->request('GET', '/model', $query);

        return json_decode($response, true) ?? [];
    }

    public function getModel(string $id): array
    {
        $response = $this->request('GET', '/model/'.$id);

        return json_decode($response, true) ?? [];
    }

    /**
     * Update a voice model (title, description, visibility, cover, tags).
     *
     * @param  array{title?: string, description?: string, cover_image?: string, visibility?: string, tags?: string[]}  $fields
     */
    public function updateModel(string $id, array $fields): array
    {
        $response = $this->request('PATCH', '/model/'.$id, [], $fields);

        return json_decode($response, true) ?? [];
    }

    public function deleteModel(string $id): void
    {
        $this->request('DELETE', '/model/'.$id);
    }

    /**
     * Create a voice model (clone) from uploaded audio files.
     *
     * @param  array{title?: string, description?: string, visibility?: string, tags?: string[], texts?: string[], enhance_audio_quality?: bool, generate_sample?: bool}  $fields
     * @param  array<int, array{name: string, path: string, mime: string}>  $voices  1-20 audio files
     * @param  array{name: string, path: string, mime: string}|null  $coverImage
     */
    public function createModel(array $fields, array $voices, ?array $coverImage = null): array
    {
        $parts = [
            ['name' => 'type', 'value' => 'tts'],
            ['name' => 'title', 'value' => (string) ($fields['title'] ?? '')],
            ['name' => 'train_mode', 'value' => 'fast'],
            ['name' => 'visibility', 'value' => (string) ($fields['visibility'] ?? 'public')],
            ['name' => 'enhance_audio_quality', 'value' => ! empty($fields['enhance_audio_quality']) ? 'true' : 'false'],
            ['name' => 'generate_sample', 'value' => ! empty($fields['generate_sample']) ? 'true' : 'false'],
        ];
        if (! empty($fields['description'])) {
            $parts[] = ['name' => 'description', 'value' => (string) $fields['description']];
        }
        foreach ($fields['tags'] ?? [] as $tag) {
            $parts[] = ['name' => 'tags', 'value' => (string) $tag];
        }
        foreach ($fields['texts'] ?? [] as $text) {
            $parts[] = ['name' => 'texts', 'value' => (string) $text];
        }
        foreach ($voices as $voice) {
            $parts[] = ['name' => 'voices', 'value' => $voice, 'file' => true];
        }
        if ($coverImage) {
            $parts[] = ['name' => 'cover_image', 'value' => $coverImage, 'file' => true];
        }

        $response = $this->requestMultipart('POST', '/model', $parts);

        return json_decode($response, true) ?? [];
    }

    /**
     * Erros HTTP da API. O 403 "api_key_scope_forbidden" virou o caso comum
     * desde que a Fish passou a exigir ESCOPOS por chave de API (12/2026):
     * clonar/editar voz precisa de models:write, e chaves scoped criadas sem
     * ele recebem este erro. Traduz para o conserto real (recriar a chave
     * com o escopo) em vez de cuspir o JSON cru na tela do Clonar Voz.
     */
    private function throwHttpError(int $status, string $response): never
    {
        if ($status === 403 && str_contains($response, 'api_key_scope_forbidden')) {
            $scope = preg_match('/"required_scope"\s*:\s*"([^"]+)"/', $response, $m)
                ? $m[1]
                : 'models.write';

            throw new RuntimeException(
                "A chave da Fish Audio não tem o escopo \"{$scope}\" (a Fish agora usa chaves com escopos; clonar/editar voz exige models:write). "
                .'Crie uma nova chave em fish.audio → API Keys marcando o escopo models.write e reconecte em Configurações → Engines. '
                ."[API: {$response}]",
            );
        }

        throw new RuntimeException("Fish Audio API returned HTTP {$status}: {$response}");
    }

    protected function request(string $method, string $path, array $query = [], ?array $json = null): string
    {
        $url = $this->baseUrl.$path;
        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$this->apiKey,
                'Content-Type: application/json',
                $this->modelHeader(),
            ],
        ] + ($json !== null ? [CURLOPT_POSTFIELDS => json_encode($json)] : []) + $this->sslOptions());

        $response = curl_exec($curl);
        $err = curl_error($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);

        if ($err) {
            throw new RuntimeException('Fish Audio API error: '.$err);
        }

        if ($status >= 400) {
            throwHttpError($status, $response);
        }

        return $response === false ? '' : $response;
    }

    /**
     * @param  array<int, array{name: string, value: string|array{name: string, path: string, mime: string}, file?: bool}>  $parts
     */
    protected function requestMultipart(string $method, string $path, array $parts): string
    {
        $boundary = '----FishAudioBoundary'.bin2hex(random_bytes(8));
        $body = '';
        foreach ($parts as $part) {
            $body .= "--{$boundary}\r\n";
            if (! empty($part['file'])) {
                $file = $part['value'];
                $content = file_get_contents($file['path']);
                if ($content === false) {
                    throw new RuntimeException("Fish Audio API error: cannot read file {$file['path']}");
                }
                $body .= "Content-Disposition: form-data; name=\"{$part['name']}\"; filename=\"{$file['name']}\"\r\n";
                $body .= "Content-Type: {$file['mime']}\r\n\r\n";
                $body .= $content."\r\n";
            } else {
                $body .= "Content-Disposition: form-data; name=\"{$part['name']}\"\r\n\r\n";
                $body .= $part['value']."\r\n";
            }
        }
        $body .= "--{$boundary}--\r\n";

        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => $this->baseUrl.$path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$this->apiKey,
                'Content-Type: multipart/form-data; boundary='.$boundary,
                $this->modelHeader(),
            ],
        ] + $this->sslOptions());

        $response = curl_exec($curl);
        $err = curl_error($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($err) {
            throw new RuntimeException('Fish Audio API error: '.$err);
        }
        if ($status >= 400) {
            throwHttpError($status, $response);
        }

        return $response === false ? '' : $response;
    }

    /**
     * @return array<int, bool|string>
     */
    protected function sslOptions(): array
    {
        // Só aponta o CAINFO se o arquivo existir: um FISH_CA_BUNDLE velho
        // (arquivo apagado/reinstalação) derruba a chamada inteira com
        // "error setting certificate file" — sem o guard, nem o fallback
        // do curl.cainfo do php.ini é usado.
        if ($this->caBundle && is_file($this->caBundle)) {
            return [CURLOPT_CAINFO => $this->caBundle];
        }

        return [];
    }
}
