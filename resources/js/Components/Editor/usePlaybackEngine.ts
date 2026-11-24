import {useCallback, useEffect, useRef, useState} from 'react';
import type {AudioRegistryEntry} from '@/Components/Editor/editorTypes';

interface PlaybackEngineOptions {
    /** <video> guia visual (sempre mudo) — dono do relógio do playhead
     * ENQUANTO o vídeo dura; após o fim dele, o relógio virtual assume. */
    videoRef: React.RefObject<HTMLVideoElement | null>;
    chapterId: number;
    videoUrl: string | null;
    /**
     * Fim do conteúdo da timeline (máx entre o vídeo e o último clip de
     * áudio/legenda). O playback roda até aqui MESMO depois do vídeo
     * acabar — pedido do dono, 24/11/2026: o projeto tem áudio/legenda
     * além do fim do vídeo e essa parte precisa tocar.
     */
    contentEnd: number;
}

/**
 * Motor de playback do editor (modelo Vegas): cada clip de áudio toca apenas
 * dentro da própria janela [start_time, end_time), posicionado em
 * media_offset + (playhead - start_time).
 *
 * Relógio: enquanto o vídeo dura, video.currentTime manda; quando o vídeo
 * acaba (ou não existe), um relógio virtual de parede assume e o playhead
 * segue até o fim do conteúdo — o vídeo fica congelado no último frame e o
 * áudio/legenda além dele continuam.
 *
 * Dono de: relógio via requestAnimationFrame, estado isPlaying/togglePlay,
 * registro dos elementos <audio> dos clips, sincronia/deriva, mudo forçado
 * do vídeo e do cookie que lembra a posição do playhead entre sessões.
 */
