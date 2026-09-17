import type {PlanStep} from '@/Components/Editor/generationSteps';

export interface TtsEngineOption {
    id: string;
    label: string;
    kind: 'local' | 'cloud' | string;
    configured: boolean;
    status: string | null;
    voices: { id: number; name: string; avatar_url: string | null }[];
}

export interface HybridStatus {
    enabled: boolean;
    sts_label: string | null;
}

export interface ReferenceVoiceOption {
    id: number;
    name: string;
    avatar_url: string | null;
    audio_url: string;
}

export interface TtsBookEntry {
    id: number;
    name: string;
    audios_count: number;
    created_at?: string;
}

export interface BookAudioEntry {
    id: number;
    title: string;
    engine: string | null;
    voice_name: string | null;
    reference_name: string | null;
    duration_seconds: number | null;
    audio_url: string;
    created_at?: string;
}

export interface GeneratedAudio {
    id: string;
    filename: string;
    mime: string;
    base64: string;
    engineLabel: string;
    voiceName: string;
    referenceName: string | null;
    /** Quando o áudio foi gerado (mostrado no item da lista). */
    createdAt: string;
    /** Salvamentos em livros: título escolhido + livro de destino. */
    saves: { bookId: number; bookName: string; title: string }[];
}

/** Estado do acompanhamento da geração (modal bloqueante de progresso). */
export interface GenProgress {
    /** Etapa do plano de geração calculado pelo job (só entra quando precisa). */
    steps: PlanStep[];
    stage: string | null;
    status: string;
    error: string | null;
}

export const formatDateTime = (iso: string): string =>
    new Date(iso).toLocaleString('pt-BR', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });

export const decodeBase64 = (base64: string) => {
    const binary = atob(base64);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
    return bytes;
};

export const base64ToFile = (audio: GeneratedAudio): File =>
    new File([decodeBase64(audio.base64)], audio.filename, {type: audio.mime});
