<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Ambiente Python do fishDub
    |--------------------------------------------------------------------------
    | Interprete usado pelos jobs que executam scripts em resources/python
    | (nome no PATH ou caminho absoluto, ex.: C:/venvs/fishdub/python.exe) e
    | token do Hugging Face necessário apenas para diarização. O diretório de
    | modelos é usado pelo setup_env.py (T1) e pelo sidecar ai-runner (T4).
    */

    'python' => env('FISHDUB_PYTHON', 'python'),

    /*
    |--------------------------------------------------------------------------
    | Binários ffmpeg/ffprobe
    |--------------------------------------------------------------------------
    | O serviço do Apache (WAMP/fcgid) roda com o PATH do SISTEMA, que pode
    | não incluir a pasta do ffmpeg (no CLI o PATH do usuário resolve).
    | Aponte FISHDUB_FFMPEG/FISHDUB_FFPROBE para os executáveis quando o
    | nome simples não for encontrado no contexto web.
    */

    'ffmpeg' => env('FISHDUB_FFMPEG', 'ffmpeg'),

    'ffprobe' => env('FISHDUB_FFPROBE', 'ffprobe'),

    'hf_token' => env('FISHDUB_HF_TOKEN', ''),

    'models_dir' => env('FISHDUB_MODELS_DIR', storage_path('app/models')),

    // Sidecar ai-runner (T4): boot com `php artisan fish:runner` / `composer runner`
    'runner_url' => env('FISHDUB_RUNNER_URL', 'http://127.0.0.1:8765'),

    // Servidor Fish Speech local (instalado em engines/fish-speech, boot com
    // `php artisan fish:fishspeech --version=v1|v2`): API /v1/tts própria
    'fishspeech' => [
        'v1' => [
            'url' => env('FISHDUB_FISHSPEECH_V1_URL', 'http://127.0.0.1:8086'),
            'checkpoint' => 'checkpoints/openaudio-s1-mini',
        ],
        'v2' => [
            'url' => env('FISHDUB_FISHSPEECH_V2_URL', 'http://127.0.0.1:8087'),
            'checkpoint' => 'checkpoints/s2-pro',
        ],
        'api_key' => env('FISHDUB_FISHSPEECH_API_KEY'),
    ],

    // Sidecar Seed-VC V2 (STS): mesmo contrato /models/* do ai-runner,
    // boot com `php artisan fish:seedvc`
    'seedvc_url' => env('FISHDUB_SEEDVC_URL', 'http://127.0.0.1:8766'),

    // Sidecar OmniVoice (TTS, k2-fsa): mesmo contrato /models/* do
    // ai-runner, boot com `php artisan fish:omnivoice` — venv dedicada em
    // engines/omnivoice (transformers>=5.3 conflita com o qwen-tts)
    'omnivoice_url' => env('FISHDUB_OMNIVOICE_URL', 'http://127.0.0.1:8767'),

    // Servidor Fish Drama-3 local (audio.cpp — audiocpp_server.exe com GGUF
    // quantizado drama3-small): API OpenAI-style POST /v1/audio/speech
    // consumida pelo Drama3Provider. Instalação MANUAL (botão em
    // Configurações → Engines) em engines/drama3 — boot com
    // `php artisan fish:drama3`
    'drama3' => [
        'url' => env('FISHDUB_DRAMA3_URL', 'http://127.0.0.1:8768'),
        // Release do audio.cpp com os binários drama3-base-small e o
        // repositório Hugging Face do GGUF quantizado (IQ3_XXS ~10,5 GB —
        // cabe inteiro em GPUs de 16 GB de VRAM)
        'release' => env('FISHDUB_DRAMA3_RELEASE', 'v0.9.2-drama3-base-small'),
        'gguf_repo' => env('FISHDUB_DRAMA3_GGUF_REPO', 'https://huggingface.co/pentacoxian-dev/drama3-small-GGUF'),
        'gguf_file' => env('FISHDUB_DRAMA3_GGUF_FILE', 'drama3-small-IQ3_XXS.gguf'),
    ],

    // Início automático dos serviços locais (ai-runner/Fish Speech/Seed-VC):
    // quando um job/status precisa do serviço e ele está fora do ar, o
    // LocalServerSupervisor sobe o comando artisan em segundo plano. No EXE
    // (NativePHP) aponte FISHDUB_PHP_BINARY para o php empacotado.
    'autostart_local' => env('FISHDUB_AUTOSTART_LOCAL', true),
    'php_binary' => env('FISHDUB_PHP_BINARY'),

    // Quanto esperar o boot de cada serviço antes de desistir (segundos)
    'boot_timeout' => [
        'runner' => (int) env('FISHDUB_BOOT_TIMEOUT_RUNNER', 240),
        'seedvc' => (int) env('FISHDUB_BOOT_TIMEOUT_SEEDVC', 600),
        'omnivoice' => (int) env('FISHDUB_BOOT_TIMEOUT_OMNIVOICE', 900),
        'fishspeech' => (int) env('FISHDUB_BOOT_TIMEOUT_FISHSPEECH', 600),
        'drama3' => (int) env('FISHDUB_BOOT_TIMEOUT_DRAMA3', 600),
    ],

    // Estratégia default de geração: 'tts' ou 'tts_sts' (T5; usuário pode
    // trocar nas Configurações → Engines)
    'generation_strategy' => env('FISHDUB_STRATEGY', 'tts'),

];
