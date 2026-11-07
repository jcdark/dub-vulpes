import type {EmotionData} from '@/Components/Editor/editorTypes';
import { localeField } from '@/i18n';
import { useTranslation } from 'react-i18next';
import { useEffect, useRef, useState } from 'react';

interface EmotionTextareaProps {
    id?: string;
    value: string;
    onChange: (value: string) => void;
    emotions: EmotionData[];
    rows?: number;
    placeholder?: string;
    disabled?: boolean;
    autoFocus?: boolean;
    maxLength?: number;
    /** Atalho do chamador (ex.: Shift+Enter = gerar). Roda ANTES da
        navegação do dropdown; se prevenir o default, ele não continua. */
    onKeyDown?: (e: React.KeyboardEvent<HTMLTextAreaElement>) => void;
}

/**
 * Textarea com autocomplete de tags de emoção: ao digitar "[" insere o
 * par "[]" e, com o cursor dentro dos colchetes, exibe dropdown com as
 * emoções no idioma da interface (emotion_es/fr/ch com fallback pt); ao
 * selecionar, preenche com a tag em inglês (emotion_en). Navegação por
 * ↑/↓ + Enter (e clique); Esc fecha.
 */
export default function EmotionTextarea({
    id,
    value,
    onChange,
    emotions,
    rows = 3,
    placeholder,
    disabled,
    autoFocus = false,
    maxLength,
    onKeyDown,
}: EmotionTextareaProps) {
    const { i18n } = useTranslation();
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const [dropdown, setDropdown] = useState<{
        filter: string;
        index: number; // posição do "[" no texto
    } | null>(null);
    const [highlight, setHighlight] = useState(0);
    const listRef = useRef<HTMLDivElement>(null);

    const filtered = dropdown
        ? emotions.filter((e) =>
              localeField(e, 'emotion', i18n.language).toLowerCase().includes(dropdown.filter.toLowerCase()),
          )
        : [];

    // fecha o dropdown ao clicar fora; mousedown (não click) para rodar
    // ANTES do click do item e não engolir a seleção do mouse
    useEffect(() => {
        if (!dropdown) return;
        const close = (e: MouseEvent) => {
            const target = e.target as Node;
            if (textareaRef.current?.contains(target) || listRef.current?.contains(target)) {
                return;
            }
            setDropdown(null);
        };
        window.addEventListener('mousedown', close);
        return () => window.removeEventListener('mousedown', close);
    }, [dropdown]);

    // mantém o item destacado visível na lista (scroll automático)
    useEffect(() => {
        const list = listRef.current;
        if (!list || !dropdown) return;
        const item = list.children[highlight] as HTMLElement | undefined;
        item?.scrollIntoView({ block: 'nearest' });
    }, [highlight, dropdown]);

    const handleChange = (e: React.ChangeEvent<HTMLTextAreaElement>) => {
        const el = e.target;
        let next = el.value;
        let cursor = el.selectionStart ?? next.length;

        // auto-fechar "[": insere "]" quando não vier já acompanhado
        const typed = next.slice(cursor - 1, cursor);
        if (typed === '[' && next.slice(cursor, cursor + 1) !== ']') {
            next = next.slice(0, cursor) + ']' + next.slice(cursor);
        }

        onChange(next);

        // reage ao estado do colchete na posição do cursor via timeout
        // (o value ainda não foi aplicado ao DOM neste instante)
        setTimeout(() => {
            el.setSelectionRange(cursor, cursor);
            updateDropdown(next, cursor);
        }, 0);
    };

    const handleKeyDown = (e: React.KeyboardEvent<HTMLTextAreaElement>) => {
        // Atalho do chamador (ex.: Shift+Enter = gerar) tem prioridade:
        // prevenindo o default, a navegação do dropdown nem continua
        if (onKeyDown) {
            onKeyDown(e);
            if (e.defaultPrevented) return;
        }

        if (!dropdown || filtered.length === 0) return;

        if (e.key === 'ArrowDown') {
            e.preventDefault(); // não move o cursor do texto
            setHighlight((h) => (h + 1) % filtered.length);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setHighlight((h) => (h - 1 + filtered.length) % filtered.length);
        } else if (e.key === 'Enter') {
            e.preventDefault(); // não insere quebra de linha
            selectEmotion(filtered[highlight]);
        } else if (e.key === 'Escape') {
            e.preventDefault();
            setDropdown(null);
        }
    };

    const handleKeyUp = (e: React.KeyboardEvent<HTMLTextAreaElement>) => {
        // setas/home/end movem o cursor: reavalia se entrou num colchete
        // (↓/↑/Enter/Esc já foram tratados no keyDown do dropdown)
        if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) {
            const el = e.currentTarget;
            updateDropdown(value, el.selectionStart ?? 0);
        }
    };

    const handleClick = (e: React.MouseEvent<HTMLTextAreaElement>) => {
        updateDropdown(value, e.currentTarget.selectionStart ?? 0);
    };

    const updateDropdown = (text: string, cursor: number) => {
        // procura um "[" aberto imediatamente antes do cursor cujo "]"
        // correspondente venha logo depois (colchetes vazios/em digitação)
        const before = text.slice(0, cursor);
        const after = text.slice(cursor);
        const open = before.lastIndexOf('[');
        if (open === -1) {
            setDropdown(null);
            return;
        }
        // filtro = texto entre "[" e o cursor
        const filter = before.slice(open + 1);
        // só completa se ainda não fechou o colchete ("]" após o cursor)
        if (/[\]\n]/.test(filter) || !/^\]/.test(after)) {
            setDropdown(null);
            return;
        }
        setDropdown({ filter, index: open });
        setHighlight(0);
    };

    const selectEmotion = (emotion: EmotionData | undefined) => {
        if (!dropdown || !emotion) return;
        const text = value;
        // substitui TODO o conteúdo entre "[" e "]" (o que foi digitado
        // parcialmente, ex: "com r") pela tag escolhida
        const open = dropdown.index;
        const close = text.indexOf(']', open);
        const next = text.slice(0, open + 1) + emotion.emotion_en + text.slice(close);
        // posiciona o cursor após o "]"
        const newCursor = open + 1 + emotion.emotion_en.length + 1;
        onChange(next);
        setDropdown(null);
        setTimeout(() => {
            const el = textareaRef.current;
            if (el) el.setSelectionRange(newCursor, newCursor);
            el?.focus();
        }, 0);
    };

    return (
        <div className="relative">
            <textarea
                ref={textareaRef}
                id={id}
                value={value}
                onChange={handleChange}
                onKeyDown={handleKeyDown}
                onKeyUp={handleKeyUp}
                onClick={(e) => e.stopPropagation()}
                rows={rows}
                placeholder={placeholder}
                disabled={disabled}
                autoFocus={autoFocus}
                maxLength={maxLength}
                className="block w-full rounded-md border border-gray-600 bg-gray-900 px-3 py-2 text-sm text-white focus:border-sky-500 focus:outline-none disabled:opacity-50"
            />
            {dropdown && filtered.length > 0 && (
                <div
                    id="emotion-dropdown"
                    ref={listRef}
                    className="absolute z-50 mt-1 max-h-48 w-full overflow-y-auto rounded-md border border-white/10 bg-gray-800 py-1 shadow-2xl"
                >
                    {filtered.map((emotion, i) => (
                        <button
                            key={emotion.id}
                            type="button"
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={(e) => {
                                e.stopPropagation();
                                selectEmotion(emotion);
                            }}
                            onMouseEnter={() => setHighlight(i)}
                            className={`flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm transition ${
                                i === highlight
                                    ? 'bg-sky-500/20 text-white'
                                    : 'text-gray-300 hover:bg-white/5 hover:text-white'
                            }`}
                        >
                            <span>{localeField(emotion, 'emotion', i18n.language)}</span>
                            <span className="text-xs text-gray-500">
                                [{emotion.emotion_en}]
                            </span>
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}
