<?php

namespace App\Console\Commands;

use App\Support\EnginePaths;
use App\Support\EnginesInstallStatus;
use App\Support\GpuPolicy;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Instala o Fish Drama-3 local (audio.cpp) em engines/drama3 — MANUAL, pelo
 * botão de Configurações → Engines (auto_install=false: NUNCA entra no
 * fish:engines:install-all). Baixa, do release drama3-base-small do
 * audio.cpp, o binário do servidor (CUDA 13.3/12.4 conforme o driver da
 * NVIDIA, ou CPU) e o CUDA runtime quando aplicável; do Hugging Face, o GGUF
 * quantizado drama3-small (IQ3_XXS ~10,5 GB) e o silence_codes.json.
 *
 * Progresso passo a passo em storage/app/local-engines/drama3-install-status
 * .json — mesmo contrato do status automático, arquivo separado: a tela
 * acompanha com o mesmo modal de passos. Idempotente: cada etapa cujos
 * arquivos já existem é pulada (--force baixa tudo de novo).
 */
class FishDrama3InstallCommand extends Command
{
    protected $signature = 'fish:drama3:install
        {--backend= : cuda13.3 | cuda12.4 | cpu (padrão: detecta pela nvidia-smi)}
        {--force : baixa novamente mesmo com os arquivos já presentes}';

    protected $description = 'Instala o Fish Drama-3 local (audio.cpp + GGUF drama3-small) em engines/drama3';

    /** URL base dos assets do release (bin + cudart por backend). */
    protected const RELEASE_BASE = 'https://github.com/0xShug0/audio.cpp/releases/download';

    /** Backend → asset do release (cpu usa o portable, autocontido). */
    protected const BACKENDS = [
        'cuda13.3' => ['asset' => 'cuda13.3', 'label' => 'CUDA 13.3'],
        'cuda12.4' => ['asset' => 'cuda12.4', 'label' => 'CUDA 12.4'],
        'cpu' => ['asset' => 'cpu-portable', 'label' => 'CPU'],
    ];

    protected string $home = '';

    /** @var array<string, mixed> entry corrente do status (contrato do modal) */
    protected array $entry = [];

    public function handle(): int
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->error('A instalação do Drama-3 por este comando é Windows-only (assets do release).');

