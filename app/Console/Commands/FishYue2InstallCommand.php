<?php

namespace App\Console\Commands;

use App\Support\EnginePaths;
use App\Support\EnginesInstallStatus;
use App\Support\HfToken;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Baixa os modelos do YuE2 (engine Sing do módulo de músicas) do Hugging
 * Face para o models dir do extra_model_paths_cover.yaml — MANUAL, pelo
 * botão de Configurações → Engines (padrão Drama-3: o ComfyUI em si é
 * detectado e instruído, NUNCA instalado pelo app).
 *
 * Passos: `comfyui` (verificação do ComfyUI presente — falha com instrução
 * clara quando ausente) → `checkpoint` (yue2_3b_int8_convrot 3,69 GB) →
 * `encoder` (sheetsage2_bf16 1,29 GB) → `done`. Progresso no slot `yue2` do
 * EnginesInstallStatus (mesmo contrato do modal de passos). Idempotente:
 * cada passo com o arquivo já presente é pulado (--force baixa de novo).
 */
class FishYue2InstallCommand extends Command
{
    protected $signature = 'fish:yue2:install
        {--force : baixa novamente mesmo com os arquivos já presentes}';

    protected $description = 'Baixa os modelos do YuE2 (checkpoint + encoder SheetSage2) para o ComfyUI do módulo de músicas';

    protected const RELEASE_BASE = 'https://huggingface.co/Comfy-Org/YuE2/resolve/main';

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
        ], 'yue2');
    }

    public function handle(): int
    {
        $this->entry = [
            'key' => 'yue2',
            'label' => 'YuE2 (ComfyUI)',
            'weights' => [],
            'state' => 'running',
            'step' => null,
            'log' => null,
            'error' => null,
        ];

        try {
            if (EnginePaths::comfyUiInstalled() && ! $this->option('force')) {
                $this->entry['state'] = 'done';
                $this->entry['step'] = 'done';
                $this->persist();
                $this->info('Modelos do YuE2 já presentes — nada a fazer.');

                return self::SUCCESS;
            }

            // Passo `comfyui`: o app NÃO instala o ComfyUI — verificação com
            // instrução clara (REGRAS do módulo, 19/11/2026)
            $this->step('comfyui', 'Verificando a instalação do ComfyUI…');
            if (! EnginePaths::comfyUiPresent()) {
                throw new RuntimeException(
                    'ComfyUI não encontrado: instale o ComfyUI (Desktop/portable) e aponte '
                    .'FISHDUB_COMFYUI_DIR para a pasta dele (esperado: '.EnginePaths::comfyUiDir().'). '
                    .'O app sobe e usa a instalação, mas não faz o download do ComfyUI.',
                );
            }
            $this->entry['log'] = 'ComfyUI presente em '.EnginePaths::comfyUiDir();
            $this->persist();

            $this->downloadModels();

            $this->entry['state'] = 'done';
            $this->entry['step'] = 'done';
            $this->entry['log'] = null;
            $this->persist();
            $this->info('Modelos do YuE2 instalados — a engine sobe automaticamente ao gerar.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->entry['state'] = 'error';
            $this->entry['error'] = mb_substr($e->getMessage(), 0, 500);
            $this->persist();
            $this->error('Falha na instalação dos modelos do YuE2: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /** Modelos dir do yaml (base_path) — sem ele não há onde colocar os pesos. */
    protected function modelsBase(): string
    {
        $base = EnginePaths::comfyUiModelsBase();
        if ($base === null) {
            throw new RuntimeException(
                'Não consegui ler o base_path do extra_model_paths_cover.yaml ('
                .(string) config('fishdub.comfyui.model_paths').').',
            );
        }

        return $base;
    }

    protected function downloadModels(): void
    {
        $base = $this->modelsBase();
        $token = HfToken::resolve();
        if ($token === '') {
            $this->line('  Sem token do Hugging Face configurado — download anônimo (pode falhar por rate limit).');
        }

        $checkpoint = (string) config('fishdub.comfyui.checkpoint_file', 'yue2_3b_int8_convrot.safetensors');
        $encoder = (string) config('fishdub.comfyui.encoder_file', 'sheetsage2_bf16.safetensors');

        $this->step('checkpoint', 'Baixando o checkpoint do YuE2 3B (int8 — ~3,7 GB, a parte mais longa)…');
        $this->download(
            self::RELEASE_BASE.'/checkpoints/'.$checkpoint,
            $base.DIRECTORY_SEPARATOR.'checkpoints'.DIRECTORY_SEPARATOR.$checkpoint,
            'YuE2 checkpoint',
            $token,
        );

        $this->step('encoder', 'Baixando o encoder SheetSage2 (~1,3 GB)…');
        $this->download(
            self::RELEASE_BASE.'/audio_encoders/'.$encoder,
            $base.DIRECTORY_SEPARATOR.'audio_encoders'.DIRECTORY_SEPARATOR.$encoder,
            'SheetSage2 encoder',
            $token,
        );
    }

    /** Download streaming (3,7 GB não cabem em memória) para {dest}.part com
     *  progresso no status, concluído com rename atômico — padrão Drama-3. */
    protected function download(string $url, string $dest, string $label, string $token): void
    {
        @mkdir(dirname($dest), 0777, true);
        $part = $dest.'.part';

        if (! $this->option('force') && is_file($dest) && filesize($dest) > 0) {
            $this->line('  '.basename($dest).' já presente — pulando download.');

            return;
        }

        $max = 0;
        $lastWrite = 0;
        $headers = array_filter([
            'Authorization' => $token !== '' ? 'Bearer '.$token : null,
        ]);
        $context = stream_context_create([
            'http' => [
                'follow_location' => 1,
                'timeout' => 600,
                'header' => implode("\r\n", array_map(
                    fn (string $key, string $value) => "{$key}: {$value}",
                    array_keys($headers),
                    $headers,
                )),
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

    protected function humanBytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => sprintf('%.1f GB', $bytes / 1024 ** 3),
            $bytes >= 1024 ** 2 => sprintf('%.0f MB', $bytes / 1024 ** 2),
            $bytes >= 1024 => sprintf('%.0f KB', $bytes / 1024),
            default => $bytes.' B',
        };
    }
}
