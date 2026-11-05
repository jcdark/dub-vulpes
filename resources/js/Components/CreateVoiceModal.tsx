import { X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import VoiceDesignPanel from '@/Components/VoiceDesignPanel';
import { AddReferenceVoiceModal, ReferenceVoiceOption } from '@/Components/Editor/ReferenceVoiceModal';

interface Props {
    open: boolean;
    onClose: () => void;
}

/**
 * "Criar Voz" da página Vozes: voice design com escolha do motor (Dub Vulpes /
 * ElevenLabs / Qwen3 TTS / OmniVoice, as duas últimas locais) via
 * VoiceDesignPanel. Cada candidata pode ser salva direto como voz de
 * referência — o botão abre o modal de cadastro de referência com o áudio já
 * anexado (só falta nome + avatar).
 */
export default function CreateVoiceModal({ open, onClose }: Props) {
    const { t } = useTranslation();
    const [referenceOpen, setReferenceOpen] = useState(false);
    const [referenceAudio, setReferenceAudio] = useState<File | null>(null);
    const [createdMessage, setCreatedMessage] = useState<string | null>(null);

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
        </div>
    );
}
