import {useRef, useState} from 'react';
import type {TrackData} from '@/Components/Editor/Timeline';

interface TrackUndoOptions {
    /** Espelho sempre atualizado do estado atual das faixas. */
    localTracksRef: React.MutableRefObject<TrackData[]>;
    setLocalTracks: (state: TrackData[]) => void;
    /** Persiste o estado restaurado (sincroniza cada faixa no banco). */
    persist: (state: TrackData[]) => void;
    /** Limite de passos guardados. */
    limit?: number;
}

/**
 * Undo/Redo das faixas da timeline: pilhas de snapshots do estado reativo
 * (TrackData[]). `pushUndo` deve ser chamado ANTES de cada mutação local;
 * nova ação limpa o redo. Flags canUndo/canRedo são state (não ref) para os
 * botões do header reabilitarem reativamente.
 */
export function useTrackUndo({localTracksRef, setLocalTracks, persist, limit = 50}: TrackUndoOptions) {
    const undoStack = useRef<TrackData[][]>([]);
    const redoStack = useRef<TrackData[][]>([]);
    const [canUndo, setCanUndo] = useState(false);
    const [canRedo, setCanRedo] = useState(false);

    const syncUndoFlags = () => {
        setCanUndo(undoStack.current.length > 0);
        setCanRedo(redoStack.current.length > 0);
    };

    const pushUndo = () => {
        undoStack.current.push(localTracksRef.current);
        if (undoStack.current.length > limit) undoStack.current.shift();
        redoStack.current = []; // nova ação invalida o redo
        syncUndoFlags();
    };

    const undo = () => {
        const previous = undoStack.current.pop();
        if (!previous) return;
        redoStack.current.push(localTracksRef.current);
        setLocalTracks(previous);
        persist(previous);
        syncUndoFlags();
    };

    const redo = () => {
        const next = redoStack.current.pop();
        if (!next) return;
        undoStack.current.push(localTracksRef.current);
        setLocalTracks(next);
        persist(next);
        syncUndoFlags();
    };

    return {pushUndo, undo, redo, canUndo, canRedo};
}
