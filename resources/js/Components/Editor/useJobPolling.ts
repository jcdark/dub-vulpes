import axios from 'axios';

/** API entregue aos callbacks para encerrar o polling de dentro do fluxo. */
export interface JobPollApi {
    stop: () => void;
}

interface JobPollOptions<T = Record<string, unknown>> {
    /** Monta a URL de status a partir do id devolvido pelo start do job. */
    statusUrlFor: (jobId: number | string) => string;
    /** Intervalo entre consultas (default 2000ms; export de vídeo usa 1000). */
    intervalMs?: number;
    /** Erros de rede seguidos tolerados antes de desistir (default 1 = desiste no 1º). */
    maxFailures?: number;
    /** Prazo total do job; estourou = onGiveUp (ex.: geração TTS, 15 min). */
    maxDurationMs?: number;
    /** Trata 401 como sessão expirada: encerra e recarrega (default false). */
    authLostOn401?: boolean;
    /** Cada resposta de status: ready/failed/progresso — o site decide. */
    onStatus: (data: T, api: JobPollApi, jobId: number | string) => void;
    /** Tolerância esgotada (ou prazo estourado): último aviso antes de parar. */
    onGiveUp?: (api: JobPollApi) => void;
    /** Customiza o "logout": default recarrega a página (leva ao login). */
    onAuthLost?: () => void;
}

/**
 * Motor de polling dos jobs assíncronos (exportações, mixdown, transcrição,
 * stems, geração de áudio...): interval gerenciado, tolerância a falhas
 * transitórias e tratamento de sessão expirada num lugar só. Cada ação da
 * tela fica com o que lhe é próprio — o que fazer com ready/failed.
 *
 * Uso: const poller = startJobPolling({...}); ... poller.begin(jobId).
 */
export function startJobPolling<T = Record<string, unknown>>(
    options: JobPollOptions<T>,
): {begin: (jobId: number) => void; stop: () => void} {
    const {
        statusUrlFor,
        intervalMs = 2000,
        maxFailures = 1,
        maxDurationMs,
        authLostOn401 = false,
        onStatus,
        onGiveUp,
        onAuthLost,
    } = options;

    let jobId: number | string | null = null;
    let failures = 0;
    let timer: number | null = null;
    let startedAt = 0;
    let stopped = false;

    const api: JobPollApi = {
        stop: () => {
            stopped = true;
            if (timer !== null) {
                window.clearInterval(timer);
                timer = null;
            }
        },
    };

    const tick = async () => {
        if (stopped || jobId === null) return;

        if (maxDurationMs !== undefined && Date.now() - startedAt > maxDurationMs) {
            api.stop();
            onGiveUp?.(api);
            return;
        }

        try {
            const {data} = await axios.get<T>(statusUrlFor(jobId));
            failures = 0;
            onStatus(data, api, jobId);
        } catch (error) {
            // 401 = sessão expirada (quando habilitado): encerra e recarrega —
            // leva ao login se necessário; o job segue no servidor
            if (authLostOn401 && axios.isAxiosError(error) && error.response?.status === 401) {
                api.stop();
                if (onAuthLost) {
                    onAuthLost();
                } else {
                    window.location.reload();
                }
                return;
            }

            failures += 1;
            if (failures >= maxFailures) {
                api.stop();
                onGiveUp?.(api);
            }
        }
    };

    return {
        begin: (id: number | string) => {
            jobId = id;
            startedAt = Date.now();
            timer = window.setInterval(tick, intervalMs);
        },
        stop: api.stop,
    };
}
