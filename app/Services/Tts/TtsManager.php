<?php

namespace App\Services\Tts;

use App\Models\User;
use App\Services\SettingsRepository;
use App\Support\SettingKeys;
use Closure;
use InvalidArgumentException;

class TtsManager
{
    /** @var array<string, TtsProvider> */
    protected array $resolved = [];

    public function has(string $name): bool
    {
        $config = config("engines.tts.{$name}");

        // Engine registrada E ativa — enabled=false (pendente de
        // desenvolvimento) a tira dos selects e do default do usuário.
        return $config !== null && ($config['enabled'] ?? true) === true;
    }

    /**
     * Resolve a engine: nome explícito → default do usuário (settings) → default da config.
     *
     * @throws InvalidArgumentException quando a engine não está registrada
     */
    public function engine(?string $name = null): TtsProvider
    {
        $name ??= $this->defaultEngine();

        $config = config("engines.tts.{$name}");
        if ($config === null) {
            throw new InvalidArgumentException("Engine TTS desconhecida: {$name}");
        }

        return $this->resolved[$name] ??= $this->build($config['provider']);
    }

    public function defaultEngine(): string
    {
        $user = auth()->user();
        if ($user instanceof User) {
            $setting = app(SettingsRepository::class)->get($user, SettingKeys::DEFAULT_TTS_ENGINE);
            if ($setting !== null && $this->has($setting)) {
                return $setting;
            }
        }

        return (string) config('engines.defaults.tts', 'fish');
    }

    /**
     * Engines registradas com metadados para a UI (dropdown do editor e página
     * de Configurações → Engines). Custo zero de rede: engines locais expõem
     * `configured` a partir do disco (installed) — a saúde real vem do
     * polling /models/status, nunca do render da página.
     *
     * @return array<int, array{id: string, label: string, kind: string, configured: bool, styles: array<string, string>}>
     */
    public function available(?User $user = null): array
    {
        $engines = [];

        foreach (config('engines.tts', []) as $id => $config) {
            if (($config['enabled'] ?? true) === false) {
                continue; // desativada (pendente de desenvolvimento etc.)
            }

            $provider = $this->engine((string) $id);

            $engines[] = [
                'id' => (string) $id,
                'label' => (string) ($config['label'] ?? $id),
                'kind' => (string) ($config['kind'] ?? 'cloud'),
                'configured' => ($config['kind'] ?? 'cloud') === 'local'
                    ? $provider->installed()
                    : $provider->isConfigured($user),
                // auto_install=false: motor local com botão de instalação
                // MANUAL (Fish Speech V1, Drama-3) — a UI mostra o botão
                'auto_install' => (bool) ($config['auto_install'] ?? true),
                'styles' => $provider->styles(),
            ];
        }

        return $engines;
    }

    protected function build(string|Closure $provider): TtsProvider
    {
        $instance = $provider instanceof Closure ? $provider() : app($provider);

        if (! $instance instanceof TtsProvider) {
            throw new InvalidArgumentException('Provider inválido para engine TTS.');
        }

        return $instance;
    }
}
