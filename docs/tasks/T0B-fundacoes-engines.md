# Task T0B — Fundações de engines: contrato TTS/STS unificado, credenciais de API (Fish + ElevenLabs) e roteamento nuvem × local

> **Depende de:** T0A · **Item do pedido:** pré-requisito das tasks #3/#4 + engines de nuvem com chave por usuário · **Fase do roteiro:** F0 (§2.2 e §2.3)

## Objetivo

Unificar **engines de nuvem (API) e engines locais** sob um mesmo contrato de
chamada, com **credenciais de API por usuário salvas no banco (criptografadas)**
e **seletor de engine no editor**:

1. `TtsProvider` como **contrato único** — controller e editor nunca falam
   diretamente com Fish ou ElevenLabs; falam com o provider resolvido pelo
   `TtsManager`. Engines locais (T4+) implementam o mesmo contrato.
2. `config/engines.php` como **registro** de engines com `kind` (`cloud|local`).
3. **Credenciais**: selecionar Fish Audio ou ElevenLabs **pede a Chave de API**,
   valida na API real e salva **encrypted** na tabela `settings` (com fallback
   global do `.env` — regressão zero para quem já usa a chave global do Fish).
4. **ElevenLabs implementado agora** (client + provider + importação de vozes);
   `generateAudio`/`regenerateAudio` passam a aceitar `engine` no request.

## Decisões (respondem ao requisito "mesma estrutura para nuvem e local")

| Questão | Decisão |
|---|---|
| Onde ficam as chaves de API? | **Banco**: `settings` por usuário com cast `encrypted` (APP_KEY). Fallback global opcional no `.env`/config. |
| Como o editor sabe se é local ou nuvem? | `kind` no registry (`config/engines.php`); o dropdown mostra badge "Nuvem"/"Local". |
| Contrato de chamada | `TtsManager->engine($engine)->tts($text, $voice, $style)` — idêntico para cloud e local. Nuvem = HTTP da API; local (T4) = sidecar `ai_runner`. |
| Síncrono ou assíncrono? | Cloud continua síncrono nesta task (UX igual ao Fish de hoje). O job único `GenerateClipAudio` vem na T4 e cobre os dois kinds. |
| Estilos | Os 5 ids (`normal/calmo/feliz/dramatico/zangado`) são o conjunto universal de UX; cada provider mapeia para os parâmetros que tiver. |

## Contexto do projeto (estado atual — verificado 04/09/2026)

- `TrackController@generateAudio` (~632–710) e `@regenerateAudio` (~717–764):
  **síncronos, sem noção de engine**. Validam `text`, `voice_id`,
  `target_track_id` (só generate) e `style` com
  `Rule::in(array_keys(FishAudioTts::STYLES))`; chamam
  `FishAudioTts::make()->tts($text, $voice->fish_audio_voice_id, $style)` →
  binário mp3; salvam em
  `projects/{p}/chapters/{c}/audio/tts-{clipId}-{uniqid()}.mp3` (disco
  `public`); 422 se a voz não tem `fish_audio_voice_id`.
- `FishAudioTts` estende `FishAudioApi`: `STYLES` = presets
  `temperature/top_p/normalize/repetition_penalty`; `requestBinary` envia
  `Authorization: Bearer` + header `model:` (de `config('fish.model')`, default
  `S2.1-Pro`). `FishAudioApi::make()` (~L17–25) lê
  `config('fish.api_key'|'base_url'|'verify_ssl'|'ca_bundle')`; `listModels()`
  é GET `/model` (serve para validar chave); `createModel()` é multipart
  (clonagem na nuvem).
- `config/fish.php`: api_key/base_url/model/verify_ssl/ca_bundle. **O
  `.env.example` não tem nenhuma entrada fish** (corrigir aqui).
- Frontend: `GenerateAudioModal.tsx` recebe `speakers` (voz por faixa) e
  estilos são radios fixos (`STYLE_OPTIONS`); `Editor.tsx
  confirmGenerateAudio` (~575–606) posta `{text, voice_id, style[,
  target_track_id]}` — **nenhum campo de engine/modelo hoje**.
- Não existe página de Configurações: o item "Configurações" do `AppLayout`
  (~L104–108) aponta para `profile.edit`. Não existem tabela `settings` nem
  `voice_bindings`; não há testes de geração.
