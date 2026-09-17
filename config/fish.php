<?php

return [
    // Sem 'api_key' de propósito: fish usa apenas a chave salva na aplicação
    // (decisão do dono em 10/09/2026) — a FISH_API_KEY do .env é ignorada.
    'base_url' => rtrim(env('FISH_BASE_URL_API', 'https://api.fish.audio'), '/'),
    'model' => env('FISH_MODEL', 'S2.1-Pro'),
    'verify_ssl' => env('FISH_VERIFY_SSL', true),
    'ca_bundle' => env('FISH_CA_BUNDLE'),
];
