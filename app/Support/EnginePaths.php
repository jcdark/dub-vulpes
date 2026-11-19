<?php

namespace App\Support;

/**
 * Caminhos dos motores locais (engines/ e ai-runner) — fonte única para
 * os comandos de boot (fish:fishspeech/fish:seedvc), as checagens de
 * instalação dos providers e o início automático (LocalServerSupervisor).
 * Tudo é filesystem puro: pode ser consultado no render de páginas sem
 * nenhuma chamada de rede.
 */
class EnginePaths
{
    /** Base de engines/ (config permite override em testes). */
    protected static function enginesBase(): string
    {
        return (string) (config('fishdub.engines_base') ?? base_path('engines'));
    }

    public static function fishSpeechHome(): string
    {
        return static::enginesBase().DIRECTORY_SEPARATOR.'fish-speech';
    }

    public static function seedVcHome(): string
    {
        return static::enginesBase().DIRECTORY_SEPARATOR.'seed-vc';
    }

    public static function omnivoiceHome(): string
    {
        return static::enginesBase().DIRECTORY_SEPARATOR.'omnivoice';
    }

    public static function drama3Home(): string
    {
        return static::enginesBase().DIRECTORY_SEPARATOR.'drama3';
    }

    public static function runnerDir(): string
    {
        return resource_path('python'.DIRECTORY_SEPARATOR.'ai_runner');
    }

    /** Interpretador da venv de um engine instalado em engines/. */
    public static function venvPython(string $home): string
    {
        return PHP_OS_FAMILY === 'Windows'
            ? $home.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'Scripts'.DIRECTORY_SEPARATOR.'python.exe'
            : $home.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'python';
    }

    /** Fish Speech instalado (código + venv + pesos da versão)? */
    public static function fishSpeechInstalled(string $version): bool
    {
        $home = self::fishSpeechHome();
        $checkpoint = str_replace('/', DIRECTORY_SEPARATOR, (string) config(
            "fishdub.fishspeech.{$version}.checkpoint",
            'checkpoints/openaudio-s1-mini',
        ));

        return is_dir($home)
            && is_file(self::venvPython($home))
            && is_dir($home.DIRECTORY_SEPARATOR.$checkpoint);
    }

    public static function seedVcInstalled(): bool
    {
        return is_dir(self::seedVcHome()) && is_file(self::venvPython(self::seedVcHome()));
    }

    public static function omnivoiceInstalled(): bool
    {
        return is_dir(self::omnivoiceHome()) && is_file(self::venvPython(self::omnivoiceHome()));
    }

    /** Drama-3 (audio.cpp) instalado: binário do servidor + GGUF quantizado? */
    public static function drama3Installed(): bool
    {
        $home = self::drama3Home();

        return is_dir($home)
            && is_file($home.DIRECTORY_SEPARATOR.'audiocpp_server.exe')
            && is_file($home.DIRECTORY_SEPARATOR.'models'.DIRECTORY_SEPARATOR.'drama3-small'.DIRECTORY_SEPARATOR
                .(string) config('fishdub.drama3.gguf_file', 'drama3-small-IQ3_XXS.gguf'));
    }

    /*
     |----------------------------------------------------------------------
     | ComfyUI (engine Sing YuE2 — módulo de músicas, docs/MODULO_MUSICAS)
     |----------------------------------------------------------------------
     | Detecção 100% filesystem: o dir do ComfyUI e a venv dele são de máquina
     | (defaults do skill /cover), os modelos ficam no models dir declarado no
     | extra_model_paths_cover.yaml. Só o ComfyUI sem modelos = "modelos
     | pendentes" (o download é oferecido; o boot, não).
     */

    /** Diretório do ComfyUI (FISHDUB_COMFYUI_DIR). */
    public static function comfyUiDir(): string
    {
        return rtrim((string) config('fishdub.comfyui.dir', 'D:/Comfy-Desktop/ComfyUI-Installs/ComfyUI/ComfyUI'), '/');
    }

    /** Python da venv do ComfyUI (config ou dir/.venv/Scripts/python.exe). */
    public static function comfyUiPython(): string
    {
        $configured = (string) config('fishdub.comfyui.python');

        if ($configured !== '') {
            return $configured;
        }

        return self::comfyUiDir().DIRECTORY_SEPARATOR.'.venv'
            .DIRECTORY_SEPARATOR.'Scripts'.DIRECTORY_SEPARATOR.'python.exe';
    }

    /** Base do models dir declarado no extra_model_paths_cover.yaml. */
    public static function comfyUiModelsBase(): ?string
    {
        $yaml = (string) config('fishdub.comfyui.model_paths', 'D:/Comfy-Desktop/ComfyUI-Cache/extra_model_paths_cover.yaml');
        $raw = @file_get_contents(str_replace('/', DIRECTORY_SEPARATOR, $yaml));

        if ($raw === false) {
            return null;
        }

        // YAML mínimo do cover: base_path no primeiro bloco (sem parser completo)
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (preg_match('/^\s*base_path\s*:\s*["\']?([^"\'#\r\n]+)["\']?/i', $line, $m) === 1) {
                $base = trim($m[1]);

                return $base !== '' ? str_replace('/', DIRECTORY_SEPARATOR, $base) : null;
            }
        }

        return null;
    }

    /** Diretório do ComfyUI + venv presentes (boot possível). */
    public static function comfyUiPresent(): bool
    {
        return is_dir(self::comfyUiDir()) && is_file(self::comfyUiPython());
    }

    /** Os 2 checkpoints do YuE2 presentes no models dir do yaml? */
    public static function comfyUiModelsInstalled(): bool
    {
        $base = self::comfyUiModelsBase();
        if ($base === null) {
            return false;
        }

        $checkpoint = (string) config('fishdub.comfyui.checkpoint_file', 'yue2_3b_int8_convrot.safetensors');
        $encoder = (string) config('fishdub.comfyui.encoder_file', 'sheetsage2_bf16.safetensors');

        return is_file($base.DIRECTORY_SEPARATOR.'checkpoints'.DIRECTORY_SEPARATOR.$checkpoint)
            && is_file($base.DIRECTORY_SEPARATOR.'audio_encoders'.DIRECTORY_SEPARATOR.$encoder);
    }

    /** ComfyUI pronto (instalação + modelos) para o card da tela Engines. */
    public static function comfyUiInstalled(): bool
    {
        return self::comfyUiPresent() && self::comfyUiModelsInstalled();
    }

    public static function runnerInstalled(): bool
    {
        return is_dir(self::runnerDir());
    }
}