- API do ElevenLabs (verificada 04/09/2026, docs oficiais): auth por header
  `xi-api-key`; `POST /v1/text-to-speech/{voice_id}` com
  `model_id=eleven_multilingual_v2` (default da API) e body
  `{text, voice_settings{stability, similarity_boost, style}}` → mp3;
  `GET /v1/voices` (vozes com `voice_id/name/category/preview_url/labels`);
  `GET /v1/user` (plano + cota de caracteres — valida a chave).

## Escopo

### 1. Interfaces e managers

```
app/Services/Tts/
 ├── TtsProvider.php        # contrato único (nuvem e local)
 ├── CloudTtsProvider.php   # interface opcional p/ engines com chave de API
 ├── TtsManager.php         # resolve engine por request/settings/config
 ├── FishAudioProvider.php  # adapter do serviço existente (regressão zero)
 └── ElevenLabsProvider.php # novo (nuvem)
app/Services/ElevenLabs/ElevenLabsClient.php   # HTTP puro da API
app/Services/Engines/EngineCredentials.php     # chave: usuário → global
app/Services/Sts/
 ├── StsProvider.php        # interface (motores entram na T5)
 └── StsManager.php         # registry vazio nesta task
```

```php
interface TtsProvider
{
    public function name(): string;                    // 'fish', 'elevenlabs', 'chatterbox' (T4)...
    /** Estilos suportados: ['normal' => 'Normal', ...] — os 5 ids universais. */
    public function styles(): array;
    public function isConfigured(?User $user): bool;   // nuvem: chave resolvida; local (T4): runner ok
    /** Gera áudio e devolve binário mp3. VoiceNotBoundException se a voz não tem binding do provedor. */
    public function tts(string $text, Voice $voice, string $style): string;
    public function listVoices(?User $user): array;    // catálogo do provedor (quando houver)
}

interface CloudTtsProvider extends TtsProvider
{
    public function credentialSettingKey(): string;    // ex.: 'api_key_elevenlabs'
    public function globalFallback(): ?string;         // chave global do config/env ou null
    /** Valida a chave na API real: ['ok'=>bool, 'label'=>?string, 'detail'=>?string]. */
    public function verifyKey(string $apiKey): array;
}
```

- `FishAudioProvider` **delega** ao `FishAudioTts` existente (não mover/renomear
  a classe atual): resolve a voz por `fish_audio_voice_id` (coluna legada; a
  partir da T3 consulta o binding `provider='fish'` com fallback para a
  coluna); lança `VoiceNotBoundException` quando vazio (o controller converte
  em 422 como hoje). `styles()` repassa `FishAudioTts::STYLES`.
- `TtsManager`: `engine(?string $name = null): TtsProvider` (nome explícito →
  default do usuário em settings → default da config), `has(string $name): bool`,
  `available(User $user): array` → `[{id, label, kind, configured, styles}]`
  (mescla `config/engines.php` com `isConfigured` de cada provider).
- `StsManager`: apenas resolução por nome (registry vazio; motores na T5).

### 2. `config/engines.php` — registro com kind

```php
return [
    'defaults' => [
        'tts' => env('FISHDUB_DEFAULT_TTS', 'fish'),      // T4 muda o default p/ 'chatterbox'
        'sts' => env('FISHDUB_DEFAULT_STS', 'chatterbox_vc'),
    ],
    'tts' => [
        'fish' => [
            'label' => 'Fish Audio', 'kind' => 'cloud',
            'provider' => \App\Services\Tts\FishAudioProvider::class,
        ],
        'elevenlabs' => [
            'label' => 'ElevenLabs', 'kind' => 'cloud', 'model' => 'eleven_multilingual_v2',
            'provider' => \App\Services\Tts\ElevenLabsProvider::class,
        ],
        // T4: 'chatterbox' => ['label' => 'Chatterbox', 'kind' => 'local', ...]
        // Futuro: 'fishspeech' (local, gate NC — plano Free)
    ],
    'sts' => [], // preenchido na T5
    'globals' => [ // fallback quando o usuário não salvou a própria chave
        'fish' => env('FISH_API_KEY'),            // já existe hoje
        'elevenlabs' => env('ELEVENLABS_API_KEY'),
    ],
];
```

`.env.example` ganha as entradas vazias `FISH_API_KEY=`,
`FISH_BASE_URL_API=` e `ELEVENLABS_API_KEY=` (hoje não existe nenhuma).

