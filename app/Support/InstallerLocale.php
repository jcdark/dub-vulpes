<?php

namespace App\Support;

/**
 * Idioma escolhido no instalador NSIS (Dub Vulpes). O installer.nsh grava o
 * LangId decimal em resources/build/installer-language.txt — que no app
 * empacotado fica ao lado de base_path() (resources/build/app) — e este
 * resolve o locale inicial da UI enquanto o usuário não tem preferência
 * própria salva (SettingsRepository, SettingKeys::UI_LOCALE).
 *
 * No dev web o arquivo não existe → 'pt'.
 */
class InstallerLocale
{
    /** LangId decimal (NSIS) ou código idioma_região → locale da UI. */
    private const LCID_MAP = [
        '1046' => 'pt', 'pt_br' => 'pt',
        '1033' => 'en', 'en_us' => 'en',
        '1034' => 'es', '3082' => 'es', 'es_es' => 'es',
        '1036' => 'fr', 'fr_fr' => 'fr',
        '2052' => 'ch', 'zh_cn' => 'ch',
    ];

    public static function resolve(): string
    {
        static $resolved = null;

        if ($resolved !== null) {
            return $resolved;
        }

        $file = dirname(base_path()).DIRECTORY_SEPARATOR.'installer-language.txt';
        $locale = 'pt';

        if (is_file($file)) {
            $locale = self::LCID_MAP[strtolower(trim((string) file_get_contents($file)))] ?? 'pt';
        }

        return $resolved = $locale;
    }
}
