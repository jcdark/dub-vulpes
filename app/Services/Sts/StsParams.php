<?php

namespace App\Services\Sts;

use App\Models\ReferenceVoice;
use App\Models\ReferenceVoiceStsParam;

/**
 * Calibração de inferência STS ATRELADA À VOZ DE REFERÊNCIA (regra do dono,
 * 16/11/2026): o modal Voz de referência expõe sliders dos parâmetros de
 * CADA engine (Seed-VC V2 × Chatterbox VC — knobs declarados no
 * param_schema de config/engines.php) e cada voz guarda a própria
 * configuração por motor, na tabela reference_voice_sts_params — se outro
 * modelo entrar no catálogo, já é atendido.
 *
 * Camadas: config('engines.sts.<engine>.params') é o PADRÃO; a voz salva
 * overrides por cima (somente chaves do schema, com clamp nos limites
 * min/max). O valor efetivo = config + overrides da voz. stream_output
 * (Seed-VC) NUNCA é exposto nem sobrescrito — o wrapper do upstream só
 * entrega áudio com true.
 */
class StsParams
{
    /** Schema declarativo da engine (UI: sliders). [] = engine sem knobs. */
    public function schema(string $engine): array
    {
        $schema = (array) config("engines.sts.{$engine}.param_schema", []);

        return array_values(array_filter($schema, fn ($entry) => isset($entry['key'])));
    }

    /**
     * Overrides salvos NA VOZ para a engine (somente chaves do schema).
     *
     * @return array<string, int|float>
     */
    public function overrides(?ReferenceVoice $reference, string $engine): array
    {
        if ($reference === null) {
            return [];
        }

        $row = ReferenceVoiceStsParam::query()
            ->where('reference_voice_id', $reference->id)
            ->where('engine', $engine)
            ->first();

        return $row !== null ? $this->sanitize($engine, (array) $row->params) : [];
    }

    /**
     * Parâmetros EFETIVOS da engine: padrão da config + overrides da voz.
     * É o bloco que os providers espalham no payload do runner.
     *
     * @return array<string, mixed>
     */
    public function effective(?ReferenceVoice $reference, string $engine): array
    {
        $params = (array) config("engines.sts.{$engine}.params", []);

        // stream_output fica travado em true (contrato do wrapper do Seed-VC):
        // entra por último e ignora qualquer override
        $locked = $params['stream_output'] ?? null;
        unset($params['stream_output']);

        $params = [...$params, ...$this->overrides($reference, $engine)];

        if ($locked !== null) {
            $params['stream_output'] = $locked;
        }

        return $params;
    }

    /** Estado completo da voz para a UI: metadados + valores por engine. */
    public function forReference(ReferenceVoice $reference): array
    {
        $engines = [];

        foreach (config('engines.sts', []) as $id => $config) {
            $engine = (string) $id;

            $engines[$engine] = [
                'label' => (string) ($config['label'] ?? $id),
                'schema' => $this->schema($engine),
                'defaults' => $this->visibleDefaults($engine),
                'overrides' => $this->overrides($reference, $engine),
                'params' => $this->effective($reference, $engine),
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
     * Salva os overrides de UMA engine NA VOZ (upsert; valida contra o
     * schema e faz clamp nos limites) — devolve o estado normalizado.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, int|float>
     */
    public function save(ReferenceVoice $reference, string $engine, array $params): array
    {
        $sanitized = $this->sanitize($engine, $params);

        ReferenceVoiceStsParam::query()->updateOrCreate(
            ['reference_voice_id' => $reference->id, 'engine' => $engine],
            ['params' => $sanitized],
        );

        return $sanitized;
    }

    /** Apaga a configuração da engine na voz (voltar ao padrão da config). */
    public function reset(ReferenceVoice $reference, string $engine): void
    {
        ReferenceVoiceStsParam::query()
            ->where('reference_voice_id', $reference->id)
            ->where('engine', $engine)
            ->delete();
    }

    /**
     * Sanitiza params avulsos contra o schema da engine SEM tocar na tabela
     * de calibração — usado pelo Voice Lab (Modificação de Voz), cuja
     * configuração é efêmera: a tela não persiste nada (regra do dono,
     * 18/11/2026). Mesmo filtro de sanitize: só chaves do schema, tipo
     * coerçido e clamp nos limites min/max.
     */
    public function sanitizeFor(string $engine, array $params): array
    {
        return $this->sanitize($engine, $params);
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
