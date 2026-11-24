import { appAlert, appConfirm, DialogHost } from '@/Components/Dialog';
import AppSidebar from '@/Components/AppSidebar';
import Modal from '@/Components/Modal';
import AudioClipPlayer from '@/Components/Editor/AudioClipPlayer';
import BatchVoiceModal from '@/Components/Editor/BatchVoiceModal';
import ChooseVoiceModal from '@/Components/Editor/ChooseVoiceModal';
import ClipHistoryModal from '@/Components/Editor/ClipHistoryModal';
import EditorHeader from '@/Components/Editor/EditorHeader';
import EditorPlayer from '@/Components/Editor/EditorPlayer';
import ExportAudioDialog, {AudioExportOptions, ExportAudioProgress} from '@/Components/Editor/ExportAudioDialog';
import GenerateAudioModal from '@/Components/Editor/GenerateAudioModal';
import GenerationStepsModal from '@/Components/Editor/GenerationStepsModal';
import {buildModalSteps, type PlanStep} from '@/Components/Editor/generationSteps';
import ReferenceVoiceModal, {AddReferenceVoiceModal, ReferenceVoiceOption} from '@/Components/Editor/ReferenceVoiceModal';
import AppendReferenceModal from '@/Components/Editor/AppendReferenceModal';
import Timeline, { TrackData } from '@/Components/Editor/Timeline';
import TranscribeModal, {ApplyTranscriptionModal} from '@/Components/Editor/TranscribeModal';
import {useAutosave} from '@/Components/Editor/useAutosave';
import {
    MIN_CLIP_DURATION,
    PIXELS_PER_SECOND,
} from '@/Components/Editor/editorTypes';
import type {
    ChapterRef,
    EmotionData,
    EngineData,
    EnvProfileData,
    ExportRange,
    LocalVoiceData,
    TimelineMarkerData,
} from '@/Components/Editor/editorTypes';
import {usePlaybackEngine} from '@/Components/Editor/usePlaybackEngine';
import {useTrackUndo} from '@/Components/Editor/useTrackUndo';
import {startJobPolling} from '@/Components/Editor/useJobPolling';
import { Head, router, useForm } from '@inertiajs/react';
import { usePage } from '@inertiajs/react';
import axios from 'axios';
import {Captions, Download, Loader2, X} from 'lucide-react';
import {useTranslation} from 'react-i18next';
import {
    ChangeEvent,
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';

interface Props {
    project: { id: number; name: string };
    chapter: {
        id: number;
        name: string;
        original_video_path: string;
        video_url: string | null;
        audio_url: string | null;
        duration_seconds: number;
    };
    chapters: ChapterRef[];
    tracks: TrackData[];
    voices: LocalVoiceData[];
    categories: { id: number; name: string }[];
    emotions: EmotionData[];
    engines: EngineData[];
    engineDefault: string;
    /** Modelos de geração Fish Audio (radios do modal Gerar Áudio). */
    fishModels: { id: string; label: string }[];
    fishModel: string;
    /** Engines STS + default (modal de passos TTS→STS). */
    stsEngines?: { id: string; label: string; kind: string; configured: boolean }[];
    stsDefault?: string;
    /** Modelos Whisper já baixados no cache (TranscribeModal). */
    downloadedWhisperModels?: string[];
    envProfile: EnvProfileData | null;
    generationStrategy: string;
    usedVoices: { id: number; fish_audio_voice_id: string; name: string; avatar_url: string | null }[];
    /** Marcadores da timeline do capítulo (linha azul nomeada). */
    markers?: TimelineMarkerData[];
    previousChapter: ChapterRef | null;
    nextChapter: ChapterRef | null;
}

export default function Editor({
    project,
    chapter,
    chapters,
    tracks,
    voices,
    categories,
    emotions,
    engines,
    engineDefault,
    fishModels,
    fishModel,
    stsEngines = [],
    stsDefault = '',
    downloadedWhisperModels = [],
    envProfile,
    generationStrategy,
    usedVoices,
    markers: initialMarkers = [],
    previousChapter,
    nextChapter,
}: Props) {
    const {t} = useTranslation();
    const videoRef = useRef<HTMLVideoElement>(null);
    const subtitleInputRef = useRef<HTMLInputElement>(null);
    const audioFileInputRef = useRef<HTMLInputElement>(null);
    const [importTargetTrackId, setImportTargetTrackId] = useState<number | null>(null);
    const [importAudioTargetTrackId, setImportAudioTargetTrackId] = useState<number | null>(null);
    const status = usePage().props.status as string | undefined;
    const [selectedTrackId, setSelectedTrackId] = useState<number | null>(null);
    const [selectedClip, setSelectedClip] = useState<{ clipId: number; trackId: number } | null>(null);
    const [exportingAudio, setExportingAudio] = useState(false);
    const [mixingDown, setMixingDown] = useState(false);
    const [videoExport, setVideoExport] = useState<{
        active: boolean;
        progress: number;
        frame: number | null;
        fps: number | null;
        totalFrames: number | null;
    } | null>(null);
    const [splittingStems, setSplittingStems] = useState(false);
    const [showTranscribeModal, setShowTranscribeModal] = useState(false);
    const [transcribing, setTranscribing] = useState(false);
    const [transcriptionReady, setTranscriptionReady] = useState<{
        id: number;
        segments_count: number;
        duration_seconds: number | null;
    } | null>(null);
    const [showApplyModal, setShowApplyModal] = useState(false);

    // ---- Estado local das faixas/clips (fonte de verdade otimista) ----
    const [localTracks, setLocalTracks] = useState<TrackData[]>(tracks);
    const localTracksRef = useRef<TrackData[]>(tracks);

    // ---- Duração da timeline (pedido do dono, 24/11/2026): o projeto dura
    // até o que terminar POR ÚLTIMO — o vídeo OU o último clip de áudio/
    // legenda. Áudio/legenda além do fim do vídeo continuam tocando (o motor
    // de playback assume um relógio virtual após o fim da mídia). A folga de
    // régua além do fim do conteúdo é onde se arrasta/inclui mídia nova para
    // estender a timeline (o contentEnd cresce junto).
    const contentEnd = Math.max(
        chapter.duration_seconds,
        ...localTracks.flatMap((t) => t.clips.map((c) => c.end_time)),
    );
    const TIMELINE_HEADROOM_SECONDS = 120;
    const timelineDuration = contentEnd + TIMELINE_HEADROOM_SECONDS;

    // ---- Marcadores da timeline (linha azul) e trecho para exportação ----
    const [markers, setMarkers] = useState<TimelineMarkerData[]>(initialMarkers);
    const [exportRange, setExportRange] = useState<ExportRange | null>(null);

    const createMarker = (time: number, name: string) => {
        axios
            .post(
                route('chapters.markers.store', [project.id, chapter.id]),
                { time, name },
                { headers: { Accept: 'application/json' } },
            )
            .then(({ data }) => {
                setMarkers((prev) => [...prev, data.marker].sort((a, b) => a.time - b.time));
            })
            .catch(() => {});
    };

    const deleteMarker = (id: number) => {
        setMarkers((prev) => prev.filter((m) => m.id !== id));
        axios
            .delete(route('chapters.markers.destroy', [project.id, chapter.id, id]), {
                headers: { Accept: 'application/json' },
            })
            .catch(() => {});
    };

    // "Ir para o marcador" (lista do transporte): seek + a timeline centraliza
    const [markerFocus, setMarkerFocus] = useState<{ time: number; nonce: number } | null>(null);
    const seekToMarker = (time: number) => {
        seekTo(time);
        setMarkerFocus({ time, nonce: Date.now() });
    };

    useEffect(() => {
        setLocalTracks(tracks);
    }, [tracks]);

    localTracksRef.current = localTracks;

    // ---- Motor de playback (playhead, sincronia de áudio, cookie) ----
    const {
        currentTime,
        seekTo,
        isPlaying,
        togglePlay,
        pausePlayback,
        syncActiveAudio,
        registerAudioClip,
        unregisterAudioClip,
        attachAudioEvents,
    } = usePlaybackEngine({
        videoRef,
        chapterId: chapter.id,
        videoUrl: chapter.video_url,
        contentEnd,
    });

    // ---- Undo/Redo ----
    // Persiste o estado restaurado: sincroniza cada faixa no banco (sem reload)
    const syncTracksToBackend = (state: TrackData[]) => {
        state.forEach((t) => {
            void axios.post(
                route('tracks.syncClips', [project.id, chapter.id, t.id]),
                {
                    clips: t.clips
                        .filter((c) => c.id > 0)
                        .map((c) => ({
                            id: c.id,
                            start_time: c.start_time,
                            end_time: c.end_time,
                            media_offset: c.media_offset,
                        })),
                },
            );
        });
    };

    const {pushUndo, undo, redo, canUndo, canRedo} = useTrackUndo({
        localTracksRef,
        setLocalTracks,
        persist: syncTracksToBackend,
    });

    // ---- Excluir clip selecionado ----
    const deleteClip = (trackId: number, clipId: number) => {
        pushUndo();
        setLocalTracks((prev) =>
            prev.map((t) =>
                t.id === trackId
                    ? { ...t, clips: t.clips.filter((c) => c.id !== clipId) }
                    : t,
            ),
        );
        setSelectedClip(null);
        router.delete(
            route('clips.destroy', [project.id, chapter.id, trackId, clipId]),
            { preserveScroll: true, preserveState: true },
        );
    };

    // ---- Autosave ----
    const buildAutosavePayload = useCallback(
        () => ({
            tracks: localTracksRef.current.map((track, index) => ({
                id: track.id,
                name: track.name,
                is_muted: track.is_muted,
                volume: track.volume,
                position: index,
                clips: track.clips
                    .filter((c) => c.id > 0) // ignora clips temporários de split otimista
                    .map((c) => ({
                        id: c.id,
                        start_time: c.start_time,
                        end_time: c.end_time,
                        media_offset: c.media_offset,
                    })),
            })),
        }),
        [],
    );

    const {dirty, lastSavedAt, markDirty} = useAutosave({
        buildPayload: buildAutosavePayload,
        autosaveUrl: route('tracks.autosave', [project.id, chapter.id]),
    });

    // ---- Modal Escolher Locutor ----
    const [voiceModalTrackId, setVoiceModalTrackId] = useState<number | null>(null);
    const [linkingVoice, setLinkingVoice] = useState(false);
    // Espelho local de `voices`: vozes adotadas em sessão (voices.adopt)
    // não voltam via preserveState e eram omitidas do modal Gerar Áudio
    const [localVoices, setLocalVoices] = useState<LocalVoiceData[]>(voices);

    // ---- Modal Voz de Referência (timbre-alvo do STS por track) ----
    const [referenceVoiceTrackId, setReferenceVoiceTrackId] = useState<number | null>(null);
    // "+ voz de referência (Existente)": clip cujo áudio será acrescentado
    // à voz de referência escolhida no modal (até completar 60 s)
    const [appendReferenceClip, setAppendReferenceClip] = useState<{trackId: number; clipId: number} | null>(null);
    // Cadastro de referência a partir de um clip da timeline: áudio do clip +
    // frame do vídeo no playhead já preparados (abre o modal pré-preenchido)
    const [preparedReferenceVoice, setPreparedReferenceVoice] = useState<{ audio: File; avatar: File } | null>(null);
    const [preparingReferenceVoice, setPreparingReferenceVoice] = useState(false);

    // ---- Modal Gerar Áudio (clip de legenda) ----
    const [generateAudioClip, setGenerateAudioClip] = useState<{ trackId: number; clipId: number } | null>(null);
    // Modelo de geração Fish padrão do usuário (setting fish_model): o
    // prop chega do servidor; escolha no modal vira o novo padrão
    const [fishModelState, setFishModelState] = useState<string>(fishModel);

    // Escolha do modelo no modal persiste POR BAIXO (setting fish_model, a
    // mesma das configurações) sem recarregar nada — as próximas aberturas
    // do modal já trazem ele pré-selecionado (regra do dono, 07/11/2026)
    const changeFishModel = (model: string) => {
        setFishModelState(model);
        void axios.post(route('settings.engines.fish-model.store'), {model})
            .catch(() => {/* silencioso: a geração não depende do save */});
    };
    // Progresso da geração (modal bloqueante): plano do job com as etapas
    // necessárias — ejeção/carga do motor, TTS e STS (mesma UX da tela TTS)
    const [genSteps, setGenSteps] = useState<{
        steps: PlanStep[];
        stage: string | null;
        status: string;
        error: string | null;
        engineId: string;
    } | null>(null);
    const [generatingAudio, setGeneratingAudio] = useState(false);
    // Status dos motores locais (/models/status): alimenta o círculo
    // verde/cinza (carregado) do modal Gerar Áudio
    const [engineStatuses, setEngineStatuses] = useState<Record<string, string | null>>({});

    const refreshEngineStatuses = () => {
        axios
            .get(route('models.status'))
            .then(({data}) => {
                // Resposta: {engine: {status: 'ready'|'idle'|..., ...}} —
                // guarda só o status por engine (alimento do círculo verde/cinza)
                const statuses: Record<string, string | null> = {};
                for (const [id, entry] of Object.entries(data ?? {})) {
                    statuses[id] = (entry as {status?: string} | null)?.status ?? null;
                }
                setEngineStatuses(statuses);
            })
            .catch(() => undefined);
    };

    // Ao abrir o editor e ao abrir o modal de geração: status fresco
    useEffect(() => {
        refreshEngineStatuses();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // ---- Modal Histórico de Áudios (clip de áudio, duplo clique) ----
    const [historyClip, setHistoryClip] = useState<{ trackId: number; clipId: number } | null>(null);

    // Estratégia tts_sts: pré-carrega o modelo do STS (ex.: Seed-VC) ao abrir
    // o editor — o usuário já optou por STS, o load em segundo plano evita
    // esperar a carga na hora de gerar. Dispara uma vez só.
    useEffect(() => {
        if (generationStrategy !== 'tts_sts') return;

        axios.post(route('models.preloadSts')).catch(() => {
            // silencioso: se o serviço não subir, a geração tenta de novo
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // ---- Remover vídeo ----
    const removeVideo = async () => {
        const confirmed = await appConfirm(t('editor.remove_video.confirm'), {danger: true, confirmLabel: t('editor.remove_video.button')});
        if (!confirmed) return;
        router.delete(route('chapters.video.destroy', [project.id, chapter.id]));
    };

    // ---- Clip: atualizar (texto/tempos) ----
    const updateClip = (trackId: number, clipId: number, payload: { content?: string; start_time?: number; end_time?: number }) => {
        setLocalTracks((prev) =>
            prev.map((t) =>
                t.id === trackId
                    ? {
                          ...t,
                          clips: t.clips.map((c) => (c.id === clipId ? { ...c, ...payload } : c)),
                      }
                    : t,
            ),
        );
        router.patch(
            route('clips.update', [project.id, chapter.id, trackId, clipId]),
            payload,
            { preserveScroll: true, preserveState: true },
        );
    };

    // ---- Clip: trim (redimensionar bordas, modelo Vegas) ----
    // Borda esquerda muda qual trecho da mídia o clip exibe (media_offset);
    // borda direita apenas estende/encurta a exibição.
    const resizeClip = (trackId: number, clipId: number, newStart: number, newEnd: number) => {
        setLocalTracks((prev) =>
            prev.map((t) =>
                t.id === trackId
                    ? {
                          ...t,
                          clips: t.clips.map((c) => {
                              if (c.id !== clipId) return c;
                              const newOffset =
                                  c.media_offset + (newStart - c.start_time);
                              return {
                                  ...c,
                                  start_time: newStart,
                                  end_time: newEnd,
                                  media_offset: Math.max(0, Math.round(newOffset * 1000) / 1000),
                              };
                          }),
                      }
                    : t,
            ),
        );
        // recalcula o offset também no backend (payload completo)
        const track = localTracksRef.current.find((t) => t.id === trackId);
        const clip = track?.clips.find((c) => c.id === clipId);
        if (clip) {
            const newOffset = Math.max(
                0,
                Math.round((clip.media_offset + (newStart - clip.start_time)) * 1000) / 1000,
            );
            router.patch(
                route('clips.update', [project.id, chapter.id, trackId, clipId]),
                { start_time: newStart, end_time: newEnd, media_offset: newOffset },
                { preserveScroll: true, preserveState: true },
            );
        }
    };

    // (Sem pré-carga: abrir o editor NÃO liga mais o modelo local padrão —
    // serviços sobem sozinhos apenas quando uma geração os usa)

    // ---- Clip legenda: gerar/regenerar áudio ----
    const generateClipAudio = (trackId: number, clipId: number) => {
        setGenerateAudioClip({ trackId, clipId });
    };

    // ---- Clip de áudio gerado por IA: regerar áudio ----
    const regenerateClipAudio = (trackId: number, clipId: number) => {
        setGenerateAudioClip({ trackId, clipId });
    };

    const openClipHistory = (trackId: number, clipId: number) => {
        setHistoryClip({ trackId, clipId });
    };

    // ---- Converter timbre do clip com STS (T5): usa a voz de referência
    // vinculada à faixa — disparo direto, sem modal de escolha de voz ----
    const [convertingVoice, setConvertingVoice] = useState(false);

    const startConvertVoice = (trackId: number, clipId: number) => {
        setConvertingVoice(true);

        // Tolerante a falhas transitórias: só desiste após 3 seguidas
        const poller = startJobPolling<{status: string; error?: string | null}>({
            statusUrlFor: (generationId) => route('clips.generateAudio.status', generationId),
            maxFailures: 3,
            authLostOn401: true,
            onAuthLost: () => {
                setConvertingVoice(false);
                window.location.reload();
            },
            onStatus: (data, api) => {
                if (data.status === 'ready') {
                    api.stop();
                    setConvertingVoice(false);
                    router.reload();
                } else if (data.status === 'failed') {
                    api.stop();
                    setConvertingVoice(false);
                    appAlert(data.error ?? t('editor.convert_voice.failed'));
                }
            },
            onGiveUp: () => {
                setConvertingVoice(false);
                appAlert(t('editor.convert_voice.status_poll_failed'));
            },
        });

        axios
            .post(
                route('clips.convertVoice', [project.id, chapter.id, trackId, clipId]),
                {},
                {headers: {Accept: 'application/json'}},
            )
            .then(({data}) => poller.begin(data.generation))
            .catch((error) => {
                let message = t('editor.convert_voice.start_failed');
                if (axios.isAxiosError(error) && error.response?.data?.message) {
                    message = error.response.data.message;
                }
                setConvertingVoice(false);
                appAlert(message);
            });
    };

    const confirmGenerateAudio = (
        text: string,
        voiceId: number,
        targetTrackId: number,
        prosody: {speed: number; pitch: number} | null = null,
        engine?: string,
        model?: string | null,
    ) => {
        if (!generateAudioClip) return;
        setGeneratingAudio(true);

        // Modal bloqueante de progresso (todas as engines): o plano chega do
        // job — ejeção/carga do motor local, TTS e STS quando houver
        const ttsEngineId = engine ?? engineDefault;
        setGenSteps({steps: [], stage: null, status: 'queued', error: null, engineId: ttsEngineId});

        // Legenda: gera novo clip na faixa do locutor (targetTrackId).
        // Áudio gerado por IA: regenera o próprio clip (voice_id direto).
        const sourceTrack = localTracks.find((t) => t.id === generateAudioClip.trackId);
        const isRegeneration = sourceTrack?.type === 'audio';

        const routeName = isRegeneration ? 'clips.regenerateAudio' : 'clips.generateAudio';
        const params = [project.id, chapter.id, generateAudioClip.trackId, generateAudioClip.clipId];
        const payload: Record<string, unknown> = isRegeneration
            ? {text, voice_id: voiceId, engine, model}
            : {text, voice_id: voiceId, target_track_id: targetTrackId, engine, model};
        // Prosódia (velocidade/tom) só existe no Fish Audio — engines sem a
        // UI ficam com os padrões do backend
        if (prosody) {
            payload.speed = prosody.speed;
            payload.pitch = prosody.pitch;
        }

        // Polling do job assíncrono (engines cloud e locais, UX única).
        // Tolerante a falhas transitórias: só desiste após 3 erros seguidos
        // (a geração continua no servidor mesmo se o polling cair)
        const poller = startJobPolling<{
            status: string;
            error?: string | null;
            steps?: PlanStep[];
            stage?: string | null;
        }>({
            statusUrlFor: (generationId) => route('clips.generateAudio.status', generationId),
            maxFailures: 3,
            authLostOn401: true,
            // 401 = sessão expirada: sem chance de recuperar neste polling —
            // encerra, libera a tela e recarrega (leva ao login quando
            // necessário; a geração segue no servidor)
            onAuthLost: () => {
                setGeneratingAudio(false);
                setGenSteps(null);
                window.location.reload();
            },
            onStatus: (data, api) => {
                if (data.status === 'ready') {
                    api.stop();
                    setGeneratingAudio(false);
                    setGenSteps(null);
                    setGenerateAudioClip(null);
                    refreshEngineStatuses();
                    // Atualiza os dados SEM remontar a tela: sem reset de
                    // scroll/zoom/tempo da timeline (regra do dono, 07/11/2026)
                    router.reload({ preserveScroll: true, preserveState: true });
                } else if (data.status === 'failed') {
                    api.stop();
                    setGeneratingAudio(false);
                    // modal permanece aberto mostrando o erro
                    setGenSteps((current) => current
                        ? {...current, status: 'failed', error: data.error ?? t('editor.generate_audio.failed')}
                        : current);
                } else {
                    // queued/loading/processing: acompanha o plano de etapas
                    setGenSteps((current) => current
                        ? {
                            ...current,
                            steps: (data.steps ?? []) as PlanStep[],
                            stage: data.stage ?? current.stage,
                            status: String(data.status ?? current.status),
                        }
                        : current);
                }
            },
            onGiveUp: () => {
                setGeneratingAudio(false);
                setGenSteps(null);
                appAlert(t('editor.generate_audio.status_poll_failed'));
            },
        });

        axios
            .post(route(routeName, params), payload, {headers: {Accept: 'application/json'}})
            .then(({data}) => poller.begin(data.generation))
            .catch((error) => {
                let message = t('editor.generate_audio.failed');
                if (axios.isAxiosError(error) && error.response?.data?.message) {
                    message = error.response.data.message;
                }
                setGenSteps(null);
                setGeneratingAudio(false);

                // Clip fantasma: a legenda foi re-importada (o import recria
                // os clips com ids novos) e a tela ainda tinha o id antigo —
                // recarrega para os ids frescos, senão o erro repete
                if (message.includes('[App\\Models\\TrackClip]')) {
                    void appAlert(t('editor.clip_gone_reload'), {danger: true})
                        .then(() => window.location.reload());
                    return;
                }

                appAlert(message);
            });
    };

    // ---- Clip: criar novo (Adicionar Texto) ----
    const createClip = (trackId: number, content: string, startTime: number) => {
        router.post(
            route('clips.store', [project.id, chapter.id, trackId]),
            { content, start_time: startTime, end_time: startTime + 3 },
            { preserveScroll: true },
        );
    };

    // ---- Excluir faixa ----
    const deleteTrack = (trackId: number) => {
        router.delete(route('tracks.destroy', [project.id, chapter.id, trackId]));
    };

    // ---- Exportações (download nativo do browser) ----
    const exportSrt = (trackId: number) => {
        window.location.href = route('tracks.exportSrt', [project.id, chapter.id, trackId]);
    };

    // ---- Salvar áudio (regra do dono, 06/11/2026): diálogo de formato →
    // seletor de lugar/nome → conversão em tela → grava e avisa ----
    const [audioExportDialog, setAudioExportDialog] = useState<{
        mode: 'track' | 'mixdown';
        trackId?: number;
        defaultName: string;
    } | null>(null);
    const [audioExportProgress, setAudioExportProgress] = useState<{done: boolean} | null>(null);

    const openTrackExport = (trackId: number) => {
        const track = localTracks.find((t) => t.id === trackId);
        setAudioExportDialog({mode: 'track', trackId, defaultName: track?.name ?? chapter.name});
    };
    const openMixdownDialog = () => {
        setAudioExportDialog({mode: 'mixdown', defaultName: `${chapter.name} - mixdown`});
    };

    const sanitizeExportFilename = (name: string) =>
        name.replace(/[\\/:*?"<>|]/g, '').trim().slice(0, 150) || 'audio';

    /** Grava o blob no seletor (Chrome/Edge) ou download padrão (Firefox). */
    const writeExportedFile = async (filename: string, fileHandle: unknown, url: string) => {
        const blob = await (await fetch(url)).blob();
        if (fileHandle && typeof (fileHandle as {createWritable?: unknown}).createWritable === 'function') {
            const writable = await (fileHandle as {createWritable: () => Promise<{write: (b: Blob) => Promise<void>; close: () => Promise<void>}>}).createWritable();
            await writable.write(blob);
            await writable.close();
            return;
        }
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = filename;
        a.click();
        URL.revokeObjectURL(a.href);
    };

    const runAudioExport = async (opts: AudioExportOptions) => {
        const dialog = audioExportDialog;
        if (!dialog) return;

        const ext = ({flac: '.flac', wav: '.wav', mp3: '.mp3', m4a: '.m4a', mka: '.mka'} as Record<string, string>)[opts.format] ?? '.flac';
        const filename = sanitizeExportFilename(opts.filename) + ext;

        // Tipo do arquivo no seletor: sem `types` o Windows abria "Todos os
        // arquivos" e sem a extensão (pedido do dono, 24/11/2026). O accept
        // (MIME + extensão) garante o filtro certo e o sufixo no nome
        const mime = ({flac: 'audio/flac', wav: 'audio/wav', mp3: 'audio/mpeg', m4a: 'audio/mp4', mka: 'audio/x-matroska'} as Record<string, string>)[opts.format] ?? 'audio/flac';
        const saveTypes = [{
            description: t('editor.export_audio.file_type', {format: opts.format.toUpperCase()}),
            accept: {[mime]: [ext]},
        }];

        // 1) Lugar + nome ANTES de converter: showSaveFilePicker exige o
        // gesto do clique (transient activation expira após o await)
        let fileHandle: unknown = null;
        if (typeof (window as unknown as {showSaveFilePicker?: unknown}).showSaveFilePicker === 'function') {
            try {
                fileHandle = await (window as unknown as {
                    showSaveFilePicker: (o: {suggestedName: string; types?: {description: string; accept: Record<string, string[]>}[]}) => Promise<unknown>;
                }).showSaveFilePicker({suggestedName: filename, types: saveTypes});
            } catch {
                return; // usuário cancelou o seletor → cancela a exportação
            }
        }

        setAudioExportDialog(null);
        setAudioExportProgress({done: false});
        setExportingAudio(dialog.mode === 'track');
        setMixingDown(dialog.mode === 'mixdown');

        const params = {
            format: opts.format,
            codec: opts.format === 'mka' ? opts.codec : undefined,
            sample_rate: opts.sampleRate,
            bitrate: opts.bitrate,
            bit_depth: opts.format === 'wav' ? opts.bitDepth : undefined,
        };

        try {
            const url = await new Promise<string>((resolve, reject) => {
                const poller = startJobPolling<{status: string; url?: string; error?: string | null}>({
                    statusUrlFor: dialog.mode === 'track'
                        ? (id) => route('tracks.exportAudio.status', [project.id, chapter.id, dialog.trackId as number, id])
                        : (id) => route('chapters.mixdown.status', [project.id, chapter.id, id]),
                    onStatus: (data, api) => {
                        if (data.status === 'ready' && data.url) {
                            api.stop();
                            resolve(data.url);
                        } else if (data.status === 'failed') {
                            api.stop();
                            reject(new Error(data.error ?? t('editor.export_audio.failed')));
                        }
                    },
                    onGiveUp: () => reject(new Error(t('editor.export_audio.status_poll_failed'))),
                });

                // Trecho selecionado na timeline (inicial/final): vale tanto
                // para o mixdown quanto para o Salvar Áudio de uma faixa
                const rangeParams = exportRange ? { start: exportRange.start, end: exportRange.end } : {};
                const request = dialog.mode === 'track'
                    ? axios.get(route('tracks.exportAudio', [project.id, chapter.id, dialog.trackId]), {params: {...params, ...rangeParams}})
                    : axios.post(route('chapters.mixdown', [project.id, chapter.id]), {
                        ...params,
                        ...rangeParams,
                    });

                request.then(({data}) => {
                    if (data.status === 'ready' && data.url) {
                        // exportação cacheada: download imediato
                        resolve(data.url);
                    } else {
                        poller.begin(data.id);
                    }
                }).catch((error) => {
                    let message = dialog.mode === 'track'
                        ? t('editor.export_audio.start_failed')
                        : t('editor.mixdown.start_failed');
                    if (axios.isAxiosError(error) && error.response?.data?.message) {
                        message = error.response.data.message;
                    }
                    reject(new Error(message));
                });
            });

            await writeExportedFile(filename, fileHandle, url);
            setExportingAudio(false);
            setMixingDown(false);
            setAudioExportProgress({done: true});
            setTimeout(() => setAudioExportProgress(null), 1600);
        } catch (error) {
            setExportingAudio(false);
            setMixingDown(false);
            setAudioExportProgress(null);
            appAlert(error instanceof Error ? error.message : t('editor.export_audio.failed'), {danger: true});
        }
    };

    // ---- Exportação de vídeo (vídeo + mix da timeline, codecs da Multimídia) ----
    const exportVideo = async () => {
        if (videoExport?.active) return;
        setVideoExport({active: true, progress: 0, frame: null, fps: null, totalFrames: null});

        const poller = startJobPolling<{status: string; url?: string; error?: string | null; progress?: number; meta?: {frame?: number | null; fps?: number | null; total_frames?: number | null}}>({
            statusUrlFor: (exportId) => route('chapters.videoExport.status', [project.id, chapter.id, exportId]),
            intervalMs: 1000,
            onStatus: (data, api) => {
                const meta = data.meta ?? {};
                if (data.status === 'ready' && data.url) {
                    api.stop();
                    setVideoExport(null);
                    window.location.href = data.url;
                } else if (data.status === 'failed') {
                    api.stop();
                    setVideoExport(null);
                    appAlert(data.error ?? t('editor.video_export.failed'));
                } else {
                    setVideoExport({
                        active: true,
                        progress: data.progress ?? 0,
                        frame: meta.frame ?? null,
                        fps: meta.fps ?? null,
                        totalFrames: meta.total_frames ?? null,
                    });
                }
            },
            onGiveUp: () => {
                setVideoExport(null);
                appAlert(t('editor.video_export.status_poll_failed'));
            },
        });

        try {
            const { data } = await axios.post(
                route('chapters.videoExport', [project.id, chapter.id]),
                // Trecho selecionado na timeline (inicial/final): só ele é
                // exportado; sem seleção, o capítulo inteiro
                exportRange ? { start: exportRange.start, end: exportRange.end } : {},
            );
            if (data.status === 'ready' && data.url) {
                poller.stop();
                setVideoExport(null);
                window.location.href = data.url;
            } else {
                poller.begin(data.id);
            }
        } catch (error) {
            let message = t('editor.video_export.start_failed');
            if (axios.isAxiosError(error) && error.response?.data?.message) {
                message = error.response.data.message;
            }
            setVideoExport(null);
            appAlert(message);
        }
    };

    // ---- Atalhos de teclado ----
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const inField =
                e.target instanceof HTMLInputElement ||
                e.target instanceof HTMLTextAreaElement;
            if (inField) return;

            // Ctrl+Z = desfazer
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') {
                e.preventDefault();
                if (e.shiftKey) {
                    redo(); // Ctrl+Shift+Z = refazer
                } else {
                    undo();
                }
                return;
            }

            // 'S' = Split do clip sob o playhead
            if (e.key.toLowerCase() === 's') {
                e.preventDefault();
                handleSplitAtPlayhead(selectedTrackId);
                return;
            }

            // Delete = excluir clip selecionado
            if ((e.key === 'Delete' || e.key === 'Backspace') && selectedClip) {
                e.preventDefault();
                deleteClip(selectedClip.trackId, selectedClip.clipId);
                return;
            }

            // ESC = pausar a timeline (o espaço alterna play/pause; o ESC
            // sempre paraliza — regra do dono)
            if (e.key === 'Escape') {
                e.preventDefault();
                pausePlayback();
                return;
            }

            if (e.code === 'Space' && !(e.target instanceof HTMLInputElement) && !(e.target instanceof HTMLTextAreaElement)) {
                e.preventDefault();
                togglePlay();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [togglePlay, pausePlayback, localTracks, currentTime, selectedTrackId, selectedClip]);

    // ---- Upload do vídeo ----
    const fileInputRef = useRef<HTMLInputElement>(null);
    const {
        setData: setVideoData,
        post: postVideo,
        processing: uploading,
        errors: videoErrors,
    } = useForm<{ video: File | null; duration_seconds: number }>({
        video: null,
        duration_seconds: 0,
    });

    const handleSelectVideo = (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;

        const probe = document.createElement('video');
        probe.preload = 'metadata';
        probe.onloadedmetadata = () => {
            setVideoData('duration_seconds', Math.round(probe.duration));
            URL.revokeObjectURL(probe.src);
        };
        probe.src = URL.createObjectURL(file);

        setVideoData('video', file);
        void postVideo(route('chapters.video', [project.id, chapter.id]), {
            forceFormData: true,
        });
    };

    // ---- Tracks ----
    const addTrack = (type: 'audio' | 'subtitle') => {
        router.post(
            route('tracks.store', [project.id, chapter.id]),
            {
                type,
                name: type === 'audio' ? t('editor.tracks.new_audio_name') : t('editor.tracks.new_subtitle_name'),
            },
            { preserveScroll: true },
        );
    };

    const toggleMute = (track: TrackData) => {
        router.patch(
            route('tracks.update', [project.id, chapter.id, track.id]),
            { is_muted: !track.is_muted },
            { preserveScroll: true },
        );
    };

    // ---- Renomear faixa (persiste imediatamente) ----
    const renameTrack = (trackId: number, name: string) => {
        setLocalTracks((prev) =>
            prev.map((t) => (t.id === trackId ? { ...t, name } : t)),
        );
        router.patch(
            route('tracks.update', [project.id, chapter.id, trackId]),
            { name },
            { preserveScroll: true, preserveState: true },
        );
    };

    // ---- Volume da faixa (0-1; autosave persiste) ----
    const changeVolume = (trackId: number, volume: number) => {
        setLocalTracks((prev) =>
            prev.map((t) =>
                t.id === trackId ? { ...t, volume: Math.round(volume * 100) / 100 } : t,
            ),
        );
        markDirty();
    };

    // ---- Reordenar faixas (Drag & Drop vertical) ----
    const reorderTracks = (orderedIds: number[]) => {
        // Atualização otimista local
        setLocalTracks((prev) => {
            const byId = new Map(prev.map((t) => [t.id, t]));
            return orderedIds
                .map((id) => byId.get(id))
                .filter((t): t is TrackData => Boolean(t));
        });

        router.post(
            route('tracks.reorder', [project.id, chapter.id]),
            { order: orderedIds },
            { preserveScroll: true, preserveState: true },
        );
    };

    // ---- Mover clip horizontalmente (drag) ----
    const moveClip = (trackId: number, clipId: number, newStart: number) => {
        pushUndo();
        // Atualização otimista local
        setLocalTracks((prev) =>
            prev.map((track) => {
                if (track.id !== trackId) return track;
                return {
                    ...track,
                    clips: track.clips.map((clip) => {
                        if (clip.id !== clipId) return clip;
                        const dur = clip.end_time - clip.start_time;
                        return {
                            ...clip,
                            start_time: newStart,
                            end_time: newStart + dur,
                        };
                    }),
                };
            }),
        );

        router.patch(
            route('clips.move', [project.id, chapter.id, trackId, clipId]),
            { start_time: newStart },
            { preserveScroll: true, preserveState: true },
        );
    };

    // ---- Mover clip entre faixas do mesmo tipo ----
    const moveClipToTrack = (clipId: number, fromTrackId: number, toTrackId: number, newStart: number) => {
        pushUndo();
        // atualização otimista: remove da faixa origem, adiciona na destino
        setLocalTracks((prev) => {
            let movedClip: TrackData['clips'][number] | undefined;
            const without = prev.map((t) => {
                if (t.id !== fromTrackId) return t;
                movedClip = t.clips.find((c) => c.id === clipId);
                return { ...t, clips: t.clips.filter((c) => c.id !== clipId) };
            });
            if (!movedClip) return prev;
            const dur = movedClip.end_time - movedClip.start_time;
            const updated: typeof movedClip = {
                ...movedClip,
                start_time: newStart,
                end_time: newStart + dur,
            };
            return without.map((t) =>
                t.id === toTrackId ? { ...t, clips: [...t.clips, updated] } : t,
            );
        });

        router.post(
            route('clips.moveToTrack', [project.id, chapter.id, fromTrackId, clipId, toTrackId]),
            { start_time: newStart },
            { preserveScroll: true, preserveState: true },
        );
    };

    // ---- Split (tecla 'S') no clip sob o playhead ----
    const splitClipAt = (
        trackId: number,
        clipId: number,
        splitAt: number,
    ): boolean => {
        const track = localTracks.find((t) => t.id === trackId);
        const clip = track?.clips.find((c) => c.id === clipId);
        if (!track || !clip) return false;

        if (
            splitAt <= clip.start_time + MIN_CLIP_DURATION ||
            splitAt >= clip.end_time - MIN_CLIP_DURATION
        ) {
            return false;
        }

        pushUndo();

        // Atualização otimista: divide localmente
        const tempId = -Date.now(); // id temporário negativo
        setLocalTracks((prev) =>
            prev.map((t) => {
                if (t.id !== trackId) return t;
                return {
                    ...t,
                    clips: t.clips.flatMap((c) => {
                        if (c.id !== clipId) return [c];
                        return [
                            { ...c, end_time: splitAt },
                            {
                                ...c,
                                id: tempId,
                                start_time: splitAt,
                                media_offset:
                                    c.media_offset + (splitAt - c.start_time),
                            },
                        ];
                    }),
                };
            }),
        );

        // Persiste no banco (sem reload; o estado local otimista já reflete o
        // split) e reconcilia o id TEMPORÁRIO da metade direita com o id real
        // do banco — sem isso, trim/move seguintes batem em id inexistente
        // (404) e o autosave ignora o clip (bug do 20/11/2026)
        axios
            .post(
                route('clips.split', [project.id, chapter.id, trackId, clipId]),
                { split_at: splitAt },
                { headers: { Accept: 'application/json' } },
            )
            .then(({ data }) => {
                setLocalTracks((prev) =>
                    prev.map((t) =>
                        t.id === trackId
                            ? {
                                ...t,
                                clips: t.clips.map((c) =>
                                    c.id === tempId
                                        ? { ...c, id: data.right_id }
                                        : c,
                                ),
                            }
                            : t,
                    ),
                );
            })
            .catch(() => {/* o estado otimista permanece; o usuário re-tenta */});

        return true;
    };

    const handleSplitAtPlayhead = (selectedTrackId: number | null) => {
        const round = Math.round(currentTime * 1000) / 1000;
        if (selectedTrackId !== null) {
            // Split apenas na faixa selecionada
            const track = localTracks.find((t) => t.id === selectedTrackId);
            const clip = track?.clips.find(
                (c) => currentTime > c.start_time && currentTime < c.end_time,
            );
            if (clip) splitClipAt(track!.id, clip.id, round);
            return;
        }
        // Sem seleção: comportamento antigo (primeira faixa sob o playhead)
        for (const track of localTracks) {
            if (track.type === 'video') continue;
            const clip = track.clips.find(
                (c) => currentTime > c.start_time && currentTime < c.end_time,
            );
            if (clip && splitClipAt(track.id, clip.id, round)) return;
        }
    };

    // ---- Importar Legenda (context menu em faixa de legenda) ----
    const importSubtitle = (trackId: number) => {
        setImportTargetTrackId(trackId);
        subtitleInputRef.current?.click();
    };

    // ---- Importar por ARQUIVO (usado pelo input e pelo drag & drop) ----
    const importSubtitleFile = (trackId: number, file: File) => {
        const data = new FormData();
        data.append('subtitle', file);
        router.post(route('tracks.importSubtitle', [project.id, chapter.id, trackId]), data, {
            forceFormData: true,
            preserveScroll: true,
            onError: (errors) => {
                void appAlert(errors.subtitle ?? t('editor.import_failed'), {danger: true});
            },
        });
    };

    const importAudioFile = (trackId: number, file: File, startTime: number) => {
        const data = new FormData();
        data.append('audio', file);
        data.append('start_time', String(Math.round(startTime * 1000) / 1000));
        router.post(route('tracks.importAudio', [project.id, chapter.id, trackId]), data, {
            forceFormData: true,
            preserveScroll: true,
            onError: (errors) => {
                void appAlert(errors.audio ?? t('editor.import_failed'), {danger: true});
            },
        });
    };

    // ---- Arrastar arquivo do sistema para a timeline ----
    const handleTimelineDropFile = (track: TrackData, file: File, dropTime: number) => {
        const isAudio = /\.(mp3|flac|wav|aac|ogg|opus|wma|m4a|mp4a|weba)$/i.test(file.name);
        const isSubtitle = /\.(srt|ass|ssa)$/i.test(file.name);

        if (track.type === 'audio' && isAudio) {
            // Áudio entra no PONTO onde o arquivo foi solto
            importAudioFile(track.id, file, dropTime);
            return;
        }
        if (track.type === 'subtitle' && isSubtitle) {
            importSubtitleFile(track.id, file);
            return;
        }
        if (isAudio) void appAlert(t('editor.drop_audio_on_audio_track'), {danger: true});
        else if (isSubtitle) void appAlert(t('editor.drop_subtitle_on_subtitle_track'), {danger: true});
        else void appAlert(t('editor.drop_unsupported_file'), {danger: true});
    };

    const handleSubtitleSelected = (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file || importTargetTrackId === null) return;
        importSubtitleFile(importTargetTrackId, file);
        setImportTargetTrackId(null);
    };

    // ---- Importar Áudio (context menu em faixa de áudio) ----
    const importAudio = (trackId: number) => {
        setImportAudioTargetTrackId(trackId);
        audioFileInputRef.current?.click();
    };

    const handleAudioFileSelected = (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file || importAudioTargetTrackId === null) return;
        // Via menu: entra no playhead (mesmo comportamento de antes)
        importAudioFile(importAudioTargetTrackId, file, currentTime);
        setImportAudioTargetTrackId(null);
    };

    // ---- Split Vocal/Instrumental (context menu em faixa de áudio vazia) ----
    const splitStems = () => {
        router.post(
            route('chapters.splitStems', [project.id, chapter.id]),
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    // status message chega via props flash 'status'
                },
            },
        );
    };

    // ---- Transcrição do capítulo (WhisperX) ----
    const startTranscription = (model: string, language: string) => {
        setShowTranscribeModal(false);
        setTranscribing(true);

        const poller = startJobPolling<{
            status: string;
            error?: string | null;
            segments_count?: number;
            duration_seconds?: number | null;
        }>({
            statusUrlFor: (transcriptionId) => route('chapters.transcription.status', [project.id, chapter.id, transcriptionId]),
            intervalMs: 3000,
            onStatus: (data, api, jobId) => {
                if (data.status === 'ready') {
                    api.stop();
                    setTranscribing(false);
                    setTranscriptionReady({
                        id: jobId,
                        segments_count: data.segments_count ?? 0,
                        duration_seconds: data.duration_seconds ?? null,
                    });
                    // Abre direto a opção de importar a legenda na timeline
                    setShowApplyModal(true);
                } else if (data.status === 'failed') {
                    api.stop();
                    setTranscribing(false);
                    appAlert(data.error ?? t('editor.transcription.failed'));
                }
            },
            onGiveUp: () => {
                setTranscribing(false);
                appAlert(t('editor.transcription.status_poll_failed'));
            },
        });

        axios
            .post(
                route('chapters.transcribe', [project.id, chapter.id]),
                { model, language },
                { headers: { Accept: 'application/json' } },
            )
            .then(({ data }) => poller.begin(data.id))
            .catch((error) => {
                const message = error.response?.data?.message ?? t('editor.transcription.start_failed');
                setTranscribing(false);
                appAlert(message);
            });
    };

    // ---- Separar Vocal/Instrumental (context menu em um clip de áudio) ----
    const splitClipStems = (trackId: number, clipId: number, mode: 'vocal' | 'instrumental' | 'both') => {
        if (splittingStems) return;
        setSplittingStems(true);

        const poller = startJobPolling<{status: string; error?: string | null}>({
            statusUrlFor: (splitId) => route('clips.splitStems.status', [project.id, chapter.id, splitId]),
            intervalMs: 3000,
            onStatus: (data, api) => {
                if (data.status === 'ready') {
                    api.stop();
                    setSplittingStems(false);
                    router.reload();
                } else if (data.status === 'failed') {
                    api.stop();
                    setSplittingStems(false);
                    appAlert(data.error ?? t('editor.split_stems.failed'));
                }
            },
            onGiveUp: () => {
                setSplittingStems(false);
                appAlert(t('editor.split_stems.status_poll_failed'));
            },
        });

        axios
            .post(
                route('clips.splitStems', [project.id, chapter.id, trackId, clipId]),
                { mode },
            )
            .then(({ data }) => {
                if (data.status === 'ready') {
                    setSplittingStems(false);
                    router.reload();
                } else {
                    poller.begin(data.id);
                }
            })
            .catch((error) => {
                let message = t('editor.split_stems.start_failed');
                if (axios.isAxiosError(error) && error.response?.data?.message) {
                    message = error.response.data.message;
                }
                setSplittingStems(false);
                appAlert(message);
            });
    };

    // ---- Escolher Locutor ----
    const chooseVoice = (trackId: number) => {
        setVoiceModalTrackId(trackId);
    };

    // ---- Gerar Voz em lote (menu de contexto da faixa de áudio) ----
    const [batchVoiceTrackId, setBatchVoiceTrackId] = useState<number | null>(null);
    // Faixa aguardando o locutor: o menu avisou e abriu o Escolher Locutor;
    // ao vincular a voz, o lote abre automaticamente (regra do dono,
    // 15/11/2026)
    const [pendingBatchTrackId, setPendingBatchTrackId] = useState<number | null>(null);

    const startBatchVoice = (trackId: number) => {
        const track = localTracks.find((t) => t.id === trackId);
        if (track && track.voice_id === null) {
            setPendingBatchTrackId(trackId);
            void appAlert(t('batch_voice.please_choose_speaker')).then(() => {
                setVoiceModalTrackId(trackId);
            });
            return;
        }
        setBatchVoiceTrackId(trackId);
    };

    /** Depois de vincular o locutor: se o pedido veio do lote, abre-o. */
    const afterVoiceLinked = (trackId: number) => {
        setPendingBatchTrackId((pending) => {
            if (pending === trackId) {
                setBatchVoiceTrackId(trackId);
                return null;
            }
            return pending;
        });
    };

    const closeBatchVoice = (ran: boolean) => {
        setBatchVoiceTrackId(null);
        if (ran) {
            // Os áudios regenerados chegam pelo reload SEM remontar a tela
            // (scroll/zoom/tempo da timeline preservados — regra do dono)
            router.reload({ preserveScroll: true, preserveState: true });
        }
    };

    // ---- Vincular voz canônica local à faixa (sem adopt) ----
    const confirmLocalVoice = (voiceId: number) => {
        if (voiceModalTrackId === null) return;
        setLinkingVoice(true);

        const voice = voices.find((v) => v.id === voiceId);
        if (!voice) {
            setLinkingVoice(false);
            return;
        }

        setLocalTracks((prev) =>
            prev.map((t) =>
                t.id === voiceModalTrackId
                    ? {...t, voice_id: voice.id, avatar: voice.avatar_url ?? null}
                    : t,
            ),
        );

        router.patch(
            route('tracks.update', [project.id, chapter.id, voiceModalTrackId]),
            {voice_id: voice.id, avatar: voice.avatar_url ?? null},
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => {
                    setLinkingVoice(false);
                    setVoiceModalTrackId(null);
                    afterVoiceLinked(voiceModalTrackId);
                },
            },
        );
    };

    // ---- Voz de referência da track (botão direito no cabeçalho, TTS+STS) ----
    const openReferenceVoiceModal = (trackId: number) => {
        setReferenceVoiceTrackId(trackId);
    };

    // Voz de referência a partir de um clip de áudio da timeline: o backend
    // recorta o trecho do corte (media_offset + duração) em um MP3 gravado
    // na pasta de áudio do capítulo (chapters.referenceAudio) e captura o
    // frame do vídeo na posição ATUAL do playhead (avatar) — o modal abre
    // preenchido com o trecho, nunca a mídia inteira da faixa.
    const generateReferenceVoiceFromClip = async (trackId: number, clipId: number) => {
        const track = localTracks.find((t) => t.id === trackId);
        const clip = track?.clips.find((c) => c.id === clipId);
        if (!track || !clip?.media_path) return;

        setPreparingReferenceVoice(true);
        try {
            const baseName = (clip.media_path.split('/').pop() ?? 'clip-audio').replace(/\.[^.]+$/, '');
            const [cutRes, frameRes] = await Promise.all([
                axios.post(route('chapters.referenceAudio', [project.id, chapter.id]), {clip_id: clip.id}, {responseType: 'blob'}),
                axios.post(
                    route('chapters.referenceFrame', [project.id, chapter.id]),
                    {time: videoRef.current?.currentTime ?? currentTime},
                    {responseType: 'blob'},
                ),
            ]);
            setPreparedReferenceVoice({
                audio: new File([cutRes.data], `${baseName}-trecho.mp3`, {type: 'audio/mpeg'}),
                avatar: new File([frameRes.data], 'frame.jpg', {type: 'image/jpeg'}),
            });
        } catch {
            await appAlert(t('editor.reference_voice.prepare_failed'));
        } finally {
            setPreparingReferenceVoice(false);
        }
    };

    const confirmReferenceVoice = (voice: ReferenceVoiceOption | null) => {
        if (referenceVoiceTrackId === null) return;

        setLocalTracks((prev) =>
            prev.map((t) =>
                t.id === referenceVoiceTrackId
                    ? {
                        ...t,
                        reference_voice_id: voice?.id ?? null,
                        reference_voice: voice ?? null,
                    }
                    : t,
            ),
        );

        router.patch(
            route('tracks.update', [project.id, chapter.id, referenceVoiceTrackId]),
            {reference_voice_id: voice?.id ?? null},
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => setReferenceVoiceTrackId(null),
            },
        );
    };

    const confirmVoice = async (fishVoiceId: string) => {
        if (voiceModalTrackId === null) return;
        setLinkingVoice(true);

        try {
            // Adota a voz do Fish Audio (cria/atualiza registro local) e usa o ID local
            const response = await fetch(route('voices.adopt'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content ?? '',
                },
                body: JSON.stringify({ fish_voice_id: fishVoiceId }),
            });

            if (!response.ok) throw new Error(t('editor.link_voice.failed'));
            const json = await response.json();

            setLocalVoices((prev) => {
                if (prev.some((v) => v.id === json.id)) return prev;
                return [...prev, {
                    id: json.id,
                    name: json.name,
                    avatar: null,
                    avatar_url: json.avatar ?? null,
                    example_text: null,
                }];
            });

            // Atualização otimista local
            setLocalTracks((prev) =>
                prev.map((t) =>
                    t.id === voiceModalTrackId
                        ? { ...t, voice_id: json.id, avatar: json.avatar ?? null }
                        : t,
                ),
            );

            router.patch(
                route('tracks.update', [project.id, chapter.id, voiceModalTrackId]),
                { voice_id: json.id, avatar: json.avatar ?? null },
                {
                    preserveScroll: true,
                    preserveState: true,
                    onFinish: () => {
                        setLinkingVoice(false);
                        setVoiceModalTrackId(null);
                        afterVoiceLinked(voiceModalTrackId);
                    },
                },
            );
        } catch {
            setLinkingVoice(false);
        }
    };

    // Mapa trackId -> nome da voz vinculada
    const voiceNames = useMemo(() => {
        const names: Record<number, string> = {};
        for (const track of localTracks) {
            if (track.voice_id !== null) {
                const voice = voices.find((v) => v.id === track.voice_id);
                if (voice) names[track.id] = voice.name;
            }
        }
        return names;
    }, [localTracks, localVoices]);

    // Mapa trackId -> avatar da voz (URL salva no track ou da voz local)
    const voiceAvatars = useMemo(() => {
        const avatars: Record<number, string> = {};
        for (const track of localTracks) {
            if (track.type !== 'audio') continue;
            const localVoice = track.voice_id !== null
                ? voices.find((v) => v.id === track.voice_id)
                : null;
            const avatar = track.avatar ?? localVoice?.avatar_url ?? null;
            if (avatar) avatars[track.id] = avatar;
        }
        return avatars;
    }, [localTracks, localVoices]);

    // Blocos de legenda do capítulo: quando a faixa de áudio NÃO tem áudio
    // gerado, o lote gera cada bloco da legenda como áudio nela (um a um,
    // regra do dono 15/11/2026) — ordenados pelo tempo de início
    const batchSubtitleItems = useMemo(() => {
        const items: {clipId: number; trackId: number; text: string; startTime: number}[] = [];
        for (const track of localTracks) {
            if (track.type !== 'subtitle') continue;
            for (const clip of track.clips) {
                if (clip.content) {
                    items.push({clipId: clip.id, trackId: track.id, text: clip.content, startTime: clip.start_time});
                }
            }
        }
        return items.sort((a, b) => a.startTime - b.startTime);
    }, [localTracks]);

    const hasVideo = Boolean(chapter.video_url);

    // Locutores disponíveis: vozes vinculadas às faixas de áudio
    const speakers = useMemo(() => {
        const list: {
            trackId: number;
            trackName: string;
            voiceId: number;
            voiceName: string;
            avatarUrl: string | null;
            engines: string[];
        }[] = [];
        for (const track of localTracks) {
            if (track.type !== 'audio' || track.voice_id === null) continue;
            const voice = voices.find((v) => v.id === track.voice_id);
            if (!voice) continue;
            list.push({
                trackId: track.id,
                trackName: track.name,
                voiceId: voice.id,
                voiceName: voice.name,
                avatarUrl: track.avatar ?? voice.avatar_url ?? null,
                engines: voice.engines ?? [],
            });
        }
        return list;
    }, [localTracks, localVoices]);

    // Faixa-alvo quando nenhuma track tem voz compatível com o motor (o
    // áudio gerado precisa de uma faixa para aterrissar): qualquer faixa de
    // áudio comum — nunca o "Áudio Original" do vídeo, salvo única opção
    const fallbackTrackId = useMemo(() => {
        const audioTracks = localTracks.filter((t) => t.type === 'audio');
        return (audioTracks.find((t) => t.name !== 'Áudio Original') ?? audioTracks[0])?.id ?? null;
    }, [localTracks]);

    // Engines com a flag `loaded` (círculo verde/cinza) para o modal Gerar
    // Áudio. Memoizada: identidade ESTÁVEL entre renders — o modal reseta as
    // seleções quando a prop engines muda de identidade, e criar um array
    // novo a cada render do Editor zeraria voz/engine/texto do usuário
    const generateAudioEngines = useMemo(
        () =>
            engines.map((engine) => ({
                ...engine,
                // verde = modelo local CARREGADO / nuvem com chave
                loaded: engine.kind === 'local'
                    ? engineStatuses[engine.id] === 'ready'
                    : engine.configured,
            })),
        [engines, engineStatuses],
    );

    // Elementos de áudio: um por clip de áudio com media_path
    const audioClipElements = localTracks
        .filter((t) => t.type === 'audio')
        .flatMap((t) =>
            t.clips
                .filter((c) => c.media_path && c.id > 0)
                .map((c) => (
                    <AudioClipPlayer
                        key={`audio-clip-${t.id}-${c.id}`}
                        track={t}
                        clip={c}
                        register={registerAudioClip}
                        unregister={unregisterAudioClip}
                        attachEvents={attachAudioEvents}
                    />
                )),
        );

    // Legenda ativa no tempo atual (para exibir sobre o vídeo). Faixas de
    // legenda ocultas (is_muted — botão de olho no cabeçalho) não exibem
    const activeSubtitle = useMemo(() => {
        for (const track of localTracks) {
            if (track.type !== 'subtitle' || track.is_muted) continue;
            const clip = track.clips.find(
                (c) => currentTime >= c.start_time && currentTime < c.end_time,
            );
            if (clip?.content) return clip.content;
        }
        return null;
    }, [localTracks, currentTime]);

    // Autosave periódico: o hook useAutosave já cuida do intervalo de 1
    // minuto e do beforeunload beacon — nada a fazer aqui.

    return (
        <div className="flex h-screen overflow-hidden bg-gray-950 text-white">
            <AppSidebar />

            <div id="editor-root" className="flex h-screen min-w-0 flex-1 flex-col overflow-hidden">
            <Head title={t('editor.page_title', {name: chapter.name})} />


            {status && (
                <div id="editor-status-toast" className="absolute right-4 top-16 z-50 rounded-lg border border-sky-500/30 bg-sky-500/10 px-4 py-2.5 text-sm text-sky-300 shadow-xl">
                    {status}
                </div>
            )}

            {transcribing && (
                <div id="transcribing-toast" className="absolute right-4 top-16 z-50 flex items-center gap-2 rounded-lg border border-sky-500/30 bg-gray-900/95 px-4 py-2.5 text-sm text-sky-300 shadow-xl">
                    <Loader2 size={14} className="animate-spin"/>
                    {t('editor.transcribe.toast')}
                </div>
            )}

            {transcriptionReady && !transcribing && (
                <div id="transcription-ready-toast" className="absolute right-4 top-16 z-50 max-w-sm rounded-lg border border-emerald-500/30 bg-gray-900/95 px-4 py-3 text-sm shadow-xl">
                    <div className="flex items-start gap-2">
                        <Captions size={16} className="mt-0.5 text-emerald-400"/>
                        <div className="min-w-0 flex-1">
                            <p className="font-medium text-white">
                                {t('editor.transcription_ready.title', {count: transcriptionReady.segments_count})}
                                {transcriptionReady.duration_seconds
                                    ? ` · ${Math.round(transcriptionReady.duration_seconds)}s`
                                    : ''}
                            </p>
                            <div className="mt-2 flex gap-2">
                                <button
                                    type="button"
                                    onClick={() => setShowApplyModal(true)}
                                    className="rounded-md bg-emerald-500 px-3 py-1.5 text-xs font-semibold text-gray-950 transition hover:bg-emerald-400"
                                >
                                    {t('editor.transcription_ready.create_clips')}
                                </button>
                                <a
                                    href={route('chapters.transcription.srt', [project.id, chapter.id, transcriptionReady.id])}
                                    className="flex items-center gap-1 rounded-md border border-white/10 px-3 py-1.5 text-xs text-gray-300 transition hover:bg-white/5"
                                >
                                    <Download size={12}/>
                                    {t('editor.transcription_ready.download_srt')}
                                </a>
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={() => setTranscriptionReady(null)}
                            className="text-gray-500 transition hover:text-white"
                        >
                            <X size={14}/>
                        </button>
                    </div>
                </div>
            )}

            <EditorHeader
                project={project}
                chapter={chapter}
                chapters={chapters}
                previousChapter={previousChapter}
                nextChapter={nextChapter}
                dirty={dirty}
                lastSavedAt={lastSavedAt}
                transcribing={transcribing}
                onOpenTranscribe={() => setShowTranscribeModal(true)}
                mixingDown={mixingDown}
                onMixdown={openMixdownDialog}
                videoExportActive={videoExport?.active ?? false}
                onExportVideo={exportVideo}
                hasVideo={hasVideo}
                canUndo={canUndo}
                canRedo={canRedo}
                onUndo={undo}
                onRedo={redo}
            />

            <EditorPlayer
                videoRef={videoRef}
                chapter={chapter}
                currentTime={currentTime}
                duration={contentEnd}
                markers={markers}
                onSeekMarker={seekToMarker}
                isPlaying={isPlaying}
                activeSubtitle={activeSubtitle}
                uploading={uploading}
                videoError={videoErrors.video}
                fileInputRef={fileInputRef}
                onSelectVideo={handleSelectVideo}
                onTogglePlay={togglePlay}
                onRemoveVideo={removeVideo}
            >
                {audioClipElements}
            </EditorPlayer>

            {/* Timeline */}
            <div id="timeline-wrapper" className="flex min-h-72 flex-1 flex-col">
                <Timeline
                    tracks={localTracks}
                    duration={timelineDuration}
                    contentEnd={contentEnd}
                    currentTime={currentTime}
                    pixelsPerSecond={PIXELS_PER_SECOND}
                    onDropFile={handleTimelineDropFile}
                    hybridStsEnabled={generationStrategy === 'tts_sts'}
                    onToggleMute={toggleMute}
                    onAddTrack={addTrack}
                    onReorderTracks={reorderTracks}
                    onMoveClip={moveClip}
                    onMoveClipToTrack={moveClipToTrack}
                    onImportSubtitle={importSubtitle}
                    onImportAudio={importAudio}
                    onSplitStems={splitStems}
                    onSplitClipStems={splitClipStems}
                    onChooseVoice={chooseVoice}
                    onGenerateBatchVoice={startBatchVoice}
                    onOpenReferenceVoice={
                        generationStrategy === 'tts_sts' ? openReferenceVoiceModal : undefined
                    }
                    onSeek={seekTo}
                    voiceNames={voiceNames}
                    voiceAvatars={voiceAvatars}
                    markers={markers}
                    onCreateMarker={createMarker}
                    onDeleteMarker={deleteMarker}
                    exportRange={exportRange}
                    onExportRangeChange={setExportRange}
                    focusTime={markerFocus}
                    onRename={renameTrack}
                    onVolumeChange={changeVolume}
                    onUpdateClip={updateClip}
                    onResizeClip={resizeClip}
                    onGenerateClipAudio={generateClipAudio}
                    onRegenerateClipAudio={regenerateClipAudio}
                    onClipAudioHistory={openClipHistory}
                    onConvertClipVoice={startConvertVoice}
                    onDeleteTrack={deleteTrack}
                    onExportSrt={exportSrt}
                    onExportAudio={openTrackExport}
                    onCreateClip={createClip}
                    selectedTrackId={selectedTrackId}
                    onSelectTrack={setSelectedTrackId}
                    selectedClipId={selectedClip?.clipId ?? null}
                    onSelectClip={(clipId, trackId) => setSelectedClip(clipId ? { clipId, trackId: trackId! } : null)}
                    onDeleteClip={deleteClip}
                    hasVideo={Boolean(chapter.video_url)}
                    onGenerateReferenceVoice={generateReferenceVoiceFromClip}
                    onAppendReferenceVoice={(trackId, clipId) => setAppendReferenceClip({trackId, clipId})}
                />
            </div>

            {/* Modal: Escolher Locutor */}
            <ChooseVoiceModal
                show={voiceModalTrackId !== null}
                onClose={() => setVoiceModalTrackId(null)}
                usedVoices={usedVoices}
                localVoices={voices}
                onConfirmLocal={confirmLocalVoice}
                selectedVoiceId={
                    (localTracks.find((t) => t.id === voiceModalTrackId)
                        ?.voice_id as unknown as string) ?? null
                }
                onConfirm={confirmVoice}
                processing={linkingVoice}
            />

            {/* Modal: Gerar Voz em lote (regenera todos os áudios da faixa) */}
            <BatchVoiceModal
                show={batchVoiceTrackId !== null}
                track={localTracks.find((t) => t.id === batchVoiceTrackId) ?? null}
                voiceNames={voiceNames}
                subtitleItems={batchSubtitleItems}
                engines={generateAudioEngines}
                engineDefault={engineDefault}
                projectId={project.id}
                chapterId={chapter.id}
                fishModels={fishModels}
                fishModel={fishModelState}
                onModelChange={changeFishModel}
                emotions={emotions}
                selectedClip={selectedClip}
                onClose={closeBatchVoice}
            />

            {/* Modal: voz de referência da track (timbre-alvo do STS) */}
            <ReferenceVoiceModal
                show={referenceVoiceTrackId !== null}
                trackName={
                    localTracks.find((t) => t.id === referenceVoiceTrackId)?.name ?? ''
                }
                current={
                    localTracks.find((t) => t.id === referenceVoiceTrackId)?.reference_voice ?? null
                }
                onClose={() => setReferenceVoiceTrackId(null)}
                onSelect={confirmReferenceVoice}
            />

            {/* Modal: cadastro de voz de referência a partir de um clip da
                timeline (áudio do clip + frame do vídeo como avatar). Ao criar,
                a voz entra na biblioteca e aparece no modal de vínculo. */}
            <AppendReferenceModal
                show={appendReferenceClip !== null}
                clipId={appendReferenceClip?.clipId ?? null}
                currentReferenceId={
                    appendReferenceClip === null
                        ? null
                        : localTracks.find((t) => t.id === appendReferenceClip.trackId)?.reference_voice_id ?? null
                }
                onClose={() => setAppendReferenceClip(null)}
            />
            <AddReferenceVoiceModal
                show={preparedReferenceVoice !== null}
                initialAudio={preparedReferenceVoice?.audio ?? null}
                initialAvatar={preparedReferenceVoice?.avatar ?? null}
                onClose={() => setPreparedReferenceVoice(null)}
                onCreated={() => setPreparedReferenceVoice(null)}
            />

            {/* Modal: preparando a voz de referência do clip (baixando o
                áudio e capturando o frame do vídeo) */}
            <Modal
                show={preparingReferenceVoice}
                onClose={() => {}}
                maxWidth="md"
                dark
            >
                <div
                    id="reference-voice-wait"
                    className="flex flex-col items-center gap-4 text-center"
                    style={{ padding: '48px 32px' }}
                >
                    <Loader2 size={40} className="animate-spin text-sky-400" />
                    <h2 className="text-lg font-semibold text-white">
                        {t('editor.reference_voice.preparing')}
                    </h2>
                </div>
            </Modal>

            {/* Modal: aguardando conversão STS do clip (timbre da voz de
                referência da faixa) */}
            <Modal
                show={convertingVoice}
                onClose={() => {}}
                maxWidth="md"
                dark
            >
                <div
                    id="convert-voice-wait"
                    className="flex flex-col items-center gap-4 text-center"
                    style={{ padding: '48px 32px' }}
                >
                    <Loader2 size={40} className="animate-spin text-sky-400" />
                    <h2 className="text-lg font-semibold text-white">
                        {t('editor.wait_modal.convert_title')}
                    </h2>
                    <p className="text-sm text-gray-400">
                        {t('editor.wait_modal.convert_text')}
                    </p>
                </div>
            </Modal>

            {/* Modal: Gerar Áudio da legenda */}
            <GenerateAudioModal
                show={generateAudioClip !== null}
                initialText={
                    (() => {
                        const target = generateAudioClip;
                        if (!target) return '';
                        const track = localTracks.find((t) => t.id === target.trackId);
                        return track?.clips.find((c) => c.id === target.clipId)?.content ?? '';
                    })()
                }
                speakers={speakers}
                emotions={emotions}
                engines={generateAudioEngines}
                engineDefault={engineDefault}
                generationStrategy={generationStrategy}
                voices={voices}
                fallbackTrackId={fallbackTrackId}
                fishModels={fishModels}
                fishModel={fishModelState}
                onModelChange={changeFishModel}
                // Locutor já marcado (regra do dono): edição de áudio → a
                // faixa/voz do clip; criação → o modal casa a faixa de áudio
                // alvo (fallbackTrackId) ou a primeira disponível
                initialSpeakerTrackId={
                    (() => {
                        const target = generateAudioClip;
                        if (!target) return null;
                        const track = localTracks.find((t) => t.id === target.trackId);
                        return track?.type === 'audio' ? target.trackId : null;
                    })()
                }
                initialSpeakerVoiceId={
                    (() => {
                        const target = generateAudioClip;
                        if (!target) return null;
                        const track = localTracks.find((t) => t.id === target.trackId);
                        return track?.clips.find((c) => c.id === target.clipId)?.voice_id ?? null;
                    })()
                }
                onClose={() => setGenerateAudioClip(null)}
                onGenerate={confirmGenerateAudio}
                processing={generatingAudio}
            />

            {/* Modal bloqueante: progresso da geração (plano do job —
                ejeção/carga de motor, TTS e STS quando precisarem) */}
            {genSteps && (
                <GenerationStepsModal
                    show
                    steps={buildModalSteps(genSteps, t)}
                    error={genSteps.error}
                    onErrorDismiss={() => {
                        setGenSteps(null);
                        refreshEngineStatuses();
                    }}
                />
            )}

            {/* Modal: Transcrever áudio do capítulo */}
            <TranscribeModal
                show={showTranscribeModal}
                envProfile={envProfile}
                downloadedModels={downloadedWhisperModels}
                onClose={() => setShowTranscribeModal(false)}
                onStart={startTranscription}
            />

            <ApplyTranscriptionModal
                show={showApplyModal}
                projectId={project.id}
                chapterId={chapter.id}
                transcriptionId={transcriptionReady?.id ?? null}
                subtitleTracks={localTracks
                    .filter((t) => t.type === 'subtitle')
                    .map((t) => ({id: t.id, name: t.name}))}
                onClose={() => setShowApplyModal(false)}
                onApplied={() => {
                    setShowApplyModal(false);
                    setTranscriptionReady(null);
                }}
            />

            {/* Modal: Histórico de Áudios do clip */}
            <ClipHistoryModal
                show={historyClip !== null}
                clipId={historyClip?.clipId ?? null}
                trackId={historyClip?.trackId ?? null}
                project={project}
                chapter={chapter}
                onClose={() => setHistoryClip(null)}
            />

            {/* Input oculto para importar legenda */}
            <input
                ref={subtitleInputRef}
                type="file"
                accept=".srt,.ass,.ssa"
                className="hidden"
                onChange={handleSubtitleSelected}
            />

            {/* Input oculto para importar áudio */}
            <input
                ref={audioFileInputRef}
                type="file"
                accept=".mp3,.flac,.wav,.aac,.ogg,.opus,.wma,.m4a,audio/*"
                className="hidden"
                onChange={handleAudioFileSelected}
            />

            {/* Diálogo: Salvar áudio (faixa ou mixdown) + tela de conversão */}
            <ExportAudioDialog
                show={audioExportDialog !== null}
                mode={audioExportDialog?.mode ?? 'track'}
                defaultName={audioExportDialog?.defaultName ?? chapter.name}
                onCancel={() => setAudioExportDialog(null)}
                onSave={runAudioExport}
            />
            <ExportAudioProgress stage={audioExportProgress !== null} done={audioExportProgress?.done ?? false} />

            {/* Modal: Progresso da conversão de vídeo (percentual + fps) */}
            <Modal
                show={videoExport?.active ?? false}
                onClose={() => {}}
                maxWidth="md"
                dark
            >
                <div id="export-video-progress" className="flex flex-col items-center gap-4 p-8 text-center">
                    <Loader2 size={40} className="animate-spin text-sky-400" />
                    <h2 className="text-lg font-semibold text-white">
                        {t('editor.video_export.progress_title')}
                    </h2>
                    <p className="text-sm text-gray-400">
                        {t('editor.video_export.progress_text')}
                    </p>
                    <div className="h-2 w-full overflow-hidden rounded-full bg-white/10">
                        <div
                            id="export-video-progress-bar"
                            className="h-full rounded-full bg-sky-500 transition-all"
                            style={{width: `${Math.min(100, videoExport?.progress ?? 0)}%`}}
                        />
                    </div>
                    <p id="export-video-progress-percent" className="text-2xl font-semibold tabular-nums text-white">
                        {videoExport?.progress ?? 0}%
                    </p>
                    {videoExport?.frame !== null && videoExport?.frame !== undefined && (
                        <p className="text-xs text-gray-400">
                            {t('editor.video_export.frames', {
                                frame: videoExport.frame,
                                total: videoExport.totalFrames ?? '—',
                            })}
                        </p>
                    )}
                    {videoExport?.fps !== null && videoExport?.fps !== undefined && (
                        <p id="export-video-progress-fps" className="text-xs text-gray-500">
                            {t('editor.video_export.fps', {fps: videoExport.fps})}
                        </p>
                    )}
                </div>
            </Modal>

            {/* Modal: Aguardando separação de vocal/instrumental */}
            <Modal
                show={splittingStems}
                onClose={() => {}}
                maxWidth="md"
                dark
            >
                <div
                    id="split-stems-wait"
                    className="flex flex-col items-center gap-4 text-center"
                    style={{ padding: '48px 32px' }}
                >
                    <Loader2 size={40} className="animate-spin text-sky-400" />
                    <h2 className="text-lg font-semibold text-white">
                        {t('editor.wait_modal.split_title')}
                    </h2>
                    <p className="text-sm text-gray-400">
                        {t('editor.wait_modal.split_text')}
                    </p>
                </div>
            </Modal>
            </div>

            {/* Diálogos do sistema (appAlert/appConfirm) — nunca usar alert/confirm nativos */}
            <DialogHost />
        </div>
    );
}
