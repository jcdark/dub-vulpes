import {useCallback, useEffect, useRef, useState} from 'react';
import axios from 'axios';

interface AutosaveOptions {
    /** Corpo da requisição: estado completo da timeline serializado. */
    buildPayload: () => Record<string, unknown>;
    /** Rota `tracks.autosave` do capítulo. */
    autosaveUrl: string;
    /** Cadência do salvamento em segundo plano (default 60s). */
    intervalMs?: number;
}

/**
 * Autosave da timeline: flag dirty marcada pelas mutações de volume/ordem,
 * salvamento periódico via Axios (sem reload do Inertia) e beacon no
 * beforeunload para não perder o último minuto de edições.
 */
export function useAutosave({buildPayload, autosaveUrl, intervalMs = 60000}: AutosaveOptions) {
    const [dirty, setDirty] = useState(false);
    const [lastSavedAt, setLastSavedAt] = useState<string | null>(null);
    const dirtyRef = useRef(false);

    const markDirty = useCallback(() => {
        dirtyRef.current = true;
        setDirty(true);
    }, []);

    const runAutosave = useCallback(async () => {
        if (!dirtyRef.current) return;

        try {
            const response = await axios.post(autosaveUrl, buildPayload());
            dirtyRef.current = false;
            setDirty(false);
            setLastSavedAt(
                new Date(response.data.saved_at).toLocaleTimeString(),
            );
        } catch {
            // Mantém dirty para tentar de novo no próximo ciclo
        }
    }, [autosaveUrl, buildPayload]);

    useEffect(() => {
        const interval = window.setInterval(runAutosave, intervalMs);

        // Salva ao sair da página (antes de perder o estado)
        const onBeforeUnload = () => {
            if (dirtyRef.current) {
                navigator.sendBeacon?.(
                    autosaveUrl,
                    new Blob([JSON.stringify(buildPayload())], {type: 'application/json'}),
                );
            }
        };
        window.addEventListener('beforeunload', onBeforeUnload);

        return () => {
            window.clearInterval(interval);
            window.removeEventListener('beforeunload', onBeforeUnload);
        };
    }, [runAutosave, autosaveUrl, intervalMs, buildPayload]);

    return {dirty, lastSavedAt, markDirty, runAutosave};
}
