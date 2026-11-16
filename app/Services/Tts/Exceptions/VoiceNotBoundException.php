<?php

namespace App\Services\Tts\Exceptions;

use RuntimeException;

class VoiceNotBoundException extends RuntimeException
{
    public function __construct(
        public readonly string $engine,
        ?string $message = null,
    ) {
        // fish mantém a mensagem histórica do fluxo original (regressão zero)
        $message ??= $engine === 'fish'
            ? 'O locutor selecionado não possui voz no Fish Audio.'
            : 'Esta voz não está vinculada ao '.config("engines.tts.{$engine}.label", $engine).'.';

        parent::__construct($message);
    }
}