### 3. Credenciais por usuário (banco, encrypted)

- Migration `..._create_settings_table.php`: `user_id` FK cascade, `key`
  string, `value` text nullable, unique(`user_id`,`key`). Model
  `App\Models\UserSetting` com `value` **sempre** encrypted (simplicidade:
  tudo encrypted; o model expõe `typed()`).
- `App\Services\SettingsRepository`: `get(User, key, default)` /
  `set(User, key, ?value)` (null remove); constantes em `SettingKeys`:
  `generation_strategy` (default `'tts'`), `default_tts_engine`,
  `default_sts_engine` (defaults da config) e agora **`api_key_fish`** e
  **`api_key_elevenlabs`**. Cache em memória por request.
- `App\Services\Engines\EngineCredentials`:
  ```php
  resolve(User $user, string $engine): ?string  // setting do usuário → config('engines.globals.{engine}') → null
  source(User $user, string $engine): ?string   // 'user' | 'global' | null
  mask(?string $key): ?string                   // 'sk-…ab12' (3 primeiros + 4 últimos)
  ```
- `FishAudioApi::make(?string $apiKey = null)` passa a aceitar override
  opcional (null → lê a config como hoje — **todos os call sites existentes
  ficam intocados**). `FishAudioProvider` resolve a chave via
  `EngineCredentials` e injeta no `make()`.
- **A chave nunca sai do backend**: endpoints devolvem apenas
  `{configured, source, masked}`; nunca logar. `encrypted` cobre o at-rest
  (APP_KEY — no desktop da T6 a chave é gerada por instalação).

### 4. ElevenLabs — client + provider

`ElevenLabsClient` (Laravel `Http`, base `https://api.elevenlabs.io`, header
`xi-api-key`, timeout 120 s — mesmo patamar do Fish):

- `tts(string $voiceId, string $text, array $voiceSettings): string` —
  `POST /v1/text-to-speech/{voiceId}` com `model_id` de
  `config('engines.tts.elevenlabs.model')` (default `eleven_multilingual_v2`)
  e body `{text, voice_settings}` → binário mp3 (output padrão da API
  mp3_44100_128 — mesma convenção mp3 do projeto). Erro → exceção com o
  `detail` do JSON da API; 401 → `InvalidApiKeyException`.
- `voices(): array` — `GET /v1/voices` → `[{id, name, category, description,
  preview_url, labels}]`.
- `user(): array` — `GET /v1/user` → `{tier, character_count, character_limit}`.

`ElevenLabsProvider implements CloudTtsProvider`:

- `isConfigured(?User)`: `EngineCredentials::resolve($user,'elevenlabs') !== null`.
- `tts(...)`: exige `$voice->binding('elevenlabs')` (senão
  `VoiceNotBoundException`) e chama o client com o mapeamento de estilo:

  | id universal | stability | similarity_boost | style |
  |---|---|---|---|
  | normal | 0.50 | 0.75 | 0.00 |
  | calmo | 0.65 | 0.75 | 0.00 |
  | feliz | 0.40 | 0.75 | 0.35 |
  | dramatico | 0.30 | 0.70 | 0.55 |
  | zangado | 0.35 | 0.70 | 0.50 |

  (valores iniciais ajustáveis; manter os 5 ids para UX uniforme.)
- `listVoices(?User)` = client `voices()`; `verifyKey(string $key)` = client
  `user()` com a chave candidata → `['ok'=>true, 'label'=>$tier,
  'detail'=>"cota {usada}/{limite}"]`; 401 → `ok=false` com "Chave inválida".

### 5. Tabela `voice_bindings`

- Migration `..._create_voice_bindings_table.php`: `voice_id` FK cascade,
  `provider` string (índice), `provider_voice_id` string nullable, `status`
  string default `'ready'` (`ready|missing|error`), `metadata` json nullable,
  unique(`voice_id`,`provider`), timestamps.
- Model `App\Models\VoiceBinding` + relação em `Voice`:
  `bindings(): HasMany` e `binding(string $provider): ?VoiceBinding`.
- **Seeder de migração** (dentro da migration): cada `Voice` com
  `fish_audio_voice_id` preenchido → binding `provider='fish'`,
  `provider_voice_id=<coluna>`, `status='ready'`. (Coluna legada permanece —
  remoção em task futura, após a T3 validar leitura pelos bindings.)

