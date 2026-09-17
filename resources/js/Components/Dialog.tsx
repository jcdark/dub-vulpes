import Modal from '@/Components/Modal';
import { AlertTriangle, CheckCircle2, Info, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

export interface DialogOptions {
    /** Título do diálogo (padrão por tipo: "Atenção"/"Confirmar"). */
    title?: string;
    /** Rótulo do botão de confirmação (padrão "OK"/"Confirmar"). */
    confirmLabel?: string;
    /** Rótulo do botão de cancelamento (padrão "Cancelar"). */
    cancelLabel?: string;
    /** Confirmação destrutiva (botão vermelho). */
    danger?: boolean;
    /** Ícone de sucesso no lugar do de atenção (alertas informativos). */
    success?: boolean;
}

interface DialogRequest {
    kind: 'alert' | 'confirm';
    message: string;
    options: DialogOptions;
    resolve: (value: boolean) => void;
}

type Enqueue = (request: DialogRequest) => void;

// Ponte módulo ↔ host: as funções appAlert/appConfirm empurram a requisição
// para o <DialogHost /> montado no AppLayout. Se o host ainda não estiver
// montado (ex.: primeira renderização, HMR do Vite recriando o módulo), a
// requisição fica pendente e é entregue no registro — JAMAIS cai em diálogo
// nativo do navegador (regra do dono: window.alert/confirm/prompt proibidos).
let enqueue: Enqueue | null = null;
const pending: DialogRequest[] = [];

const deliver = (request: DialogRequest) => {
    if (enqueue) {
        enqueue(request);
        return;
    }
    pending.push(request);
};

/** Mensagem informativa no design do app (substitui window.alert). */
export const appAlert = (message: string, options: DialogOptions = {}): Promise<boolean> =>
    new Promise((resolve) => {
        deliver({kind: 'alert', message, options, resolve});
    });

/** Confirmação no design do app (substitui window.confirm). */
export const appConfirm = (message: string, options: DialogOptions = {}): Promise<boolean> =>
    new Promise((resolve) => {
        deliver({kind: 'confirm', message, options, resolve});
    });

/**
 * Host dos diálogos do sistema: montado uma única vez no AppLayout. Fila as
 * requisições (uma por vez) e resolve as promises nos botões/Escape.
 */
export function DialogHost() {
    const {t} = useTranslation('translation', {keyPrefix: 'dialog'});
    const [queue, setQueue] = useState<DialogRequest[]>([]);
    const current = queue[0] ?? null;

    useEffect(() => {
        enqueue = (request) => setQueue((prev) => [...prev, request]);

        // Requisições chegadas antes do host montar (HMR/boot) são entregues agora
        const waiting = pending.splice(0, pending.length);
        for (const request of waiting) {
            enqueue(request);
        }

        return () => {
            enqueue = null;
        };
    }, []);

    const finish = (value: boolean) => {
        setQueue((prev) => {
            const [head, ...rest] = prev;
            head?.resolve(value);

            return rest;
        });
    };

    const kind = current?.kind ?? 'alert';
    const options = current?.options ?? {};
    const danger = options.danger === true;
    const title = options.title
        ?? (kind === 'confirm' ? t('confirm_title') : t('alert_title'));

    return (
        <Modal show={current !== null} onClose={() => finish(false)} maxWidth="sm" dark>
            <div id="app-dialog" className="p-6">
                <div className="flex items-start gap-3">
                    <span
                        className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-full ${
                            danger
                                ? 'bg-red-500/15 text-red-400'
                                : options.success
                                    ? 'bg-emerald-500/15 text-emerald-400'
                                    : 'bg-sky-500/15 text-sky-400'
                        }`}
                    >
                        {danger ? (
                            <AlertTriangle size={18}/>
                        ) : options.success ? (
                            <CheckCircle2 size={18}/>
                        ) : (
                            <Info size={18}/>
                        )}
                    </span>
                    <div className="min-w-0 flex-1">
                        <h3 className="text-base font-semibold text-white">{title}</h3>
                        <p className="mt-1 break-words text-sm leading-relaxed text-gray-300">
                            {current?.message}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={() => finish(false)}
                        className="shrink-0 rounded-full p-1 text-gray-500 transition hover:bg-white/10 hover:text-white"
                        aria-label={t('close')}
                    >
                        <X size={16}/>
                    </button>
                </div>

                <div className="mt-5 flex justify-end gap-2">
                    {kind === 'confirm' && (
                        <button
                            type="button"
                            onClick={() => finish(false)}
                            className="rounded-md border border-white/10 px-4 py-2 text-sm text-gray-300 transition hover:bg-white/5 hover:text-white"
                        >
                            {options.cancelLabel ?? t('cancel')}
                        </button>
                    )}
                    <button
                        type="button"
                        id="app-dialog-confirm"
                        autoFocus
                        onClick={() => finish(true)}
                        className={`rounded-md px-4 py-2 text-sm font-semibold transition ${
                            danger
                                ? 'bg-red-500 text-white hover:bg-red-400'
                                : 'bg-sky-500 text-gray-950 hover:bg-sky-400'
                        }`}
                    >
                        {options.confirmLabel ?? t(kind === 'confirm' ? 'confirm' : 'ok')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
