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

    public static function runnerInstalled(): bool
    {
        return is_dir(self::runnerDir());
    }
}