### 6. Configurações de engines — rotas, página e importação de vozes

Rotas (auth; controller `app/Http/Controllers/Settings/EngineSettingsController.php`):

- `GET /settings/engines` (`settings.engines`) → página Inertia com
  `[{id, label, kind, configured, source, masked, styles}]` + defaults do usuário.
- `POST /settings/engines/{engine}/credentials` `{api_key}` (required, min:20)
  → provider é `CloudTtsProvider`? `verifyKey` na API real → inválida: 422 com
  o detalhe; válida: `SettingsRepository::set(credentialSettingKey(), ...)` →
  resposta `{masked, source: 'user'}`. Engine sem credencial (local) → 422.
- `DELETE /settings/engines/{engine}/credentials` → remove o setting (cai no
  fallback global, se houver).
- `POST /settings/engines/{engine}/test` → `verifyKey` com a chave resolvida
  (ElevenLabs devolve tier/cota para exibir).
- `PATCH /settings/engines/defaults` `{default_tts_engine}` → salva o setting.
- `POST /settings/engines/elevenlabs/import-voices` → `listVoices()` e, para
  cada voz (premade + custom do usuário), `updateOrCreate` de `Voice`
  (`name`, `description`) + binding `provider='elevenlabs'`
  (`provider_voice_id`, `metadata{category, preview_url}`) — idempotente
  (procura binding existente do usuário com o mesmo `provider_voice_id`);
  retorna `{imported, total}`.

Página `resources/js/Pages/Settings/Engines.tsx` (TSX, tema do `AppLayout`):

