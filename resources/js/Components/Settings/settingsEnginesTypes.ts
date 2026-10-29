/** Cartão de uma engine (nuvem ou local) recebido do backend. */
export interface EngineCard {
    id: string;
    label: string;
    kind: string;
    configured: boolean;
    /** false: motor local com instalação MANUAL (botão no card — S1-mini, Drama-3). */
    auto_install?: boolean;
    styles: Record<string, string>;
    has_credentials: boolean;
    source: string | null;
    masked: string | null;
}

export interface StsEngine {
    id: string;
    label: string;
    kind: string;
    configured: boolean;
}

/** Status de um motor local (/models/status), com chaves i18n do backend. */
export interface LocalStatusEntry {
    status?: string;
    roles?: string[];
    error?: string | null;
    message?: string | null;
    /** Chave i18n para o texto visível (o `message` cru vem sempre em pt). */
    message_key?: string | null;
    message_params?: Record<string, string> | null;
    error_key?: string | null;
}

/** Progresso de um motor na instalação automática (install-status.json). */
export interface InstallEngineEntry {
    key: string;
    label: string;
    weights?: string[];
    state: 'pending' | 'running' | 'done' | 'error' | 'skipped';
    step: string | null;
    log: string | null;
    error: string | null;
}

export interface InstallStatusPayload {
    status: 'idle' | 'running' | 'done' | 'failed' | 'blocked';
    engines?: InstallEngineEntry[];
    missing?: string[];
    updated_at?: string;
}

/** Preferências de compressão (Configurações → Multimídia). */
export interface MultimediaSettings {
    video_codec: string;
    video_container: string;
    video_quality: string;
    audio_codec: string;
    audio_bitrate: string;
    audio_sample_rate: number;
    audio_bit_depth: number;
    nvenc_available: boolean;
    video_codecs: Record<string, string>;
    video_containers: Record<string, string>;
    audio_codecs: Record<string, string>;
    audio_bitrates: string[];
    audio_sample_rates: number[];
    audio_bit_depths: number[];
}

/** GPU visível via nvidia-smi (+ compatibilidade pelo /healthz do runner). */
export interface GpuInfo {
    name: string;
    vram_total_mb: number;
    vram_used_mb: number;
    index?: number;
    /** true/false quando o runner está de pé; null = não sabemos. */
    supported?: boolean | null;
    free_mb?: number | null;
}

/** Política de GPU da máquina (Configurações → Hardware). */
export interface HardwareSettings {
    /** Índice escolhido; null = automático (maior VRAM compatível). */
    primary_gpu: number | null;
    runner_device?: string | null;
    gpus: GpuInfo[];
}
