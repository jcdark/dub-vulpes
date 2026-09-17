import { ReactNode } from 'react';
import { usePage } from '@inertiajs/react';
import { DialogHost } from '@/Components/Dialog';
import AppSidebar from '@/Components/AppSidebar';
import CloseAppButton from '@/Components/CloseAppButton';

export default function AppLayout({
    title,
    actions,
    children,
}: {
    title?: string;
    /** Ações alinhadas à direita, na mesma row do título do header. */
    actions?: ReactNode;
    children: ReactNode;
}) {
    const app = usePage().props.app as { name: string; version: string } | undefined;

    return (
        <div className="flex min-h-screen bg-gray-950">
            {/* Sidebar do tamanho da página (sticky, ocupa espaço real no layout) */}
            <AppSidebar />

            {/* Conteúdo: ocupa o espaço restante, nunca fica embaixo da sidebar */}
            <div className="flex min-h-screen min-w-0 flex-1 flex-col">
                <header className="sticky top-0 z-30 flex h-16 items-center border-b border-white/10 bg-gray-950/80 px-4 backdrop-blur lg:px-8">
                    {title ? (
                        <h1 className="text-lg font-semibold text-white">
                            {title}
                        </h1>
                    ) : (
                        // Sem título de página (tela inicial): marca + versão
                        <h1 className="flex items-baseline gap-2 text-lg font-semibold text-white">
                            {app?.name}
                            {app?.version && (
                                <span className="rounded bg-sky-500/15 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-sky-300">
                                    v{app.version}
                                </span>
                            )}
                        </h1>
                    )}
                    {actions && (
                        <div className="ml-auto flex items-center gap-2">
                            {actions}
                        </div>
                    )}
                    {/* Fecha o aplicativo (só existe no desktop empacotado) */}
                    <CloseAppButton />
                </header>
                <main className="flex-1 p-4 lg:p-8">{children}</main>
            </div>

            {/* Diálogos do sistema (appAlert/appConfirm) — nunca usar alert/confirm nativos */}
            <DialogHost />
        </div>
    );
}
