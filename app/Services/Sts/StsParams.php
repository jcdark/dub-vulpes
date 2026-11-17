<?php

namespace App\Services\Sts;

use App\Models\User;
use App\Services\SettingsRepository;
use App\Support\SettingKeys;

/**
 * Calibração de inferência STS por usuário (pedido do dono, 16/11/2026):
 * o modal Voz de referência expõe sliders dos parâmetros de CADA engine
 * (Seed-VC V2 × Chatterbox VC — knobs declarados no param_schema de
 * config/engines.php) e a última configuração usada fica sempre guardada.
 *
 * Camadas: config('engines.sts.<engine>.params') é o PADRÃO; o usuário
 * salva overrides por cima (somente chaves do schema, com clamp nos
 * limites min/max). O valor efetivo = config + overrides. stream_output
 * (Seed-VC) NUNCA é exposto nem sobrescrito — o wrapper do upstream só
 * entrega áudio com true.
 */
class StsParams
{
    public function __construct(
        private readonly SettingsRepository $settings,
    ) {}

    /** Schema declarativo da engine (UI: sliders). [] = engine sem knobs. */
    public function schema(string $engine): array
    {
        $schema = (array) config("engines.sts.{$engine}.param_schema", []);

        return array_values(array_filter($schema, fn ($entry) => isset($entry['key'])));
    }

    /**
     * Overrides salvos do usuário para a engine (somente chaves do schema).
     *
     * @return array<string, int|float>
     */
    public function overrides(?User $user, string $engine): array
    {
        if ($user === null) {
            return [];
        }

        $raw = json_decode(
            (string) $this->settings->get($user, SettingKeys::STS_PARAMS, '{}'),
            true,
        );

        $saved = is_array($raw) ? (array) ($raw[$engine] ?? []) : [];

        return $this->sanitize($engine, $saved);
    }

    /**
     * Parâmetros EFETIVOS da engine: padrão da config + overrides do usuário.
     * É o bloco que os providers espalham no payload do runner.
     *
     * @return array<string, mixed>
     */
    public function effective(?User $user, string $engine): array
    {
        $params = (array) config("engines.sts.{$engine}.params", []);

        // stream_output fica travado em true (contrato do wrapper do Seed-VC):
        // entra por último e ignora qualquer override
        $locked = $params['stream_output'] ?? null;
        unset($params['stream_output']);

        $params = [...$params, ...$this->overrides($user, $engine)];

        if ($locked !== null) {
            $params['stream_output'] = $locked;
        }

        return $params;
    }

    /** Valores do usuário para a UI (null = usar o padrão da config). */
    public function forUi(User $user): array
    {
        $engines = [];

        foreach (config('engines.sts', []) as $id => $config) {
            $overrides = $this->overrides($user, (string) $id);

            $engines[(string) $id] = [
                'label' => (string) ($config['label'] ?? $id),
                'schema' => $this->schema((string) $id),
                'defaults' => $this->visibleDefaults((string) $id),
                'overrides' => $overrides,
                'params' => $this->effective($user, (string) $id),
            ];
        }

        return $engines;
    }

    /**
     * Padrão da config SEM os campos técnicos (stream_output): é o que a UI
     * mostra como valor de referência ao lado de cada slider.
     *
     * @return array<string, int|float>
     */
    public function visibleDefaults(string $engine): array
    {
        $params = (array) config("engines.sts.{$engine}.params", []);
        unset($params['stream_output']);

        $keys = array_column($this->schema($engine), 'key');

        return array_intersect_key($params, array_flip($keys));
    }

    /**
     * Salva overrides de UMA engine (valida contra o schema e faz clamp nos
     * limites) — o chamador recebe o estado normalizado para devolver à UI.
     * Salvar vazio/remove é tratado por reset().
     *
     * @param  array<string, mixed>  $params
     * @return array<string, int|float>
     */
    public function save(User $user, string $engine, array $params): array
    {
        $sanitized = $this->sanitize($engine, $params);

        $raw = json_decode(
            (string) $this->settings->get($user, SettingKeys::STS_PARAMS, '{}'),
            true,
        );
        $all = is_array($raw) ? $raw : [];
        $all[$engine] = $sanitized;

        $this->settings->set($user, SettingKeys::STS_PARAMS, json_encode($all));

        return $sanitized;
    }

    /** Limpa os overrides da engine (voltar ao padrão da config). */
    public function reset(User $user, string $engine): void
    {
        $raw = json_decode(
            (string) $this->settings->get($user, SettingKeys::STS_PARAMS, '{}'),
            true,
        );
        $all = is_array($raw) ? $raw : [];
        unset($all[$engine]);

        $this->settings->set(
            $user,
            SettingKeys::STS_PARAMS,
            $all === [] ? null : json_encode($all),
        );
    }

    /**
     * Filtra o input contra o schema da engine: só chaves declaradas,
     * tipo coerçido e clamp nos limites min/max (o slider da UI já
     * limita, mas o endpoint não confia no cliente).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, int|float>
     */
    private function sanitize(string $engine, array $params): array
    {
        $sanitized = [];

        foreach ($this->schema($engine) as $entry) {
            $key = (string) $entry['key'];
            if (! array_key_exists($key, $params) || $params[$key] === null || $params[$key] === '') {
                continue;
            }

            $value = ($entry['type'] ?? 'float') === 'int'
                ? (int) $params[$key]
                : (float) $params[$key];

            $sanitized[$key] = max($entry['min'], min($entry['max'], $value));
        }

        return $sanitized;
    }
}
