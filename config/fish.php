<?php

return [
    // Sem 'api_key' de propósito: fish usa apenas a chave salva na aplicação
    // (decisão do dono em 10/09/2026) — a FISH_API_KEY do .env é ignorada.
    'base_url' => rtrim(env('FISH_BASE_URL_API', 'https://api.fish.audio'), '/'),
    // Valor EXATO do header "model" da API (docs.fish.audio: enum minúsculo;
    // valor não reconhecido faz a API cair no default deles)
    'model' => env('FISH_MODEL', 's2.1-pro'),

    // Modelos selecionáveis pelo usuário (Configurações → Engines, após
    // conectar a chave). s1 ficou de fora: legado, sem suporte a multi-speaker.
    // 09/12/2026: a Fish aposentou o s2.1-pro-free quando o S3-Pro entrou —
    // o free agora é o s3-pro-free (mesmo modelo, $0 com fair-use; sem
    // TTFA/DPA/ZDR). s2-pro/s2.1-pro seguem servidos como geração anterior.
    // docs.fish.audio/features/text-to-speech
    'models' => [
        's3-pro' => 'S3-Pro',
        's3-pro-free' => 'S3-Pro (Free)',
        's2-pro' => 'S2-Pro',
        's2.1-pro' => 'S2.1-Pro',
        'drama-3' => 'Drama-3',
    ],
    'verify_ssl' => env('FISH_VERIFY_SSL', true),
    'ca_bundle' => env('FISH_CA_BUNDLE'),
];
