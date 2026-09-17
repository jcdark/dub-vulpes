<?php

namespace App\Services\Tts;

use App\Models\User;
use App\Models\Voice;
use App\Services\Tts\Exceptions\VoiceNotBoundException;

interface TtsProvider
{
    /** Identificador da engine no registro (config/engines.php). */
    public function name(): string;

    /**
     * Estilos suportados: [id => label]. Os 5 ids universais
     * (normal/calmo/feliz/dramatico/zangado) são a UX padrão do app.
     *
     * @return array<string, string>
     */
    public function styles(): array;

    /** Nuvem: chave de API resolvida (usuário ou global); local (T4): runtime disponível. */
    public function isConfigured(?User $user): bool;

    /**
     * Instalada no disco, sem nenhuma checagem de rede? Nuvem: sempre true
     * (nada a instalar); local: código/venv/pesos presentes. É o que monta a
     * UI de engines no render da página — saúde/HTTP fica para o polling do
     * /models/status.
     */
    public function installed(): bool;

    /**
     * Gera áudio e devolve o binário mp3.
     *
     * @throws VoiceNotBoundException quando a voz não tem binding do provedor
     */
    public function tts(string $text, Voice $voice, string $style): string;

    /**
     * Valida a voz para esta engine sem gerar (falha rápida do controller/job).
     *
     * @throws VoiceNotBoundException
     */
    public function assertVoice(Voice $voice): void;

    /**
     * Catálogo de vozes do provedor (quando houver).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listVoices(?User $user): array;

    /** Define o usuário de contexto (credenciais/padrões) — usado por jobs assíncronos (T4). */
    public function withUser(?User $user): static;
}
