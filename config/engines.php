<?php

use App\Services\Sts\ChatterboxVcSts;
use App\Services\Sts\SeedVcSts;
use App\Services\Tts\ChatterboxProvider;
use App\Services\Tts\Drama3Provider;
use App\Services\Tts\ElevenLabsProvider;
use App\Services\Tts\FishAudioProvider;
use App\Services\Tts\FishSpeechV1LocalProvider;
use App\Services\Tts\FishSpeechV2LocalProvider;
use App\Services\Tts\OmnivoiceProvider;
use App\Services\Tts\QwenTtsProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Registro de engines de voz (TTS/STS)
    |--------------------------------------------------------------------------
    | Cada engine declara o provider (contrato TtsProvider/StsProvider) e:
    | - kind: 'cloud' (API em nuvem com chave por usuário) ou 'local'
    | - runtime: como o modelo local entra em memória:
    |     'ai_runner'  → Model Registry do sidecar ai-runner (porta 8765)
    |     'seedvc'     → sidecar próprio do Seed-VC (porta 8766)
    |     'omnivoice'  → sidecar próprio do OmniVoice (porta 8767)
    |     null         → servidor dedicado sempre residente (Fish Speech:
    |                    `php artisan fish:fishspeech`, HTTP próprio)
    | O controller/editor decidem tudo pelo kind/runtime — nunca por id.
    */

    'defaults' => [
        'tts' => env('FISHDUB_DEFAULT_TTS', 'fish'), // T4 muda o default para 'chatterbox'
        'sts' => env('FISHDUB_DEFAULT_STS', 'chatterbox_vc'),
        // Categoria Sing (música): select de default por usuário quando a
        // categoria tiver >1 motor (ACE-Step no futuro — REGRAS do módulo)
        'sing' => env('FISHDUB_DEFAULT_SING', 'yue2'),
    ],

    'tts' => [
        'fish' => [
            'label' => 'Fish Audio',
            'kind' => 'cloud',
            'provider' => FishAudioProvider::class,
        ],
        'elevenlabs' => [
            'label' => 'ElevenLabs',
            'kind' => 'cloud',
            'model' => env('ELEVENLABS_MODEL', 'eleven_multilingual_v2'),
            'provider' => ElevenLabsProvider::class,
        ],
        'chatterbox' => [
            // O sufixo "(local)"/"(nuvem)" é acrescentado pela UI a partir do
            // kind — o label não deve repeti-lo
            'label' => 'Chatterbox Multilingual V3',
            'kind' => 'local',
            'runtime' => 'ai_runner',
            'provider' => ChatterboxProvider::class,
        ],
        'qwen3' => [
            // Qwen3-TTS Base 0.6B (Apache 2.0): clonagem a partir do clipe de
            // referência. O VoiceDesign 1.7B (aba Criar Voz) não é engine aqui —
            // é carga sob demanda via /voice-design, sem residir na VRAM.
            'label' => 'Qwen3-TTS',
            'kind' => 'local',
            'runtime' => 'ai_runner',
            'provider' => QwenTtsProvider::class,
        ],
        'omnivoice' => [
            // OmniVoice (k2-fsa, Apache 2.0): TTS zero-shot multilíngue
            // (600+ idiomas) com clonagem pelo clipe de referência. Sidecar
            // DEDICADO (porta 8767): o pacote exige transformers>=5.3,
            // incompatível com o qwen-tts da venv do ai-runner. Não tem
            // modo STS — a conversão de timbre segue chatterbox_vc/seed_vc.
            'label' => 'OmniVoice',
            'kind' => 'local',
            'runtime' => 'omnivoice',
            'provider' => OmnivoiceProvider::class,
        ],
        'fish_speech_v1' => [
            // Pesos CC-BY-NC-SA (uso pessoal) — openaudio-s1-mini ~0,5B.
            // Instalação MANUAL pelo botão em Configurações → Engines
            // (auto_install=false, igual ao Drama-3) — decisão do dono em
            // 29/10/2026: o S1-mini não baixa mais no primeiro boot
            'label' => 'Fish Speech V1 — S1-mini',
            'kind' => 'local',
            'runtime' => null,
            'auto_install' => false,
            'provider' => FishSpeechV1LocalProvider::class,
        ],
        'fish_speech_v2' => [
            // s2-pro 4B: recomendação oficial ≥24 GB de VRAM
            // PENDENTE DE DESENVOLVIMENTO: enabled=false oculta a engine da UI
            // (selects, Configurações e instalação automática) — ver README.
            'label' => 'Fish Speech V2 — S2-Pro',
            'kind' => 'local',
            'runtime' => null,
            'enabled' => false,
            'provider' => FishSpeechV2LocalProvider::class,
        ],
        'drama3' => [
            // Fish Drama-3 local via audio.cpp (GGUF quantizado drama3-small,
            // IQ3_XXS ~10,5 GB): TTS expressivo. Servidor dedicado próprio
            // (audiocpp_server.exe — API OpenAI-style /v1/audio/speech), boot
            // com `php artisan fish:drama3`. Instalação MANUAL pelo botão em
            // Configurações → Engines (auto_install=false: NUNCA entra no
            // fish:engines:install-all do primeiro boot — binário + CUDA
            // runtime + GGUF somam ~14 GB). enabled casa com o OS: os assets
            // do release com server dedicado são Windows-only hoje.
            'label' => 'Fish Drama-3 — small',
            'kind' => 'local',
            'runtime' => null,
            'auto_install' => false,
            'enabled' => PHP_OS_FAMILY === 'Windows',
            'provider' => Drama3Provider::class,
        ],
    ],

    'sts' => [
        'chatterbox_vc' => [
            // Conversor de timbre (STS) do projeto Chatterbox — modelo próprio,
            // distinto do TTS Multilingual V3 (que é somente síntese)
            'label' => 'Chatterbox VC',
            'kind' => 'local',
            'runtime' => 'ai_runner',
            'provider' => ChatterboxVcSts::class,
            // Sem override por padrão: o runner usa o default do upstream.
            // Knobs REAIS do ChatterboxVC (o generate() dele não expõe nada;
            // ambos vivem no CFM do S3Gen): n_cfm_timesteps (passadas do
            // fluxo; default upstream = 10 — mais = qualidade maior, mais
            // lento) e inference_cfg_rate (quanto a reconstrução é puxada
            // para o timbre da referência; default upstream = 0.7 — o
            // "similarity" do Chatterbox). temperature existe na assinatura
            // do forward mas é IGNORADO pelo upstream — não expor
            'params' => [],
            // Schema declarativo para a UI de calibração (modal Voz de
            // referência): key/tipo/min/max/step; labels e ajuda ficam nos
            // locales (sts_calibration.params.*)
            'param_schema' => [
                ['key' => 'n_cfm_timesteps', 'type' => 'int', 'min' => 2, 'max' => 50, 'step' => 1],
                ['key' => 'inference_cfg_rate', 'type' => 'float', 'min' => 0, 'max' => 1, 'step' => 0.05],
            ],
        ],
        'seed_vc' => [
            'label' => 'Seed-VC V2',
            'kind' => 'local',
            'runtime' => 'seedvc',
            'provider' => SeedVcSts::class,
            // Parâmetros PRÓPRIOS do Seed-VC V2 (distorção do original,
            // pedido do dono, 16/11/2026): mais passadas de difusão e
            // amostragem nos defaults do upstream. similarity_cfg_rate ↑ =
            // timbre mais perto da referência. stream_output TEM de ser
            // true — o wrapper do upstream só entrega áudio via yield nesse
            // modo (o docstring dele diz o contrário, mas é falso).
            // Os valores AQUI são o ponto de partida; o usuário pode calibrar
            // tudo pelo app (modal Voz de referência) e a última configuração
            // usada fica salva por usuário (StsParams) — overrides só valem
            // para as chaves do param_schema; stream_output segue travado
            'params' => [
                'diffusion_steps' => 60,
                'similarity_cfg_rate' => 0.5,
                'intelligibility_cfg_rate' => 0.7,
                'top_p' => 0.7,
                'temperature' => 0.7,
                'repetition_penalty' => 1.5,
                'stream_output' => true,
            ],
            'param_schema' => [
                ['key' => 'diffusion_steps', 'type' => 'int', 'min' => 10, 'max' => 100, 'step' => 5],
                ['key' => 'similarity_cfg_rate', 'type' => 'float', 'min' => 0, 'max' => 1, 'step' => 0.05],
                ['key' => 'intelligibility_cfg_rate', 'type' => 'float', 'min' => 0, 'max' => 1, 'step' => 0.05],
                ['key' => 'top_p', 'type' => 'float', 'min' => 0.1, 'max' => 1, 'step' => 0.05],
                ['key' => 'temperature', 'type' => 'float', 'min' => 0.1, 'max' => 1.5, 'step' => 0.05],
                ['key' => 'repetition_penalty', 'type' => 'float', 'min' => 1, 'max' => 2, 'step' => 0.05],
            ],
        ],
    ],

    // Categoria Sing (música/canto) — módulo de dublagem de músicas
    // (docs/MODULO_MUSICAS). Categorização do dono em 19/11/2026 (TTS · STS
    // · Sing, mesmo padrão do seletor de timbre): a categoria nasce só com o
    // YuE2, mas já preparada para uma segunda engine selecionável no futuro
    // (ex.: ACE-Step). ComfyUI = servidor dedicado FORA do Model Registry do
    // ai-runner (residência própria por boot/ejeção — GUIA §16 do módulo)
    'sing' => [
        'yue2' => [
            'label'        => 'YuE2 (ComfyUI)',
            'kind'         => 'local',
            'runtime'      => 'comfyui',
            // Instalação MANUAL (padrão Drama-3): o app baixa os MODELOS
            // (fish:yue2:install, botão na tela Engines); o ComfyUI em si é
            // detectado/instruído, nunca instalado pelo app
            'auto_install' => false,
            'enabled'      => true,
        ],
    ],

    // Fallback global (nível .env) quando o usuário não salvou a própria chave.
    // Fish NÃO entra aqui (decisão do dono em 10/09/2026): a engine fish usa
    // apenas a chave salva na aplicação — a FISH_API_KEY do .env é ignorada.
    'globals' => [
        'elevenlabs' => env('ELEVENLABS_API_KEY'),
    ],

];
