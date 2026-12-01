<?php

namespace App\Support;

/**
 * Chave de criptografia POR MÁQUINA do pacote desktop.
 *
 * O .env do instalador sai SEM APP_KEY (cleanup_env_keys): a chave que cifra
 * as settings do usuário (chaves de API salvas) é gerada na primeira
 * abertura e persistida no appdata (storage remapeado pelo vendor) — nenhum
 * segredo compartilhado viaja dentro do instalador.
 *
 * O servidor PHP e o worker da fila são processos separados que podem gerar
 * a chave ao mesmo tempo no primeiro boot: a criação é atômica (rename) e o
 * perdedor da corrida passa a usar a chave do vencedor.
 */
class NativeAppKey
{
    /** Resolve a chave da máquina; null quando não foi possível garantir uma. */
    public static function resolve(string $path): ?string
    {
        if (is_file($path)) {
            $key = trim((string) file_get_contents($path));

            if (self::valid($key)) {
                return $key;
            }

            // Arquivo corrompido (queda na gravação, edição): regenera — as
            // settings antigas já estão ilegíveis de qualquer forma
            @unlink($path);
        }

        $key = self::generate();
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
            return null;
        }

        $tmp = $path.'.'.uniqid('', true).'.tmp';
        if (@file_put_contents($tmp, $key) === false) {
            return null;
        }

        // Rename é a publicação atômica: se falhou, outro processo publicou
        // a chave primeiro — usa a dele (sem sobrescrever em Windows)
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            $key = trim((string) file_get_contents($path));
        }

        return self::valid($key) ? $key : null;
    }

    /** "base64:..." com 32 bytes — o formato que o Encrypter espera. */
    public static function generate(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }

    public static function valid(?string $key): bool
    {
        if ($key === null || ! str_starts_with($key, 'base64:')) {
            return false;
        }

        $decoded = base64_decode(substr($key, 7), true);

        return $decoded !== false && strlen($decoded) === 32;
    }
}
