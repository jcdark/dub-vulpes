<?php

namespace App\Console\Commands;

use App\Support\EnginePaths;
use App\Support\EnginesInstallStatus;
use App\Support\HfToken;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Instala automaticamente TODOS os motores locais pendentes (Seed-VC V2 e
 * Fish Speech V1/V2), em sequência, escrevendo o passo a passo em
 * storage/app/local-engines/install-status.json para a tela de Configurações
 * → Engines acompanhar. Roda destacado (spawn do LocalServerSupervisor) —
 * pode levar horas (pesos V2 ~16 GB).
 */
class FishEnginesInstallAllCommand extends Command
{
    protected $signature = 'fish:engines:install-all';

    protected $description = 'Instala automaticamente os motores locais pendentes (Seed-VC, Fish Speech V1/V2)';

    /** @var array<string, mixed> payload corrente do status (engines inclusos) */
    protected array $payload = [];

    public function handle(): int
    {
        $plan = $this->plan();

        if ($plan === []) {
            EnginesInstallStatus::write(['status' => 'done', 'engines' => []]);
            $this->info('Nenhum motor pendente — tudo já instalado.');

            return self::SUCCESS;
        }

        $this->payload = [
            'status' => 'running',
            'engines' => array_map(fn (array $entry): array => [
                'key' => $entry['key'],
                'label' => $entry['label'],
                'weights' => $entry['weights'],
                'state' => 'pending',
                'step' => null,
                'log' => null,
                'error' => null,
            ], $plan),
        ];
        $this->persist();

        $anyError = false;
        foreach ($plan as $index => $entry) {
            $this->payload['engines'][$index]['state'] = 'running';
            $this->persist();

            $this->info('Instalando '.$entry['label'].'…');
            $ok = $this->runInstaller($entry, $index);

            $this->payload['engines'][$index]['state'] = $ok ? 'done' : 'error';
            if (! $ok) {
                $anyError = true;
                $this->payload['engines'][$index]['error'] ??= 'Falha na instalação — consulte storage/logs/engines-install.log.';
            }
            $this->persist();
        }

        $this->payload['status'] = $anyError ? 'failed' : 'done';
        $this->persist();
        $this->info($anyError ? 'Instalação concluída com erros.' : 'Instalação concluída.');

        return $anyError ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Motores pendentes, na ordem de instalação (Seed-VC primeiro — é o mais
     * rápido; Fish Speech com os pesos que faltam numa passada só).
     *
     * @return array<int, array{key: string, label: string, weights: array<int, string>, args: array<int, string>}>
     */
    public function plan(): array
    {
        $plan = [];

        if (! EnginePaths::seedVcInstalled()) {
            $plan[] = [
                'key' => 'seed_vc',
                'label' => 'Seed-VC V2',
                'weights' => [],
                'args' => ['--install', 'seed-vc'],
            ];
        }

        if (! EnginePaths::omnivoiceInstalled()) {
            $plan[] = [
                'key' => 'omnivoice',
                'label' => 'OmniVoice',
                'weights' => [],
                'args' => ['--install', 'omnivoice'],
            ];
        }

        $missingWeights = array_values(array_filter(
            ['v1', 'v2'],
            // Respeita o flag enabled da engine (v2 = pendente de
            // desenvolvimento, oculta da UI e da instalação automática).
            // A chave é fish_speech_v1/v2 — o sufixo "v" não entra no
            // template, senão vira fish_speech_vv2, o lookup cai no default
            // true e o V2 instala junto com o V1.
            fn (string $version) => config("engines.tts.fish_speech_{$version}.enabled", true)
                && ! EnginePaths::fishSpeechInstalled($version),
        ));
        if ($missingWeights !== []) {
            $plan[] = [
                'key' => 'fish_speech',
                'label' => 'Fish Speech',
                'weights' => $missingWeights,
                // o setup_engines.py aceita v1|v2|both — os dois juntos em
                // uma passada só (compartilham clone/venv/dependências)
                'args' => ['--install', 'fish-speech', '--weights', count($missingWeights) === 2 ? 'both' : $missingWeights[0]],
            ];
        }

        return $plan;
    }

    /**
     * Mapeia uma linha de saída do setup_engines.py para o código do passo
     * (clone|venv|deps|weights_v1|weights_v2|done).
     */
    public static function classifyLine(string $line): ?string
    {
        $line = mb_strtolower($line);

        if (str_contains($line, 'baixando pesos')) {
            if (str_contains($line, 's1-mini') || str_contains($line, 'openaudio-s1-mini')) {
                return 'weights_v1';
            }

            return str_contains($line, 's2-pro') ? 'weights_v2' : null;
        }
        if (str_contains($line, 'criando venv')) {
            return 'venv';
        }
        if (str_contains($line, 'git clone') || str_contains($line, 'já existe')) {
            return 'clone';
        }
        if (str_contains($line, 'pronto')) {
            return 'done';
        }
        if (str_contains($line, 'pip install') || str_contains($line, '-m pip')) {
            return 'deps';
        }

        return null;
    }

    /**
     * Executa o setup_engines.py de um motor; cada linha de saída vira o
     * passo/log corrente no status (persistido em tempo real).
     *
     * @param  array{key: string, label: string, weights: array<int, string>, args: array<int, string>}  $entry
     */
    protected function runInstaller(array $entry, int $index): bool
    {
        $command = array_merge(
            [config('fishdub.python'), resource_path('python'.DIRECTORY_SEPARATOR.'setup_engines.py')],
            $entry['args'],
        );

        $process = new Process($command, base_path(), [
            'FISHDUB_HF_TOKEN' => HfToken::resolve(),
            'FISHDUB_ENV_PROFILE' => storage_path('app/env-profile.json'),
        ], null, 7200);

        $exitCode = $process->run(function (string $type, string $buffer) use ($index): void {
            unset($type);

            foreach (preg_split('/\r?\n/', rtrim($buffer)) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }

                $this->payload['engines'][$index]['log'] = mb_substr($line, 0, 300);
                $step = self::classifyLine($line);
                if ($step !== null) {
                    $this->payload['engines'][$index]['step'] = $step;
                }

                $this->line('  '.$line);
            }

            $this->persist();
        });

        return $exitCode === 0;
    }

    protected function persist(): void
    {
        if ($this->payload !== []) {
            EnginesInstallStatus::write($this->payload);
        }
    }
}
