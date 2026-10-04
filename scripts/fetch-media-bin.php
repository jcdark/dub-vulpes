<?php

/*
 * T7 (M2) — garante ffmpeg/ffprobe embutidos no pacote desktop.
 *
 * Baixa o build estático "essentials" do gyan.dev e extrai apenas
 * ffmpeg.exe/ffprobe.exe para resources/bin/ffmpeg/. Idempotente: sai sem
 * fazer nada se os binários já existem (roda no prebuild do native:build).
 *
 * Uso: php scripts/fetch-media-bin.php
 */

if (PHP_SAPI !== 'cli') {
    exit("Somente CLI.\n");
}

$targetDir = __DIR__.'/../resources/bin/ffmpeg';
$ffmpeg = $targetDir.'/ffmpeg.exe';
$ffprobe = $targetDir.'/ffprobe.exe';

if (is_file($ffmpeg) && is_file($ffprobe)) {
    echo "[fetch-ffmpeg] OK (já presentes).\n";

    exit(0);
}

if (! is_dir($targetDir)) {
    mkdir($targetDir, 0777, true);
}

$url = 'https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-essentials.zip';
$tmpDir = sys_get_temp_dir().'/fishdub-fetch-ffmpeg';
$zipFile = $tmpDir.'/ffmpeg.zip';

if (! is_dir($tmpDir)) {
    mkdir($tmpDir, 0777, true);
}

echo "[fetch-ffmpeg] Baixando {$url} ...\n";

$ok = copy($url, $zipFile, stream_context_create([
    'http' => ['follow_location' => 1, 'timeout' => 600],
    'ssl' => ['verify_peer' => true],
]));

if (! $ok || ! is_file($zipFile) || filesize($zipFile) < 10 * 1024 * 1024) {
    fwrite(STDERR, "[fetch-ffmpeg] Falha no download (arquivo ausente ou pequeno demais).\n");

    exit(1);
}

echo '[fetch-ffmpeg] '.round(filesize($zipFile) / 1024 / 1024, 1)." MB baixados; extraindo ffmpeg/ffprobe ...\n";

$zip = new ZipArchive;

if ($zip->open($zipFile) !== true) {
    fwrite(STDERR, "[fetch-ffmpeg] Não consegui abrir o zip.\n");

    exit(1);
}

$found = 0;

for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = (string) $zip->getNameIndex($i);
    $base = basename($name);

    if (in_array($base, ['ffmpeg.exe', 'ffprobe.exe'], true) && str_contains($name, '/bin/')) {
        copy('zip://'.$zipFile.'#'.$name, $targetDir.'/'.$base);
        $found++;
        echo "[fetch-ffmpeg] extraído: {$base} (".round(filesize($targetDir.'/'.$base) / 1024 / 1024, 1)." MB)\n";
    }
}

$zip->close();
unlink($zipFile);

if ($found < 2) {
    fwrite(STDERR, "[fetch-ffmpeg] Zip inesperado: encontrei {$found}/2 binários.\n");

    exit(1);
}

echo "[fetch-ffmpeg] OK.\n";