export function usePlaybackEngine({videoRef, chapterId, videoUrl, contentEnd}: PlaybackEngineOptions) {
    const [currentTime, setCurrentTime] = useState(0);
    const [isPlaying, setIsPlaying] = useState(false);
    const rafRef = useRef<number>(0);

    // Relógio do playhead (fonte da verdade, independente de render):
    // sem virtual = espelha video.currentTime; com virtual = relógio de
    // parede. `active` indica avançando; inativo = parado num ponto ALÉM do
    // fim do vídeo (playhead congelado no frame final da mídia).
    const nowRef = useRef(0);
    const playingRef = useRef(false);
    const virtualRef = useRef<{active: boolean; baseTime: number; basePerf: number} | null>(null);
    const contentEndRef = useRef(contentEnd);
    contentEndRef.current = contentEnd;
    // Vídeo quebrado (link perdido / codec não suportado / arquivo ausente):
    // o playback NÃO pode depender dele — o relógio virtual assume e o
    // projeto toca mesmo sem vídeo (pedido do dono, 24/11/2026)
    const videoBrokenRef = useRef(false);

    // Clips de áudio ativos: elemento + clip/faixa de origem (para
    // sincronizar a janela de tempo de cada clip com o playhead)
    const audioClipRefs = useRef<Map<string, AudioRegistryEntry>>(new Map());

    const setNow = useCallback((t: number) => {
        nowRef.current = t;
        setCurrentTime(t);
    }, []);

    const pauseAllAudio = useCallback(() => {
        audioClipRefs.current.forEach(({el}) => {
            if (!el.paused) el.pause();
            pendingPlaysRef.current.delete(el);
        });
    }, []);

    const startVirtualClock = useCallback((from: number) => {
        virtualRef.current = {active: true, baseTime: from, basePerf: performance.now()};
        playingRef.current = true;
        setIsPlaying(true);
    }, []);

    // Pausa geral: congela o relógio virtual no ponto atual (o playhead NÃO
    // volta para o frame do vídeo) e para todos os clips
    const pauseInternal = useCallback(() => {
        virtualRef.current = {active: false, baseTime: nowRef.current, basePerf: performance.now()};
        playingRef.current = false;
        setIsPlaying(false);
        videoRef.current?.pause();
        pauseAllAudio();
    }, [pauseAllAudio, videoRef]);

    // ---- Sincronia do playhead via requestAnimationFrame ----
    useEffect(() => {
        const tick = () => {
            const video = videoRef.current;
            const virtual = virtualRef.current;
            if (virtual) {
                const t = virtual.active
                    ? virtual.baseTime + (performance.now() - virtual.basePerf) / 1000
                    : virtual.baseTime;
                if (virtual.active && t >= contentEndRef.current) {
                    // Fim do conteúdo: para no fim (novo play recomeça do zero,
                    // comportamento padrão de editor de vídeo)
                    virtualRef.current = {active: false, baseTime: contentEndRef.current, basePerf: performance.now()};
                    playingRef.current = false;
                    setIsPlaying(false);
                    pauseAllAudio();
                    setNow(contentEndRef.current);
                } else {
                    setNow(t);
                }
            } else if (video) {
                setNow(video.currentTime);
            }
            rafRef.current = requestAnimationFrame(tick);
        };
        rafRef.current = requestAnimationFrame(tick);

        return () => cancelAnimationFrame(rafRef.current);
    }, [pauseAllAudio, setNow, videoRef]);

    // A posição na mídia é sempre media_offset + (playhead - start_time).
    // Importante: usa o relógio AO VIVO (nowRef, atualizado a cada tick) —
    // não o estado React, que pode atrasar um frame em renders pesados.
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
        const now = nowRef.current;
        const nowMs = performance.now();
        const playing = playingRef.current;

        audioClipRefs.current.forEach(({ el, clip, track }) => {
            el.muted = track.is_muted;
            el.volume = track.volume;

            const inRange =
                now >= clip.start_time && now < clip.end_time;

            if (inRange && playing) {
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
    }, []);

    useEffect(() => {
        const video = videoRef.current;
        let cleanupVideo: (() => void) | null = null;

        if (video) {
            // 'play': o vídeo assume o relógio (qualquer relógio virtual sai)
            const onPlay = () => {
                virtualRef.current = null;
                playingRef.current = true;
                setIsPlaying(true);
                syncActiveAudio();
            };
            // 'pause' manual/natural: só re-sincroniza (o isPlaying é do motor,
            // que já atualizou o estado antes de pausar o vídeo)
            const onPause = () => syncActiveAudio();
            // FIM DO VÍDEO: com conteúdo além dele (áudio/legenda depois do
            // fim da mídia), o relógio virtual assume e o projeto SEGUE
            // tocando — vídeo congelado no último frame
            const onEnded = () => {
                if (contentEndRef.current > nowRef.current + 0.05) {
                    startVirtualClock(nowRef.current);
                    syncActiveAudio();
                } else {
                    pauseInternal();
                    setNow(nowRef.current);
                }
            };
            const onSync = () => syncActiveAudio();
            // Vídeo com erro (404/codec): marca quebrado e estaciona o
            // playhead no ponto atual — o tick não volta ao zero da mídia morta
            const onError = () => {
                videoBrokenRef.current = true;
                if (!virtualRef.current) {
                    virtualRef.current = {active: false, baseTime: nowRef.current, basePerf: performance.now()};
                }
            };
            // Metadata carregada de novo (ex.: trocou o vídeo): vídeo são
            const onLoadedMetadata = () => { videoBrokenRef.current = false; };

            video.addEventListener('play', onPlay);
            video.addEventListener('pause', onPause);
            video.addEventListener('ended', onEnded);
            video.addEventListener('seeked', onSync);
            video.addEventListener('ratechange', onSync);
            video.addEventListener('error', onError);
            video.addEventListener('loadedmetadata', onLoadedMetadata);
            // erro já disparado antes do listener montar (cache do browser)
            if (video.error) onError();
            cleanupVideo = () => {
                video.removeEventListener('play', onPlay);
                video.removeEventListener('pause', onPause);
                video.removeEventListener('ended', onEnded);
                video.removeEventListener('seeked', onSync);
                video.removeEventListener('ratechange', onSync);
                video.removeEventListener('error', onError);
                video.removeEventListener('loadedmetadata', onLoadedMetadata);
            };
        }

        // verificação periódica leve: entra/sai da janela de clips e drift
        const interval = window.setInterval(syncActiveAudio, 100);

        return () => {
            cleanupVideo?.();
            window.clearInterval(interval);
        };
    }, [videoUrl, syncActiveAudio, startVirtualClock, pauseInternal, setNow, videoRef]);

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

    // ---- Cookie: lembra a posição do playhead entre sessões ----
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
            const v = videoRef.current;
            if (!v) return;
            const vEnd = Number.isFinite(v.duration) && v.duration > 0 ? v.duration : null;
            if (videoBrokenRef.current) {
                // vídeo quebrado: playhead (virtual) direto no tempo salvo
                virtualRef.current = {active: false, baseTime: saved, basePerf: performance.now()};
            } else if (vEnd !== null && saved >= vEnd - 0.05) {
                // posição salva além do fim do vídeo: congela a mídia no
                // último frame e o playhead (virtual) fica no tempo salvo
                try { v.currentTime = Math.max(0, vEnd - 0.05); } catch { /* ignore */ }
                virtualRef.current = {active: false, baseTime: saved, basePerf: performance.now()};
            } else {
                virtualRef.current = null;
                try { v.currentTime = saved; } catch { /* ignore */ }
            }
            setNow(saved);
        };
        // o vídeo pode não ter carregado ainda; aplica quando tiver metadata
        if (video.readyState >= 1) apply();
        else video.addEventListener('loadedmetadata', apply, { once: true });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [videoUrl, setNow]);

    // Salva a posição continuamente (durante o playback — vídeo OU virtual)
    useEffect(() => {
        const interval = window.setInterval(() => {
            if (playingRef.current) {
                setPosCookie(nowRef.current);
            }
        }, 2000);
        return () => window.clearInterval(interval);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Salva ao sair da página
    useEffect(() => {
        const onSave = () => setPosCookie(nowRef.current);
        window.addEventListener('beforeunload', onSave);
        return () => window.removeEventListener('beforeunload', onSave);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const togglePlay = useCallback(() => {
        if (playingRef.current) {
            pauseInternal();
            return;
        }

        let from = nowRef.current;
        // Playhead no fim do conteúdo: recomeça do zero (padrão de editor)
        if (from >= contentEndRef.current - 0.05) from = 0;

        const video = videoRef.current;
        const vEnd = video && Number.isFinite(video.duration) && video.duration > 0 ? video.duration : null;

        if (video && !videoBrokenRef.current && (vEnd === null || from < vEnd - 0.05)) {
            // Dentro do vídeo: o próprio vídeo é o relógio
            virtualRef.current = null;
            playingRef.current = true;
            setIsPlaying(true);
            try {
                if (Math.abs(video.currentTime - from) > 0.05) video.currentTime = from;
            } catch { /* metadata ainda não carregada */ }
            void video.play().catch(() => {
                // vídeo não tocou (link perdido/codec/autoplay): o projeto
                // segue pelo relógio virtual — áudio/legenda não dependem dele
                startVirtualClock(from);
                syncActiveAudio();
            });
            return;
        }

        // Além do vídeo (ou sem vídeo): congela a mídia no último frame e o
        // relógio virtual segue do ponto pedido
        if (video && vEnd !== null && video.readyState >= 1) {
            try { video.currentTime = Math.max(0, vEnd - 0.05); } catch { /* ignore */ }
        }
        startVirtualClock(from);
        syncActiveAudio();
    }, [pauseInternal, startVirtualClock, syncActiveAudio, videoRef]);

    // ESC = pausar a timeline sempre (regra do dono)
    const pausePlayback = useCallback(() => {
        if (!playingRef.current) return;
        pauseInternal();
    }, [pauseInternal]);

    const seekTo = useCallback(
        (time: number) => {
            const video = videoRef.current;
            const clamped = Math.max(0, Math.min(contentEndRef.current, time));
            const vEnd = video && Number.isFinite(video.duration) && video.duration > 0 ? video.duration : null;

            if (video && !videoBrokenRef.current && (vEnd === null || clamped < vEnd - 0.05)) {
                // Dentro do vídeo: seek normal (o vídeo segue como relógio)
                virtualRef.current = null;
                try { video.currentTime = clamped; } catch { /* ignore */ }
            } else {
                // Além do vídeo: congela a mídia no último frame e o playhead
                // (relógio virtual, parado) fica no tempo pedido
                if (video && vEnd !== null && video.readyState >= 1) {
                    try { video.currentTime = Math.max(0, vEnd - 0.05); } catch { /* ignore */ }
                }
                virtualRef.current = {active: false, baseTime: clamped, basePerf: performance.now()};
            }
            setNow(clamped);
            // o motor de playback reposiciona apenas os clips ativos na nova posição
            syncActiveAudio();
        },
        [setNow, syncActiveAudio, videoRef],
    );

    return {
        currentTime,
        setCurrentTime,
        seekTo,
        isPlaying,
        togglePlay,
        pausePlayback,
        syncActiveAudio,
        registerAudioClip,
        unregisterAudioClip,
        attachAudioEvents,
    };
}
