import {Check, Loader2, Move, X, ZoomIn} from 'lucide-react';
import {useEffect, useRef, useState} from 'react';

interface AvatarCropperProps {
    file: File;
    /** Lado final da imagem salva (px). */
    size?: number;
    /** Lado da moldura de recorte exibida (px). */
    frame?: number;
    onCancel: () => void;
    onCropped: (blob: Blob) => void;
}

/**
 * Editor de recorte de avatar: moldura quadrada com arraste + zoom; ao
 * confirmar, exporta SEMPRE {size}×{size} JPEG 75% (peso reduzido) —
 * independente do formato/tamanho originais.
 */
export default function AvatarCropper({file, size = 200, frame = 240, onCancel, onCropped}: AvatarCropperProps) {
    const [image, setImage] = useState<HTMLImageElement | null>(null);
    const [zoom, setZoom] = useState(1);
    const [offset, setOffset] = useState({x: 0, y: 0});
    const [exporting, setExporting] = useState(false);

    const dragStart = useRef<{x: number; y: number; ox: number; oy: number} | null>(null);

    useEffect(() => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => {
            setImage(img);
            // Escala base "cover": a imagem cobre a moldura inteira no zoom 1
            const base = Math.max(frame / img.naturalWidth, frame / img.naturalHeight);
            setOffset({
                x: (frame - img.naturalWidth * base) / 2,
                y: (frame - img.naturalHeight * base) / 2,
            });
        };
        img.src = url;

        return () => URL.revokeObjectURL(url);
    }, [file, frame]);

    if (!image) {
        return (
            <div className="flex h-40 items-center justify-center rounded-xl border border-white/10 bg-gray-900/50">
                <Loader2 size={18} className="animate-spin text-gray-500"/>
            </div>
        );
    }

    const baseScale = Math.max(frame / image.naturalWidth, frame / image.naturalHeight);
    const totalScale = baseScale * zoom;
    const drawWidth = image.naturalWidth * totalScale;
    const drawHeight = image.naturalHeight * totalScale;

    const clampOffset = (x: number, y: number) => ({
        x: Math.min(0, Math.max(frame - drawWidth, x)),
        y: Math.min(0, Math.max(frame - drawHeight, y)),
    });

    const onPointerDown = (e: React.PointerEvent<HTMLDivElement>) => {
        e.currentTarget.setPointerCapture(e.pointerId);
        dragStart.current = {x: e.clientX, y: e.clientY, ox: offset.x, oy: offset.y};
    };

    const onPointerMove = (e: React.PointerEvent<HTMLDivElement>) => {
        if (!dragStart.current) return;
        const next = clampOffset(
            dragStart.current.ox + (e.clientX - dragStart.current.x),
            dragStart.current.oy + (e.clientY - dragStart.current.y),
        );
        setOffset(next);
    };

    const endDrag = () => {
        dragStart.current = null;
    };

    const changeZoom = (value: number) => {
        // Limites/clamps com a dimensão NOVA (pós-zoom); recentra no meio
        const newWidth = image.naturalWidth * baseScale * value;
        const newHeight = image.naturalHeight * baseScale * value;
        setZoom(value);
        setOffset((current) => ({
            x: Math.min(0, Math.max(frame - newWidth, current.x + (drawWidth - newWidth) / 2)),
            y: Math.min(0, Math.max(frame - newHeight, current.y + (drawHeight - newHeight) / 2)),
        }));
    };

    const confirm = () => {
        if (exporting) return;
        setExporting(true);

        const canvas = document.createElement('canvas');
        canvas.width = size;
        canvas.height = size;
        const context = canvas.getContext('2d');
        if (!context) {
            setExporting(false);
            return;
        }

        // JPEG não tem alpha: fundo branco para PNGs com transparência
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, size, size);

        const cropSide = frame / totalScale;
        context.drawImage(
            image,
            -offset.x / totalScale,
            -offset.y / totalScale,
            cropSide,
            cropSide,
            0,
            0,
            size,
            size,
        );

        canvas.toBlob(
            (blob) => {
                setExporting(false);
                if (blob) onCropped(blob);
            },
            'image/jpeg',
            0.75,
        );
    };

    return (
        <div className="space-y-3 rounded-xl border border-white/10 bg-gray-900/50 p-4">
            <div className="flex items-center justify-center">
                <div
                    className="relative touch-none select-none overflow-hidden rounded-xl ring-2 ring-sky-400"
                    style={{width: frame, height: frame, cursor: 'grab'}}
                    onPointerDown={onPointerDown}
                    onPointerMove={onPointerMove}
                    onPointerUp={endDrag}
                    onPointerCancel={endDrag}
                >
                    <img
                        src={image.src}
                        alt="Recorte do avatar"
                        draggable={false}
                        className="pointer-events-none absolute max-w-none"
                        style={{left: offset.x, top: offset.y, width: drawWidth, height: drawHeight}}
                    />
                </div>
            </div>

            <p className="flex items-center justify-center gap-1.5 text-xs text-gray-500">
                <Move size={12}/>
                Arraste para posicionar — o quadrado é o recorte salvo
            </p>

            <div className="flex items-center gap-3">
                <ZoomIn size={14} className="shrink-0 text-gray-500"/>
                <input
                    type="range"
                    min={1}
                    max={3}
                    step={0.05}
                    value={zoom}
                    onChange={(e) => changeZoom(Number(e.target.value))}
                    className="w-full accent-sky-500"
                />
            </div>

            <div className="flex justify-end gap-2">
                <button
                    type="button"
                    onClick={onCancel}
                    className="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm text-gray-400 transition hover:text-white"
                >
                    <X size={14}/>
                    Cancelar
                </button>
                <button
                    type="button"
                    onClick={confirm}
                    disabled={exporting}
                    className="inline-flex items-center gap-1.5 rounded-md bg-sky-500 px-4 py-1.5 text-sm font-semibold text-gray-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    {exporting ? <Loader2 size={14} className="animate-spin"/> : <Check size={14}/>}
                    Usar recorte ({size}×{size})
                </button>
            </div>
        </div>
    );
}
