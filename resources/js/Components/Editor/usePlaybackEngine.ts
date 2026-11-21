import {useCallback, useEffect, useRef, useState} from 'react';
import type {AudioRegistryEntry} from '@/Components/Editor/editorTypes';

interface PlaybackEngineOptions {
    /** <video> guia visual (sempre mudo) — dono do relógio do playhead. */
    videoRef: React.RefObject<HTMLVideoElement | null>;
    chapterId: number;
    videoUrl: string | null;
}

/**
 * Motor de playback do editor (modelo Vegas): o <video> manda no playhead e
 * cada clip de áudio toca apenas dentro da própria janela [start_time,
 * end_time), posicionado em media_offset + (playhead - start_time).
 *
 * Dono de: relógio via requestAnimationFrame, registro dos elementos <audio>
 * dos clips, sincronia/deriva, mudo forçado do vídeo e do cookie que lembra
 * a posição do playhead entre sessões.
 */
export function usePlaybackEngine({videoRef, chapterId, videoUrl}: PlaybackEngineOptions) {
    const [currentTime, setCurrentTime] = useState(0);
    const rafRef = useRef<number>(0);

    // Clips de áudio ativos: elemento + clip/faixa de origem (para
    // sincronizar a janela de tempo de cada clip com o playhead)
    const audioClipRefs = useRef<Map<string, AudioRegistryEntry>>(new Map());

    // ---- Sincronia do playhead via requestAnimationFrame ----
    useEffect(() => {
        const tick = () => {
            const video = videoRef.current;
            if (video) {
                setCurrentTime(video.currentTime);
            }
            rafRef.current = requestAnimationFrame(tick);
        };
        rafRef.current = requestAnimationFrame(tick);

        return () => cancelAnimationFrame(rafRef.current);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // A posição na mídia é sempre media_offset + (playhead - start_time).
    // Importante: usa video.currentTime AO VIVO (não o estado React, que
    // pode atrasar um frame em renders pesados — buscar com tempo atrasado
    // faz o áudio "rebobinar" audívelmente, ex: "es-estou").
    const lastSeekRef = useRef(new Map<string, number>());
    // elementos com play() pendente: o play é assíncrono e el.paused continua
    // true até o 'playing' disparar — re-chamar play() a cada tick reinicia
    // o buffer em loop (áudio picotado/lento). Só re-dispara após 'playing'.
    const pendingPlaysRef = useRef(new Set<HTMLAudioElement>());

    // Callbacks estáveis para o AudioClipPlayer (refs estáveis = o React
    // não desanexa/reatacha o <audio> a cada render do playhead)
    const registerAudioClip = useCallback(
        (key: string, entry: AudioRegistryEntry) => {
            audioClipRefs.current.set(key, entry);
        },
        [],
    );
    const unregisterAudioClip = useCallback(
        (key: string) => {
            const stale = audioClipRefs.current.get(key);
            if (stale) {
                stale.el.pause();
                pendingPlaysRef.current.delete(stale.el);
                audioClipRefs.current.delete(key);
            }
        },
        [],
    );
    const attachAudioEvents = useCallback(
        (el: HTMLAudioElement) => {
            // quando o play() pendente de fato vira som, libera o elemento
            el.onplaying = () => pendingPlaysRef.current.delete(el);
            el.onpause = () => pendingPlaysRef.current.delete(el);
        },
        [],
    );

    const syncActiveAudio = useCallback(() => {
        const video = videoRef.current;
        if (!video) return;

        const now = video.currentTime;
        const nowMs = performance.now();

        audioClipRefs.current.forEach(({ el, clip, track }) => {
            el.muted = track.is_muted;
            el.volume = track.volume;

            const inRange =
                now >= clip.start_time && now < clip.end_time;

            if (inRange && !video.paused && !video.ended) {
                const target = clip.media_offset + (now - clip.start_time);
                const key = `${track.id}-${clip.id}`;

                if (el.paused && !pendingPlaysRef.current.has(el)) {
                    pendingPlaysRef.current.add(el);
                    // inicia EXATAMENTE na posição correta da mídia. Sem
                    // metadata carregada (readyState 0 — comum após F5 com
                    // dezenas de <audio>), dar play antes do seek faz o clip
                    // tocar DESDE O INÍCIO do arquivo (offset perdido, bug
                    // 20/11/2026): espera loadedmetadata e posiciona primeiro
                    const startAtTarget = () => {
                        try {
                            if (Math.abs(el.currentTime - target) > 0.05) {
                                el.currentTime = target;
                            }
                        } catch { /* ignore */ }
                        void el.play().catch(() => {
                            // falha (autoplay policy etc.): libera para nova tentativa
                            pendingPlaysRef.current.delete(el);
                        });
                    };
                    if (el.readyState >= 1) {
                        startAtTarget();
                    } else {
                        el.addEventListener('loadedmetadata', startAtTarget, { once: true });
                        // rede lenta/arquivo ausente: não prende o pending
                        // para sempre (nova tentativa no próximo tick)
                        window.setTimeout(() => {
                            if (!el.paused || el.readyState >= 1) return;
                            pendingPlaysRef.current.delete(el);
                            el.removeEventListener('loadedmetadata', startAtTarget);
                        }, 3000);
                    }
                } else if (
                    // correção apenas para dessincronização REAL: drift
                    // grande, mídia pronta e sem correção recente (o seek
                    // repetido faz o áudio "engasgar" em loops de 100ms)
                    Math.abs(el.currentTime - target) > 0.5 &&
                    el.readyState >= 2 &&
                    (lastSeekRef.current.get(key) ?? 0) < nowMs - 2000
                ) {
                    try {
                        el.currentTime = target;
                        lastSeekRef.current.set(key, nowMs);
                    } catch { /* ignore */ }
                }
            } else if (!el.paused) {
                el.pause();
                pendingPlaysRef.current.delete(el);
            }
        });
    }, [videoRef]);

    useEffect(() => {
        const video = videoRef.current;
        if (!video) return;

        video.addEventListener('play', syncActiveAudio);
        video.addEventListener('pause', syncActiveAudio);
        video.addEventListener('seeked', syncActiveAudio);
        video.addEventListener('ended', syncActiveAudio);
        video.addEventListener('ratechange', syncActiveAudio);

        // verificação periódica leve: entra/sai da janela de clips e drift
        const interval = window.setInterval(syncActiveAudio, 100);

        return () => {
            video.removeEventListener('play', syncActiveAudio);
            video.removeEventListener('pause', syncActiveAudio);
            video.removeEventListener('seeked', syncActiveAudio);
            video.removeEventListener('ended', syncActiveAudio);
            video.removeEventListener('ratechange', syncActiveAudio);
            window.clearInterval(interval);
        };
    }, [videoUrl, syncActiveAudio, videoRef]);

    // O vídeo é SEMPRE mudo (apenas guia visual). A prop `muted` do JSX é
    // renderizada como atributo e o browser pode ignorá-la após re-renders
    // (problema conhecido do React); força a propriedade do elemento.
    useEffect(() => {
        const video = videoRef.current;
        if (!video) return;

        const enforceMute = () => {
            video.muted = true;
            video.volume = 0;
        };

        enforceMute();
        video.addEventListener('play', enforceMute);
        video.addEventListener('loadedmetadata', enforceMute);
        video.addEventListener('volumechange', enforceMute);

        return () => {
            video.removeEventListener('play', enforceMute);
            video.removeEventListener('loadedmetadata', enforceMute);
            video.removeEventListener('volumechange', enforceMute);
        };
    }, [videoUrl, videoRef]);

    // ---- Cookie: lembra a posição do playhead/tempo do vídeo ----
    const positionCookieName = `fishdub_pos_${chapterId}`;
    const setPosCookie = (time: number) => {
        document.cookie = `${positionCookieName}=${time}; path=/; max-age=${60 * 60 * 24 * 365}; SameSite=Lax`;
    };
    const readPosCookie = (): number | null => {
        const match = document.cookie
            .split('; ')
            .find((c) => c.startsWith(`${positionCookieName}=`));
        const value = match ? Number(match.split('=')[1]) : NaN;
        return Number.isFinite(value) && value >= 0 ? value : null;
    };

    // Restaura a posição ao montar / trocar de vídeo
    useEffect(() => {
        const saved = readPosCookie();
        const video = videoRef.current;
        if (saved === null || !video) return;
        const apply = () => {
            if (videoRef.current) videoRef.current.currentTime = saved;
            setCurrentTime(saved);
        };
        // o vídeo pode não ter carregado ainda; aplica quando tiver metadata
        if (video.readyState >= 1) apply();
        else video.addEventListener('loadedmetadata', apply, { once: true });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [videoUrl]);

    // Salva a posição continuamente (throttle leve via rAF existente)
    useEffect(() => {
        const interval = window.setInterval(() => {
            const video = videoRef.current;
            if (video && !video.paused) {
                setPosCookie(video.currentTime);
            }
        }, 2000);
        return () => window.clearInterval(interval);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Salva ao sair da página
    useEffect(() => {
        const onSave = () => {
            const video = videoRef.current;
            if (video) setPosCookie(video.currentTime);
        };
        window.addEventListener('beforeunload', onSave);
        return () => window.removeEventListener('beforeunload', onSave);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const seekTo = useCallback(
        (time: number) => {
            const video = videoRef.current;
            if (!video) return;
            video.currentTime = time;
            // o motor de playback em [currentTime] reposiciona apenas os clips
            // ativos na nova posição
            setCurrentTime(time);
            syncActiveAudio();
        },
        [syncActiveAudio, videoRef],
    );

    return {
        currentTime,
        setCurrentTime,
        seekTo,
        syncActiveAudio,
        registerAudioClip,
        unregisterAudioClip,
        attachAudioEvents,
    };
}
