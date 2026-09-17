import { CSSProperties, ReactNode, useEffect, useRef } from 'react';

export interface ContextMenuItem {
    label: string;
    icon?: ReactNode;
    danger?: boolean;
    disabled?: boolean;
    /** Tooltip (útil para explicar por que o item está desabilitado). */
    title?: string;
    onSelect: () => void;
}

interface ContextMenuProps {
    x: number;
    y: number;
    items: ContextMenuItem[];
    onClose: () => void;
}

export default function ContextMenu({ x, y, items, onClose }: ContextMenuProps) {
    const ref = useRef<HTMLDivElement>(null);
    // Ref evita re-registrar os listeners a cada render do pai (o Timeline
    // re-renderiza a cada tick do playhead); o fechamento sempre chama a
    // versão mais recente da callback
    const onCloseRef = useRef(onClose);
    onCloseRef.current = onClose;

    useEffect(() => {
        const insideMenu = (target: EventTarget | null) =>
            ref.current?.contains(target as Node) ?? false;

        // Fase de CAPTURA no window: roda antes de qualquer handler dos
        // elementos, então stopPropagation/stopImmediatePropagation dos
        // clips e cabeçalhos da timeline não impedem o fechamento
        const onMouseDown = (e: MouseEvent) => {
            if (!insideMenu(e.target)) onCloseRef.current();
        };
        const onContextMenu = (e: MouseEvent) => {
            // botão direito em outro lugar: fecha este (o novo menu abre em
            // seguida pelo handler do elemento — nunca ficam dois abertos)
            if (!insideMenu(e.target)) onCloseRef.current();
        };
        const onScroll = () => onCloseRef.current();
        const onResize = () => onCloseRef.current();

        window.addEventListener('mousedown', onMouseDown, true);
        window.addEventListener('contextmenu', onContextMenu, true);
        window.addEventListener('scroll', onScroll, true);
        window.addEventListener('resize', onResize);

        return () => {
            window.removeEventListener('mousedown', onMouseDown, true);
            window.removeEventListener('contextmenu', onContextMenu, true);
            window.removeEventListener('scroll', onScroll, true);
            window.removeEventListener('resize', onResize);
        };
    }, []);

    // Mantém o menu dentro da viewport
    const style: CSSProperties = {
        left: Math.min(x, window.innerWidth - 220),
        top: Math.min(y, window.innerHeight - items.length * 36 - 16),
    };

    return (
        <div
            ref={ref}
            className="fixed z-50 min-w-48 overflow-hidden rounded-lg border border-white/10 bg-gray-800 py-1.5 shadow-2xl"
            style={style}
        >
            {items.map((item) => (
            <button
                    key={item.label}
                    title={item.title}
                    onClick={(e) => {
                        e.stopPropagation();
                        if (item.disabled) return;
                        onClose();
                        item.onSelect();
                    }}
                    className={`flex w-full items-center gap-2.5 px-3 py-2 text-left text-sm transition ${
                        item.disabled
                            ? 'cursor-not-allowed text-gray-600'
                            :
                        item.danger
                            ? 'text-red-400 hover:bg-red-500/10'
                            : 'text-gray-300 hover:bg-white/5 hover:text-white'
                    }`}
                >
                    {item.icon}
                    {item.label}
                </button>
            ))}
        </div>
    );
}
