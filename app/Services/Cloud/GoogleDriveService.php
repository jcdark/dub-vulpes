<?php

namespace App\Services\Cloud;

use App\Models\User;
use App\Services\SettingsRepository;
use App\Support\SettingKeys;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Drive via REST puro (Http do Laravel — mesmo padrão do
 * ElevenLabsClient, sem dependência nova de composer). O token do usuário
 * (access + refresh) fica CIFRADO na tabela settings; o access token é
 * renovado com o refresh quando expira.
 *
 * Configuração (docs/GOOGLE_DRIVE_SETUP.md): GOOGLE_CLIENT_ID /
 * GOOGLE_CLIENT_SECRET no .env, criados no Google Cloud Console (OAuth
 * "Aplicativo da Web" com o redirect autorizado = rota cloud.google.callback).
 * Escopo configurável em GOOGLE_DRIVE_SCOPE — default
 * https://www.googleapis.com/auth/drive (ler/criar/alterar/apagar arquivos e
 * pastas, como pedido); a alternativa de menor privilégio é
 * https://www.googleapis.com/auth/drive.file (só arquivos criados pelo app).
 */
class GoogleDriveService
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const DRIVE_API = 'https://www.googleapis.com/drive/v3';

    public const FOLDER_MIME = 'application/vnd.google-apps.folder';

    public function __construct(protected SettingsRepository $settings) {}

    /** Credenciais OAuth do app presentes no .env? */
    public static function configured(): bool
    {
        return (bool) config('services.google.client_id')
            && (bool) config('services.google.client_secret');
    }

    public static function scope(): string
    {
        return (string) config('services.google.drive_scope', 'https://www.googleapis.com/auth/drive');
    }

    /** URL do consentimento (access_type=offline → refresh_token). */
    public function authUrl(string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => (string) config('services.google.client_id'),
            'redirect_uri' => route('cloud.google.callback'),
            'response_type' => 'code',
            'scope' => self::scope(),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    public function hasToken(User $user): bool
    {
        return $this->tokenPayload($user) !== null;
    }

    /** @return array{access_token?: string, refresh_token?: string, expires_at?: int}|null */
    public function tokenPayload(User $user): ?array
    {
        $raw = $this->settings->get($user, SettingKeys::GOOGLE_DRIVE_TOKEN);
        if ($raw === null) {
            return null;
        }

        $data = json_decode((string) $raw, true);

        return is_array($data) ? $data : null;
    }

    public function storeToken(User $user, array $payload): void
    {
        $this->settings->set($user, SettingKeys::GOOGLE_DRIVE_TOKEN, json_encode($payload));
    }

    /**
     * Access token válido, renovando com o refresh token quando expirado
     * (o Google não devolve refresh_token num refresh — preserva o atual).
     */
    public function accessToken(User $user): string
    {
        $payload = $this->tokenPayload($user);
        if ($payload === null) {
            throw new RuntimeException('Conta Google não conectada.');
        }

        if (! empty($payload['access_token']) && ($payload['expires_at'] ?? 0) > time() + 60) {
            return $payload['access_token'];
        }

        if (empty($payload['refresh_token'])) {
            throw new RuntimeException('Token sem refresh_token — reconecte a conta Google.');
        }

        $response = Http::asForm()->timeout(15)->post(self::TOKEN_URL, [
            'client_id' => (string) config('services.google.client_id'),
            'client_secret' => (string) config('services.google.client_secret'),
            'refresh_token' => $payload['refresh_token'],
            'grant_type' => 'refresh_token',
        ]);

        if ($response->failed() || empty($response->json('access_token'))) {
            throw new RuntimeException('Falha ao renovar o token do Google.');
        }

        $payload['access_token'] = $response->json('access_token');
        $payload['expires_at'] = time() + (int) $response->json('expires_in', 3600);
        if (! empty($response->json('refresh_token'))) {
            $payload['refresh_token'] = $response->json('refresh_token');
        }
        $this->storeToken($user, $payload);

        return (string) $payload['access_token'];
    }

    /** Troca o ?code= do consentimento pelos tokens e guarda cifrado. */
    public function exchangeCode(User $user, string $code): void
    {
        $response = Http::asForm()->timeout(15)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => (string) config('services.google.client_id'),
            'client_secret' => (string) config('services.google.client_secret'),
            'redirect_uri' => route('cloud.google.callback'),
            'grant_type' => 'authorization_code',
        ]);

        if ($response->failed() || empty($response->json('access_token'))) {
            throw new RuntimeException('Falha na troca do código OAuth do Google.');
        }

        $this->storeToken($user, [
            'access_token' => $response->json('access_token'),
            'refresh_token' => $response->json('refresh_token'),
            'expires_at' => time() + (int) $response->json('expires_in', 3600),
        ]);
    }

    /** Acha a pasta pelo nome (dentro do pai, fora da lixeira) ou cria. */
    public function ensureFolder(User $user, string $name, ?string $parentId = null): string
    {
        $token = $this->accessToken($user);
        $escaped = str_replace("'", "\\'", $name);
        $query = "name = '{$escaped}' and mimeType = '".self::FOLDER_MIME."' and trashed = false";
        if ($parentId !== null) {
            $query .= " and '{$parentId}' in parents";
        }

        $search = Http::withToken($token)->timeout(15)->get(self::DRIVE_API.'/files', [
            'q' => $query,
            'fields' => 'files(id, name)',
            'pageSize' => 1,
        ]);

        if ($search->failed()) {
            throw new RuntimeException('Falha ao consultar pastas no Google Drive.');
        }

        $found = $search->json('files.0.id');
        if (is_string($found) && $found !== '') {
            return $found;
        }

        $created = Http::withToken($token)->timeout(15)->post(self::DRIVE_API.'/files', array_filter([
            'name' => $name,
            'mimeType' => self::FOLDER_MIME,
            'parents' => $parentId !== null ? [$parentId] : null,
        ]));

        if ($created->failed() || ! is_string($created->json('id'))) {
            throw new RuntimeException('Falha ao criar a pasta no Google Drive.');
        }

        return (string) $created->json('id');
    }
}
