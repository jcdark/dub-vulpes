/**
 * Report de erros não tratados do navegador para o log do Laravel
 * (POST /client-errors) — sem isso, exceção no render do React vira
 * "tela branca" sem nenhuma pista do que aconteceu. Os registros
 * aparecem no Log Viewer com o prefixo [client].
 */

const MAX_REPORTS = 20;
const DEDUPE_WINDOW_MS = 30_000;

let reported = 0;
const recentKeys = new Map<string, number>();

function csrfToken(): string {
    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');

    return meta?.content ?? '';
}

function shouldReport(key: string): boolean {
    if (reported >= MAX_REPORTS) {
        return false;
    }

    const now = Date.now();
    const last = recentKeys.get(key) ?? 0;

    if (now - last < DEDUPE_WINDOW_MS) {
        return false;
    }

    recentKeys.set(key, now);
    reported += 1;

    return true;
}

function report(payload: Record<string, unknown>): void {
    try {
        void fetch('/client-errors', {
            method: 'POST',
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(payload),
        });
    } catch {
        // o report nunca pode virar um novo erro não tratado
    }
}

export function installClientErrorReporting(): void {
    window.addEventListener('error', (event) => {
        const message = event.message || 'Erro desconhecido';
        if (! shouldReport(message)) {
            return;
        }

        report({
            message,
            stack: event.error instanceof Error ? event.error.stack : null,
            source: event.filename || null,
            line: event.lineno || null,
            url: window.location.href,
        });
    });

    window.addEventListener('unhandledrejection', (event) => {
        const reason = event.reason;
        const message =
            reason instanceof Error ? reason.message : String(reason ?? 'Promise rejeitada');
        if (! shouldReport(`rejection:${message}`)) {
            return;
        }

        report({
            message: `unhandledrejection: ${message}`,
            stack: reason instanceof Error ? reason.stack : null,
            source: null,
            line: null,
            url: window.location.href,
        });
    });
}
