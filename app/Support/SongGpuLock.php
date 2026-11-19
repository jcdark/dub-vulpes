<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Trava anti-paralelismo do módulo de músicas (REGRAS §5/§6): extração de
 * vocal (Demucs), transcrição, geração YuE2 e o STS da "voz do sistema"
 * NUNCA disputam a mesma placa ao mesmo tempo. Uma trava global simples no
 * cache — quem não a consegue falha com mensagem clara em vez de derrubar
 * o worker (OOM).
 */
class SongGpuLock
{
    public const KEY = 'fishdub.song-gpu';

    /** Tenta adquirir a trava sem bloquear. RuntimeException quando ocupada. */
    public static function acquire(string $operation): Lock
    {
        $lock = Cache::lock(self::KEY, 7200);

        if (! $lock->get()) {
            throw new RuntimeException(
                'Já existe uma operação de música rodando na GPU ('.$operation
                .'). Espere terminar e tente novamente — extração, geração e '
                .'conversão de timbre não rodam em paralelo.',
            );
        }

        return $lock;
    }
}
