import type {TrackData} from '@/Components/Editor/Timeline';

/** Voz canônica do usuário (mesmo payload do ChapterController, campo voices). */
export interface LocalVoiceData {
    id: number;
    name: string;
    avatar: string | null;
    avatar_url: string | null;
    example_text: string | null;
    fish_audio_voice_id?: string | null;
    /** Engines em que a voz está disponível (binding pronto). */
    engines?: string[];
    capabilities?: {fish: boolean; local: boolean; sts: boolean; fish_voice_id: string | null};
    description?: string | null;
    reference_audio_path?: string | null;
    /** Campos do card completo de voz (mesmo formato da página Vozes). */
    language?: string | null;
    tags?: string[];
    created_at?: string;
    updated_at?: string;
    /** Prévia do ElevenLabs (binding) — funciona como amostra do card. */
    preview_url?: string | null;
}

export interface EngineData {
    id: string;
    label: string;
    kind: string;
    configured: boolean;
    styles: Record<string, string>;
}

export interface EnvProfileData {
    profile?: string;
    gpu_name?: string | null;
    device_hint?: Record<string, string>;
}

/** Emoção catalogada (autocomplete "[") com nome nos idiomas da UI. */
export interface EmotionData {
    id: number;
    emotion_br: string;
    emotion_en: string;
    emotion_es: string;
    emotion_fr: string;
    emotion_ch: string;
}

/** Entrada do registro de elementos <audio> por clip (chave `${track.id}-${clip.id}`). */
export interface AudioRegistryEntry {
    el: HTMLAudioElement;
    clip: TrackData['clips'][number];
    track: TrackData;
}

/** Escala horizontal da timeline (px por segundo de vídeo). */
export const PIXELS_PER_SECOND = 40;

/** Duração mínima de um clip após split/trim (segundos). */
export const MIN_CLIP_DURATION = 0.2;

export const formatTime = (seconds: number): string => {
    const m = Math.floor(seconds / 60);
    const s = Math.floor(seconds % 60);
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
};

/** H:mm:ss.mss sempre com horas (transporte do editor, pedido 20/11/2026). */
export const formatTimeWithMs = (seconds: number): string => {
    if (!Number.isFinite(seconds) || seconds < 0) seconds = 0;
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    const s = Math.floor(seconds % 60);
    const ms = Math.round((seconds % 1) * 1000);
    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}.${String(ms).padStart(3, '0')}`;
};

/** Marcador da timeline (linha azul nomeada no tempo do capítulo). */
export interface TimelineMarkerData {
    id: number;
    time: number;
    name: string;
}

/** Trecho selecionado na timeline (inicial/final) — o único exportado. */
export interface ExportRange {
    start: number;
    end: number;
}
