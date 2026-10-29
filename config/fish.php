<?php

return [
    // Sem 'api_key' de propósito: fish usa apenas a chave salva na aplicação
    // (decisão do dono em 10/09/2026) — a FISH_API_KEY do .env é ignorada.
    'base_url' => rtrim(env('FISH_BASE_URL_API', 'https://api.fish.audio'), '/'),
    // Valor EXATO do header "model" da API (docs.fish.audio: enum minúsculo;
    // valor não reconhecido faz a API cair no default deles, s2.1-pro)
    'model' => env('FISH_MODEL', 's2.1-pro'),

    // Modelos selecionáveis pelo usuário (Configurações → Engines, após
    // conectar a chave). s1 ficou de fora: legado, sem suporte a multi-speaker
    'models' => [
        's2-pro' => 'S2-Pro',
        's2.1-pro' => 'S2.1-Pro',
        's2.1-pro-free' => 'S2.1-Pro (Free)',
        'drama-3' => 'Drama-3',
    ],
    'verify_ssl' => env('FISH_VERIFY_SSL', true),
    'ca_bundle' => env('FISH_CA_BUNDLE'),
];
