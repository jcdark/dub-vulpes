<?php

namespace App\Support;

final class SettingKeys
{
    public const GENERATION_STRATEGY = 'generation_strategy';

    public const DEFAULT_TTS_ENGINE = 'default_tts_engine';

    public const DEFAULT_STS_ENGINE = 'default_sts_engine';

    // Calibração de inferência STS por usuário: JSON "{engine: {param: valor}}"
    // (StsParams valida contra o param_schema da engine em config/engines.php).
    // A última configuração usada fica sempre guardada — pedido do dono
    public const STS_PARAMS = 'sts_params';

    public const API_KEY_FISH = 'api_key_fish';

    // Modelo de geração do Fish Audio escolhido pelo usuário (Configurações →
    // Engines): valor EXATO do enum da API (minúsculas — valor desconhecido
    // cai no default s2.1-pro do lado deles). Whitelist em config('fish.models')
    public const FISH_MODEL = 'fish_model';

    public const API_KEY_ELEVENLABS = 'api_key_elevenlabs';

    // Token do Hugging Face "especializado" do Dub Vulpes (Configurações →
    // Sistema). Precedência do resolve(): este setting → arquivo legado da
    // primeira abertura do desktop → variáveis de ambiente da máquina.
    public const HF_TOKEN = 'hf_token';

    public const UI_LOCALE = 'ui_locale';

    // Multimídia (Configurações → Multimídia): exportação de vídeo/áudio
    public const VIDEO_CODEC = 'video_codec';

    public const VIDEO_CONTAINER = 'video_container';

    public const VIDEO_QUALITY = 'video_quality';

    public const AUDIO_CODEC = 'audio_codec';

    public const AUDIO_BITRATE = 'audio_bitrate';

    public const AUDIO_SAMPLE_RATE = 'audio_sample_rate';

    public const AUDIO_BIT_DEPTH = 'audio_bit_depth';

    // Nuvem: token OAuth do Google Drive do usuário (json cifrado com
    // access/refresh token — GoogleDriveService)
    public const GOOGLE_DRIVE_TOKEN = 'google_drive_token';
}
