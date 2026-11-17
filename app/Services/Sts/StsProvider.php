<?php

namespace App\Services\Sts;

use App\Models\Voice;

interface StsProvider
{
    /** Identificador da engine no registro (config/engines.php → sts). */
    public function name(): string;

    /** Runtime local pronto (runner no ar, modelo carregável)? */
    public function isReady(): bool;

    /**
     * Instalada no disco, sem rede (código/venv presentes)? Saúde/HTTP fica
     * para o polling do /models/status — nunca para o render de páginas.
     */
    public function installed(): bool;

    /**
     * Converte o áudio para o timbre da voz. A referência de timbre é o
     * $referencePath explícito (voz de referência da track, quando vinculada)
     * ou, em fallback, o clipe canônico da voz. Retorna o caminho absoluto
     * do arquivo gerado. Com referência explícita, $voice pode ser null
     * (conversão pelo timbre da voz de referência da track).
     *
     * $params são os knobs de inferência calibrados pelo usuário
     * (StsParams::effective — sobrepostos aos padrões da engine).
     */
    public function convert(string $audioPath, ?Voice $voice, ?string $referencePath = null, array $params = []): string;
}
