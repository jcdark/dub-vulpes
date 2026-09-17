<?php

namespace App\Services\Sts;

use App\Models\User;
use App\Services\SettingsRepository;
use App\Support\SettingKeys;
use Closure;
use InvalidArgumentException;

class StsManager
{
    /** @var array<string, StsProvider> */
    protected array $resolved = [];

    public function has(string $name): bool
    {
        return config("engines.sts.{$name}") !== null;
    }

    /**
     * Resolve a engine STS: nome explícito → default do usuário (settings,
     * ex.: Seed-VC V2 × ChatterboxVC) → default da config.
     *
     * @throws InvalidArgumentException quando a engine não está registrada
     */
    public function engine(?string $name = null, ?User $user = null): StsProvider
    {
        $name ??= $this->defaultEngine($user);

        $config = config("engines.sts.{$name}");
        if ($config === null) {
            throw new InvalidArgumentException("Engine STS desconhecida: {$name}");
        }

        return $this->resolved[$name] ??= $this->build($config['provider']);
    }

    public function defaultEngine(?User $user = null): string
    {
        if ($user !== null) {
            $setting = app(SettingsRepository::class)->get($user, SettingKeys::DEFAULT_STS_ENGINE);
            if ($setting !== null && $this->has($setting)) {
                return $setting;
            }
        }

        return (string) config('engines.defaults.sts', 'chatterbox_vc');
    }

    /**
     * Engines STS registradas com metadados para a UI (seletor do motor de
     * conversão de timbre nas Configurações → Engines). Sem rede: `configured`
     * reflete a instalação em disco; a saúde vem do polling /models/status.
     *
     * @return array<int, array{id: string, label: string, kind: string, configured: bool}>
     */
    public function available(?User $user = null): array
    {
        $engines = [];

        foreach (config('engines.sts', []) as $id => $config) {
            $provider = $this->engine((string) $id);

            $engines[] = [
                'id' => (string) $id,
                'label' => (string) ($config['label'] ?? $id),
                'kind' => (string) ($config['kind'] ?? 'local'),
                'configured' => $provider->installed(),
            ];
        }

        return $engines;
    }

    protected function build(string|Closure $provider): StsProvider
    {
        $instance = $provider instanceof Closure ? $provider() : app($provider);

        if (! $instance instanceof StsProvider) {
            throw new InvalidArgumentException('Provider inválido para engine STS.');
        }

        return $instance;
    }
}
