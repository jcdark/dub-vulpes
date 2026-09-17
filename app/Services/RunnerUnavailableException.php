<?php

namespace App\Services;

use RuntimeException;

class RunnerUnavailableException extends RuntimeException
{
    public function __construct(string $message = 'Runner local indisponível — inicie com "composer runner".')
    {
        parent::__construct($message);
    }
}
