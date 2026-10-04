<?php

/*
 * T7 (M3) — garante o runtime Python embutido do pacote desktop.
 *
 * Baixa um build "install_only" do python-build-standalone (CPython 3.11,
 * windows x64) e extrai para resources/python-runtime/ com python.exe na
 * raiz — a convenção que NativeAppServiceProvider::desktopPython() e a
 * injeção de PATH do main do Electron já leem. Idempotente.
 *
 * Uso: php scripts/fetch-python-runtime.php
 */

if (PHP_SAPI !== 'cli') {
    exit("Somente CLI.\n");
}

// O PharData do tarball (~300 MB descomprimido) passa dos 128M default
ini_set('memory_limit', '1G');

const PINNED_ASSET = 'cpython-3.11.9+20240415-x86_64-pc-windows-msvc-shared-install_only.tar.gz';

$targetDir = realpath(__DIR__.'/../resources').'/python-runtime';

if (is_file($targetDir.'/python.exe')) {
    echo "[fetch-python] OK (já presente).\n";

    exit(0);
}

$tmpDir = sys_get_temp_dir().'/fishdub-fetch-python';

if (! is_dir($tmpDir)) {
    mkdir($tmpDir, 0777, true);
}

$tgz = $tmpDir.'/python-runtime.tar.gz';

// Caminho preferencial: URL do release pinado, sem passar pela API do
// GitHub (que responde 504/rate-limit com frequência). A descoberta via API
// só entra se o pin não estiver mais no ar.
$pinnedUrl = 'https://github.com/astral-sh/python-build-standalone/releases/download/20240415/'
    .str_replace('+', '%2B', PINNED_ASSET);

echo "[fetch-python] Baixando (pin) {$pinnedUrl} ...\n";

$ok = @copy($pinnedUrl, $tgz, stream_context_create([
    'http' => ['follow_location' => 1, 'timeout' => 600, 'header' => "User-Agent: fishdub-build\r\n"],
]));

if (! $ok || ! is_file($tgz) || filesize($tgz) < 10 * 1024 * 1024) {
    echo "[fetch-python] Pin indisponível; tentando descoberta via API ...\n";

    $assetUrl = discover_asset_url($api, $ctx);

    if ($assetUrl === null) {
        fwrite(STDERR, "[fetch-python] Nada encontrável (pin fora do ar e API sem resposta).\n");

        exit(1);
    }

    echo "[fetch-python] Baixando {$assetUrl} ...\n";

    $ok = copy($assetUrl, $tgz, stream_context_create([
        'http' => ['follow_location' => 1, 'timeout' => 600, 'header' => "User-Agent: fishdub-build\r\n"],
    ]));
}

if (! $ok || ! is_file($tgz) || filesize($tgz) < 10 * 1024 * 1024) {
    fwrite(STDERR, "[fetch-python] Falha no download.\n");

    exit(1);
}

echo '[fetch-python] '.round(filesize($tgz) / 1024 / 1024, 1)." MB baixados; extraindo ...\n";

$work = $tmpDir.'/extract';

if (is_dir($work)) {
    rm_rf($work);
}

mkdir($work, 0777, true);

$phar = new PharData($tgz);
$phar->extractTo($work, null, true);

// O tarball traz tudo dentro de python/: move o conteúdo para a raiz do alvo
$srcDir = is_dir($work.'/python') ? $work.'/python' : $work;

if (! is_file($srcDir.'/python.exe')) {
    fwrite(STDERR, "[fetch-python] python.exe não encontrado no tarball.\n");

    exit(1);
}

if (! is_dir($targetDir)) {
    mkdir($targetDir, 0777, true);
}

foreach (new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY
) as $file) {
    $dest = $targetDir.'/'.substr($file->getPathname(), strlen($srcDir) + 1);
    $destDir = dirname($dest);

    if (! is_dir($destDir)) {
        mkdir($destDir, 0777, true);
    }

    copy($file->getPathname(), $dest);
}

rm_rf($work);
unlink($tgz);

echo '[fetch-python] OK: '.$targetDir."/python.exe (CPython 3.11 embutido).\n";

function discover_asset_url(string $api, $ctx): ?string
{
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $releases = json_decode((string) @file_get_contents($api, false, $ctx), true);

        if (is_array($releases)) {
            break;
        }

        sleep(5 * $attempt);
    }

    if (! is_array($releases)) {
        return null;
    }

    $assetUrl = null;

    foreach ($releases as $release) {
        foreach ($release['assets'] ?? [] as $asset) {
            if (($asset['name'] ?? '') === PINNED_ASSET) {
                return $asset['browser_download_url'];
            }

            if ($assetUrl === null
                && preg_match('/^cpython-3\.11\.\d+\+\d+-x86_64-pc-windows-msvc-shared-install_only\.tar\.gz$/', (string) ($asset['name'] ?? ''))) {
                $assetUrl = $asset['browser_download_url'];
            }
        }
    }

    return $assetUrl;
}

function rm_rf(string $dir): void
{
    foreach (new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    ) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($dir);
}