            return self::FAILURE;
        }

        $this->home = EnginePaths::drama3Home();
        $this->entry = [
            'key' => 'drama3',
            'label' => 'Fish Drama-3 (small)',
            'weights' => [],
            'state' => 'running',
            'step' => null,
            'log' => null,
            'error' => null,
        ];

        if (! $this->option('force') && EnginePaths::drama3Installed()) {
            $this->entry['state'] = 'done';
            $this->entry['step'] = 'done';
            $this->persist();
            $this->info('Drama-3 já instalado em '.$this->home.' — nada a fazer.');

            return self::SUCCESS;
        }

        try {
            $backend = $this->resolveBackend();
            $this->info('Instalando Fish Drama-3 (small) em '.$this->home.' ['.$backend.']…');

            $this->installBinaries($backend);
            if ($backend !== 'cpu') {
                $this->installCudart($backend);
            }
            $this->installGguf();

            $this->step('config', 'Escrevendo a configuração do servidor…');
            $port = (int) (parse_url((string) config('fishdub.drama3.url'), PHP_URL_PORT) ?: 8768);
            FishDrama3Command::writeServerConfig(
                $port,
                $backend === 'cpu' ? 'cpu' : 'cuda',
                $backend === 'cpu' ? 0 : GpuPolicy::primaryIndex(),
            );

            $this->entry['state'] = 'done';
            $this->entry['step'] = 'done';
            $this->entry['log'] = null;
            $this->persist();
            $this->info('Drama-3 instalado — o servidor sobe automaticamente ao gerar com este motor.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->entry['state'] = 'error';
            $this->entry['error'] = mb_substr($e->getMessage(), 0, 500);
            $this->persist();
            $this->error('Falha na instalação do Drama-3: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            // Parciais de download e restos de extração não ficam no disco
            if (is_dir($this->home)) {
                $this->rmDir($this->home.DIRECTORY_SEPARATOR.'_downloads');
                foreach (glob($this->home.DIRECTORY_SEPARATOR.'_extract-*') ?: [] as $leftover) {
                    $this->rmDir((string) $leftover);
                }
            }
        }
    }

    /** Backend da instalação: opção explícita ou detecção pelo driver NVIDIA
     *  (CUDA 13.x exige driver ≥ 580; abaixo disso o runtime 12.4 cobre). */
    protected function resolveBackend(): string
    {
        $choice = (string) ($this->option('backend') ?? '');
        if ($choice !== '') {
            if (! isset(self::BACKENDS[$choice])) {
                throw new RuntimeException('--backend inválido: use '.implode(' | ', array_keys(self::BACKENDS)).'.');
            }

            return $choice;
        }

        $driver = $this->nvidiaDriver();
        if ($driver === null) {
            $this->line('  NVIDIA não detectada — usando build CPU (portable).');

            return 'cpu';
        }

        return version_compare($driver, '580', '>=') ? 'cuda13.3' : 'cuda12.4';
    }

    protected function nvidiaDriver(): ?string
    {
        exec('nvidia-smi --query-gpu=driver_version --format=csv,noheader 2>&1', $output, $code);
        if ($code !== 0) {
            return null;
        }

        $best = null;
        foreach ($output as $line) {
            $version = trim((string) explode(',', trim((string) $line))[0]);
            if (preg_match('/^\d+(\.\d+)+$/', $version)
                && ($best === null || version_compare($version, $best, '>'))) {
                $best = $version;
            }
        }

        return $best;
    }

    protected function installBinaries(string $backend): void
    {
        if (! $this->option('force') && is_file($this->home.DIRECTORY_SEPARATOR.'audiocpp_server.exe')) {
            $this->line('  Binários já presentes — pulando download.');

            return;
        }

        $release = (string) config('fishdub.drama3.release');
        $this->step('bin', 'Baixando binários do servidor (audio.cpp '.self::BACKENDS[$backend]['label'].')…');
        $zip = $this->home.DIRECTORY_SEPARATOR.'_downloads'.DIRECTORY_SEPARATOR.'audio-bin.zip';
        $this->download(
            self::RELEASE_BASE.'/'.$release.'/audio-'.$release.'-bin-windows-x64-'.self::BACKENDS[$backend]['asset'].'.zip',
            $zip,
            'Binários audio.cpp',
        );
        $this->extractZip($zip, $this->home);

        if (! is_file($this->home.DIRECTORY_SEPARATOR.'audiocpp_server.exe')) {
            throw new RuntimeException('Zip inesperado: audiocpp_server.exe não encontrado após extração.');
        }
    }

    protected function installCudart(string $backend): void
    {
        if (! $this->option('force') && (glob($this->home.DIRECTORY_SEPARATOR.'cudart64_*.dll') ?: []) !== []) {
            $this->line('  CUDA runtime já presente — pulando download.');

            return;
        }

        $release = (string) config('fishdub.drama3.release');
        $this->step('cudart', 'Baixando o CUDA runtime da NVIDIA ('.self::BACKENDS[$backend]['label'].')…');
        $zip = $this->home.DIRECTORY_SEPARATOR.'_downloads'.DIRECTORY_SEPARATOR.'audio-cudart.zip';
        $this->download(
            self::RELEASE_BASE.'/'.$release.'/audio-'.$release.'-cudart-windows-x64-'.self::BACKENDS[$backend]['asset'].'.zip',
            $zip,
            'CUDA runtime',
        );
        $this->extractZip($zip, $this->home);
    }

    protected function installGguf(): void
    {
        $ggufFile = (string) config('fishdub.drama3.gguf_file', 'drama3-small-IQ3_XXS.gguf');
        $modelDir = $this->home.DIRECTORY_SEPARATOR.'models'.DIRECTORY_SEPARATOR.'drama3-small';

        if (! $this->option('force') && is_file($modelDir.DIRECTORY_SEPARATOR.$ggufFile)) {
            $this->line('  Modelo já presente — pulando download.');

            return;
        }

        $this->step('gguf', 'Baixando o modelo drama3-small (GGUF ~10,5 GB — a parte mais longa)…');
        $repo = rtrim((string) config('fishdub.drama3.gguf_repo'), '/');
        $this->download($repo.'/resolve/main/'.$ggufFile, $modelDir.DIRECTORY_SEPARATOR.$ggufFile, 'drama3-small GGUF');

        // Tabelas de silêncio do drama3: decodificação dos tokens especiais
        $this->entry['log'] = 'Baixando silence_codes.json…';
        $this->persist();
        $this->download($repo.'/resolve/main/silence_codes.json', $modelDir.DIRECTORY_SEPARATOR.'silence_codes.json', 'silence_codes.json');
    }

    /** Download streaming (10,5 GB não cabem em memória) para {dest}.part com
     *  progresso no status, concluído com rename atômico. */
    protected function download(string $url, string $dest, string $label): void
    {
        @mkdir(dirname($dest), 0777, true);
        $part = $dest.'.part';

        $max = 0;
        $lastWrite = 0;
        $context = stream_context_create([
            'http' => [
                'follow_location' => 1,
                'timeout' => 300,
                'notification' => function (int $code, int $severity, ?string $message, int $messageCode, int $transferred, int $bytesMax) use ($label, &$max, &$lastWrite): void {
                    if ($code === STREAM_NOTIFY_FAILURE) {
                        throw new RuntimeException('Falha no download de '.$label.': '.($message ?? 'erro desconhecido'));
                    }
                    if ($code === STREAM_NOTIFY_FILE_SIZE_IS && $bytesMax > 0) {
                        $max = $bytesMax;
                    }
                    if ($code !== STREAM_NOTIFY_PROGRESS || time() - $lastWrite < 3) {
                        return;
                    }
                    $lastWrite = time();
                    $this->entry['log'] = $label.' — '.$this->humanBytes($transferred)
                        .($max > 0 ? ' / '.$this->humanBytes($max).' — '.sprintf('%.0f%%', $transferred / $max * 100) : '');
                    $this->persist();
                },
            ],
            'ssl' => ['verify_peer' => true],
        ]);

        $ok = copy($url, $part, $context);
        if (! $ok || ! is_file($part) || filesize($part) === 0) {
            @unlink($part);
            throw new RuntimeException('Falha ao baixar '.$label.' de '.$url.'.');
        }

        if (! @rename($part, $dest)) {
            throw new RuntimeException('Não consegui concluir o download de '.$label.'.');
        }

        $this->entry['log'] = $label.' — '.$this->humanBytes((int) filesize($dest)).' concluído';
        $this->persist();
        $this->line('  '.$this->entry['log']);
    }

    /** Extrai um zip para home/ achando o executável: zips com pasta única no
     *  topo são aplainados (o conteúdo vai direto para home/). */
    protected function extractZip(string $zipPath, string $home): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('A extensão zip do PHP está indisponível — impossível extrair '.$zipPath);
        }

        $tmp = $home.DIRECTORY_SEPARATOR.'_extract-'.uniqid('', true);
        @mkdir($tmp, 0777, true);

        try {
            $zip = new ZipArchive;
            if ($zip->open($zipPath) !== true) {
                throw new RuntimeException('Zip corrompido ou incompleto: '.$zipPath);
            }
            $zip->extractTo($tmp);
            $zip->close();

            $entries = array_values(array_diff(scandir($tmp) ?: [], ['.', '..']));
            $root = count($entries) === 1 && is_dir($tmp.DIRECTORY_SEPARATOR.$entries[0])
                ? $tmp.DIRECTORY_SEPARATOR.$entries[0]
                : $tmp;

            foreach (array_diff(scandir($root) ?: [], ['.', '..']) as $name) {
                $this->moveInto($root.DIRECTORY_SEPARATOR.$name, $home.DIRECTORY_SEPARATOR.$name);
            }
        } finally {
            $this->rmDir($tmp);
        }
    }

    protected function moveInto(string $src, string $dst): void
    {
        if (is_dir($src)) {
            @mkdir($dst, 0777, true);
            foreach (array_diff(scandir($src) ?: [], ['.', '..']) as $name) {
                $this->moveInto($src.DIRECTORY_SEPARATOR.$name, $dst.DIRECTORY_SEPARATOR.$name);
            }

            return;
        }

        @mkdir(dirname($dst), 0777, true);
        if (! @rename($src, $dst) && ! copy($src, $dst)) {
            throw new RuntimeException('Não consegui mover '.$src.' para '.$dst);
        }
    }

    protected function rmDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            is_dir($path) ? $this->rmDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    protected function humanBytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => sprintf('%.1f GB', $bytes / 1024 ** 3),
            $bytes >= 1024 ** 2 => sprintf('%.0f MB', $bytes / 1024 ** 2),
            $bytes >= 1024 => sprintf('%.0f KB', $bytes / 1024),
            default => $bytes.' B',
        };
    }

    protected function step(string $code, string $log): void
    {
        $this->entry['step'] = $code;
        $this->entry['log'] = $log;
        $this->line('  '.$log);
        $this->persist();
    }

    protected function persist(): void
    {
        EnginesInstallStatus::write([
            'status' => $this->entry['state'] === 'error' ? 'failed'
                : ($this->entry['state'] === 'done' ? 'done' : 'running'),
            'engines' => [$this->entry],
        ], 'drama3');
    }
}
