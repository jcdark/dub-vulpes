import { X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import VoiceDesignPanel from '@/Components/VoiceDesignPanel';
import LocalVoiceModal from '@/Components/LocalVoiceModal';
import { AddReferenceVoiceModal, ReferenceVoiceOption } from '@/Components/Editor/ReferenceVoiceModal';

interface Props {
    open: boolean;
    onClose: () => void;
    /** Engines TTS locais (config/engines.php) para o modal de voz local. */
    localEngines?: { id: string; label: string }[];
}

/**
 * "Criar Voz" da página Vozes: voice design com escolha do motor (Dub Vulpes /
 * ElevenLabs / Qwen3 TTS / OmniVoice, as duas últimas locais) via
 * VoiceDesignPanel. Cada candidata pode ser salva direto como voz de
 * referência — o botão abre o modal de cadastro de referência com o áudio já
 * anexado (só falta nome + avatar) — ou virar voz local de dublagem pelo
 * "Criar voz local" (mesmo fluxo do "Nova voz local", clipe já anexado).
 */
export default function CreateVoiceModal({ open, onClose, localEngines = [] }: Props) {
    const { t } = useTranslation();
    const [referenceOpen, setReferenceOpen] = useState(false);
    const [referenceAudio, setReferenceAudio] = useState<File | null>(null);
    const [localVoiceOpen, setLocalVoiceOpen] = useState(false);
    const [localVoiceAudio, setLocalVoiceAudio] = useState<File | null>(null);
    const [localVoiceText, setLocalVoiceText] = useState<string | null>(null);
    const [createdMessage, setCreatedMessage] = useState<string | null>(null);

    // Fechado: renderiza NADA — o wrapper fixed inset-0 sem este return
    // ficaria na tela bloqueando TODOS os cliques da página (bug visto
    // pelo dono em 09/11/2026: modal "fechado" mas preso na tela)
    if (!open) return null;

    return (
        // Fechamento só pelos botões (X/Fechar): o clique fora não fecha
        // mais — evita perder o preenchimento com um clique acidental
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4"
        >
            <div
                className="flex h-[75vh] w-[75vw] flex-col overflow-hidden rounded-xl border border-white/10 bg-gray-900"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="flex items-center justify-between border-b border-white/10 p-6 pb-4">
                    <h2 className="text-lg font-semibold text-white">{t('voice_design.title')}</h2>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-full p-1 text-gray-400 transition hover:bg-white/10 hover:text-white"
                    >
                        <X size={18} />
                    </button>
                </div>

                <div className="flex-1 overflow-y-auto p-6">
                    {createdMessage && (
                        <p className="mb-3 rounded-md border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-xs text-emerald-300">
                            {createdMessage}
                        </p>
                    )}

                    <VoiceDesignPanel
                        onUseAsReference={(file) => {
                            setCreatedMessage(null);
                            setReferenceAudio(file);
                            setReferenceOpen(true);
                        }}
                        onCreateLocalVoice={(file, previewText) => {
                            setCreatedMessage(null);
                            setLocalVoiceAudio(file);
                            setLocalVoiceText(previewText);
                            setLocalVoiceOpen(true);
                        }}
                    />
                </div>
            </div>

            <AddReferenceVoiceModal
                show={referenceOpen}
                initialAudio={referenceAudio}
                onClose={() => setReferenceOpen(false)}
                onCreated={(voice: ReferenceVoiceOption) => {
                    setReferenceOpen(false);
                    setCreatedMessage(t('voice_design.reference_created', {name: voice.name}));
                }}
            />

            <LocalVoiceModal
                open={localVoiceOpen}
                initialAudio={localVoiceAudio}
                initialExampleText={localVoiceText}
                onClose={() => setLocalVoiceOpen(false)}
                onCreated={() => {
                    setLocalVoiceOpen(false);
                    setCreatedMessage(t('voice_design.local_created'));
                }}
                localEngines={localEngines}
            />
        </div>
    );
}