- Card por engine: badge **Nuvem/Local**, status (**Conectado** / Chave global
  configurada / Não configurado), chave mascarada, campo para salvar nova
  chave (validação real → erro amigável inline), botões **Testar**/**Remover**
  e link para obter a chave (fish.audio / elevenlabs.io/profile).
- Card ElevenLabs: plano/cota após test/conexão + botão **"Importar vozes"**
  (contagem importada; as vozes passam a aparecer na lista do usuário).
- Select **"Engine padrão"** (`PATCH defaults`). O item "Configurações" do
  `AppLayout` passa a apontar para `route('settings.engines')` (Profile
  continua existindo; acrescentar atalho "Perfil" se necessário).

### 7. Seletor de engine na geração + roteamento no controller

- `ChapterController@show` (props do Editor): `engines =
  TtsManager->available($user)`, `engineDefault` (setting/config) e
  `voiceAvailability: {voiceId: [engineIds]}` (fish = `fish_audio_voice_id`
  ou binding; elevenlabs = binding).
- `GenerateAudioModal`: novo **dropdown "Motor de voz"** no topo (badge
  Nuvem/Local; default do usuário; memoriza a última usada no `localStorage`).
  - Engine cloud **sem chave** → formulário inline **"Conectar {label}"**:
    campo de chave → POST credentials → erro inline → sucesso prossegue.
  - Estilos trocam conforme `styles()` da engine selecionada (mesmos 5 ids —
    a UI visual não muda).
  - `speakers` sem a engine selecionada → badge "indisponível para {label}"
    (fish mantém fallback da coluna legada — nada quebra).
- `Editor.tsx confirmGenerateAudio` (~575–606): incluir `engine` nos dois
  payloads (generate e regenerate).
- `TrackController@generateAudio`/`regenerateAudio`:
  - Novo campo opcional `engine` (nullable string; `TtsManager::has()` senão
    422 "Engine desconhecida"). Default = setting do usuário → config (fish).
  - `style` passa a ser validado contra `styles()` **do provider resolvido**
    (migra do `Rule::in(array_keys(FishAudioTts::STYLES))` hardcoded).
  - A chamada vira
    `app(TtsManager::class)->engine($engine)->tts($text, $voice, $style)` —
    todo o resto (armazenamento, ffprobe, casamento por `start_time` ±1 ms,
    `archiveClipHistory`, `is_generated`) permanece idêntico. Catch
    `VoiceNotBoundException` → 422 (caso fish mantém a mensagem exata de
    hoje; demais engines: "Esta voz não está vinculada ao {label}.").

### 8. Roteamento nuvem × local (a matriz que a T4 herda)

|  | cloud (fish, elevenlabs) | local (chatterbox na T4; fishspeech no futuro) |
|---|---|---|
| Credencial | `EngineCredentials` (usuário → global) | sem chave; `isConfigured` = runner `/healthz` |
| Execução nesta task | síncrona no request (como hoje) | — (ainda não existe) |
| Execução na T4 | job `GenerateClipAudio` **sem tocar o Model Registry** | job + `load/waitReady` + overlay "Carregando modelo..." |
| Contrato | `TtsProvider` idêntico | `TtsProvider` idêntico (fala com o sidecar) |

A T4 decide pelo `kind` do registry — nunca por `if engine == 'x'` no controller.

### 9. Testes

- Unit: `SettingsRepository` (set/get/remove; **select cru não contém o
  valor**); `EngineCredentials` (usuário > global > null; `mask`);
  `TtsManager` (default/override/has/available).
- Feature credenciais (`Http::fake` ElevenLabs `user()` 200/401): salvar
  criptografa, resposta sem valor em claro, remover cai no global, engine
  inexistente → 404/422.
- Feature `import-voices` (`Http::fake` `/v1/voices`): cria Voice + bindings,
  idempotente.
- Feature `generateAudio` com **provider fake** registrado via config
  (`config(['engines.tts.fake' => [...]])`, classe em `tests/`): sucesso,
  `VoiceNotBoundException` → 422, engine inválida → 422, style fora dos 5 da
  engine → 422 e **sem `engine` no request → provider fish fake com
  comportamento idêntico ao atual**. Nenhum teste chama API real.

## Fora de escopo

Job assíncrono/`GenerateClipAudio` (T4) · engines locais/sidecar (T4) · STS
(T5) · **clonagem/criação de voz VIA ElevenLabs** (aqui só importação e
consumo) · aba "Catálogo ElevenLabs" no `ChooseVoiceModal` (T3 — as vozes
importadas já aparecem em "Minhas vozes") · UI de bindings/badges completos
(T3) · gating Free × Premium · streaming/WebSocket.

## Critérios de aceite

- [ ] **Regressão zero fish**: sem campo `engine` e com a chave global do .env,
      gerar/regenerar funciona exatamente como hoje (mesma rota, mesmo
      resultado, mesmo 422 para voz sem fish_audio_voice_id).
- [ ] Página Configurações de engines: conectar Fish e ElevenLabs **pedindo a
      chave**, com validação real na API; valor salvo encrypted (select cru
      ilegível) e nunca retornado ao frontend (só máscara).
- [ ] No editor: selecionar ElevenLabs sem chave → formulário inline pede a
      chave, salva e prossegue; com chave + voz importada → **geração E2E**
      (mp3 na timeline, histórico igual ao do Fish).
- [ ] "Importar vozes" do ElevenLabs cria `Voice` + bindings `elevenlabs`
      (idempotente) e as vozes ficam utilizáveis na geração.
- [ ] Engine inválida → 422; voz sem binding da engine → 422 claro; estilo
      fora dos suportados pela engine → 422.
- [ ] `php artisan migrate` cria `settings` + `voice_bindings` com seed fish
      (contar antes/depois).
- [ ] `vendor/bin/pint` + `php artisan test` verdes (tests novos incluídos).

## Verificação

```bash
php artisan migrate
php artisan tinker --execute="App\Models\Voice::whereNotNull('fish_audio_voice_id')->count() == App\Models\VoiceBinding::where('provider','fish')->count() ? print('bindings ok') : print('DIVERGE');"
# a chave em claro nunca aparece no banco:
php artisan tinker --execute="print(substr((string) DB::table('settings')->where('key','api_key_elevenlabs')->value('value'), 0, 10));"
php artisan test --filter="Settings|Engine|GenerateAudio|ElevenLabs"
vendor/bin/pint
# manual: Configurações → conectar ElevenLabs → Importar vozes
#         → Editor → gerar clip com engine ElevenLabs → mp3 na timeline
```

## Referências (verificadas 04/09/2026)

- ElevenLabs — Text to Speech: <https://elevenlabs.io/docs/overview/capabilities/text-to-speech>
- ElevenLabs — API reference (create speech): <https://elevenlabs.io/docs/api-reference/text-to-speech/convert>
- ElevenLabs — Modelos (multilingual v2): <https://elevenlabs.io/docs/overview/models>
