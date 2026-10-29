<?php

namespace App\Console\Commands;

use App\Support\EnginePaths;
use App\Support\EnginesInstallStatus;
use App\Support\HfToken;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Instala automaticamente TODOS os motores locais pendentes (Seed-VC V2 e
 * OmniVoice — Fish Speech V1 e Drama-3 são MANUALS, botão em Configurações
 * → Engines), em sequência, escrevendo o passo a passo em
 * storage/app/local-engines/install-status.json para a tela de Configurações
 * → Engines acompanhar. Roda destacado (spawn do LocalServerSupervisor) —
 * pode levar horas (pesos V2 ~16 GB).
 *
 * Com `--only={engine}` instala um ÚNICO motor — inclusive os manuais
 * (fish_speech_v1) — escrevendo o status no slot próprio (`--slot`), que
 * alimenta o mesmo modal da tela.
 */
class FishEnginesInstallAllCommand extends Command
{
    protected $signature = 'fish:engines:install-all
        {--only= : instala SÓ este motor (seed_vc | omnivoice | fish_speech_v1 | fish_speech_v2) — usado pelos botões manuais}
        {--slot=auto : slot do arquivo de status (EnginesInstallStatus) onde o progresso é escrito}';

    protected $description = 'Instala automaticamente os motores locais pendentes (Seed-VC, OmniVoice) ou um único motor com --only';

    /** @var array<string, mixed> payload corrente do status (engines inclusos) */
    protected array $payload = [];

    /** Slot do status ('auto' ou um motor manual — drama3/fish_speech_v1). */
    protected string $slot = 'auto';

    public function handle(): int
    {
        $this->slot = (string) ($this->option('slot') ?: 'auto');
        $only = (string) ($this->option('only') ?: '');
        $plan = $this->plan($only !== '' ? [$only] : null);

        if ($plan === []) {
            EnginesInstallStatus::write(['status' => 'done', 'engines' => []], $this->slot);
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
     * rápido; depois os demais). Com `$only`, o plano contém SÓ o motor
     * pedido — ignorando os flags enabled/auto_install, pois é o caminho dos
     * BOTÕES MANUAIS da tela (o controller já valida o engine antes).
     *
     * @param  array<int, string>|null  $only
     * @return array<int, array{key: string, label: string, weights: array<int, string>, args: array<int, string>}>
     */
    public function plan(?array $only = null): array
    {
        $plan = [];

        if (($only === null || in_array('seed_vc', $only, true)) && ! EnginePaths::seedVcInstalled()) {
            $plan[] = [
                'key' => 'seed_vc',
                'label' => 'Seed-VC V2',
                'weights' => [],
                'args' => ['--install', 'seed-vc'],
            ];
        }

        if (($only === null || in_array('omnivoice', $only, true)) && ! EnginePaths::omnivoiceInstalled()) {
            $plan[] = [
                'key' => 'omnivoice',
                'label' => 'OmniVoice',
                'weights' => [],
                'args' => ['--install', 'omnivoice'],
            ];
        }

        $missingWeights = array_values(array_filter(
            ['v1', 'v2'],
            // Sem --only: respeita enabled (v2 = pendente de desenvolvimento,
            // oculta da UI) E auto_install (v1 = botão manual — NÃO baixa no
            // primeiro boot). Com --only: força o peso pedido (botão manual).
            fn (string $version) => $only !== null
                ? in_array("fish_speech_{$version}", $only, true)
                && ! EnginePaths::fishSpeechInstalled($version)
                : config("engines.tts.fish_speech_{$version}.enabled", true)
                    && config("engines.tts.fish_speech_{$version}.auto_install", true)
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
            EnginesInstallStatus::write($this->payload, $this->slot);
        }
    }
}
