# Task T4 — Geração assíncrona de voz + Model Registry (sidecar ai-runner)

> **Depende de:** T1 (venv/GPU) e T3 (vozes canônicas) · **Item do pedido:** pré-requisito do #3 (STS) · **Fase do roteiro:** F4 (§7.1, §7.4) + §9 (Model Registry)

## Objetivo

1. Converter a geração de voz de clip (hoje síncrona no request HTTP) para
   **job assíncrono com status + polling** — obrigatório porque motores locais
   demoram minutos para carregar/gerar.
2. Criar o **sidecar ai-runner** (FastAPI) com o **Model Registry**: modelos
   locais ficam residentes entre clips, com carregamento/descarga explícitos e
   ref-count por papel (regra do Chatterbox compartilhado TTS+STS).
3. Adicionar o primeiro motor local: **Chatterbox Multilingual V3** (TTS) via
   provider `ChatterboxProvider`, com o overlay de carregamento
   **"Carregando modelo {nomeDoModelo}, aguarde..."** na entrada do editor e na
   troca de engine, e a página de **Configurações** (engines padrão).

## Contexto do projeto (estado atual)

- `TrackController@generateAudio` (~632–710) e `regenerateAudio` (~717–764):
  síncronos, chamam `TtsManager->engine()->tts(...)` (após T0B), salvam mp3 em
  `projects/{p}/chapters/{c}/audio/tts-{clipId}-{uniqid}.mp3`, ffprobe, casam
  clip por `start_time` (±1 ms), `archiveClipHistory`, atualizam
  `content/media_path/media_offset/voice_id/is_generated/end_time`.
- Padrão job+status+polling: `SplitClipStems` + `chapter_splits` + rotas
  `...status`; polling no `Editor.tsx` (`splitClipStems` ~1180–1233, 3000 ms).
- `TtsProvider`/`TtsManager`/`config/engines.php` (kinds `cloud|local`)/
  `SettingsRepository`/`EngineCredentials` existem (T0B), com as engines cloud
  **fish** e **elevenlabs** já selecionáveis no editor (dropdown com conexão
  inline de chave) e a página `Settings/Engines` com credenciais pronta;
  `voices` têm `reference_audio_path` + `capabilities` (T3).
- `config/fishdub.php` (T0A) tem `python`, `hf_token`, `models_dir`.
- Venv `.venv-fishdub` + `env-profile.json` existem (T1).
- Queue: `database`, `php artisan queue:work` manual.
- Chatterbox (uso oficial):
  `ChatterboxTTS.from_pretrained(device).generate(text, audio_prompt_path=...,
  exaggeration=..., cfg_weight=...)` → wav (salvar com torchaudio em 24 kHz —
  `model.sr`). Pacote pip `chatterbox-tts` (MIT). Presets do projeto:
  dramático `cfg ~0.3 / exaggeration ~0.7`; normal `cfg 0.5 / exaggeration 0.5`.

## Escopo

### 1. Sidecar `resources/python/ai_runner/`

```
resources/python/ai_runner/
 ├── main.py            # FastAPI app + endpoints
 ├── registry.py        # ModelRegistry (ref-count por papel)
 └── requirements.txt   # fastapi, uvicorn, chatterbox-tts (pin; torch da venv)
```

- `ModelRegistry`: por engine → `{status: idle|loading|ready|error, model, refs: set[str]}`.
  - `acquire(engine, role)`: se `idle` → `loading` (carrega no worker thread;
    serializa loads com lock global), adiciona role em `refs`; se `ready` só
    adiciona. `role ∈ {tts, sts}`.
  - `release(engine, role)`: remove role; **unload automático quando `refs` fica
    vazio** (`del model`, `torch.cuda.empty_cache()` se aplicável) — esta é a
    regra que torna o Chatterbox compartilhado: enquanto `tts` OU `sts` seguirem
    referenciando, o modelo permanece.
  - `status()`: `{engine: {status, roles, vram_mb?}}`.
- Endpoints (JSON):
  - `GET /healthz` → `{ok, device, profile}` (lê `FISHDUB_ENV_PROFILE`).
  - `GET /models/status` → registry.status().
  - `POST /models/load` `{engine, role}` → 202 `{status}` (não bloqueia).
  - `POST /models/unload` `{engine, role}` → `{status}`.
  - `POST /tts` `{engine:"chatterbox", text, reference_path, out_path,
    exaggeration?, cfg_weight?}` → 200 `{out_path, sample_rate, duration}` —
    garante `acquire(engine,'tts')` (espera `ready` com timeout 600 s), gera e
    salva wav (torchaudio) em `out_path`. Erros → 500 `{detail}` estruturado.
- Device: do `env-profile.json` (`device_hint.chatterbox`: cuda senão cpu).
- Cache de modelos: `HF_HOME` apontando para `config('fishdub.models_dir')`
  (env `FISHDUB_MODELS_DIR` passada no boot) — downloads ~2 GB na 1ª carga.
- Boot: `php artisan fish:runner` (novo comando) sobe
  `<venv>/Scripts/python -m uvicorn ai_runner.main:app --host 127.0.0.1 --port 8765`
  com cwd `resources/python/ai_runner`, env (FISHDUB_MODELS_DIR,
  FISHDUB_ENV_PROFILE, HF_TOKEN), Process passthrough (log no console).
  Porta/host em `config/fishdub.php`: `'runner_url' => env('FISHDUB_RUNNER_URL', 'http://127.0.0.1:8765')`.
  Adicionar script composer `"runner": "php artisan fish:runner"` e documentar
  no `docs/INSTALACAO.md`: rodar `composer runner` junto do `queue:work`.

### 2. PHP — `LocalModelManager` + `ChatterboxProvider`

- `app/Services/LocalModelManager.php`: wrapper HTTP (Laravel Http, base
  `config('fishdub.runner_url')`, timeout 900):
  `status()`, `load(engine, role)`, `unload(engine, role)`,
  `waitReady(engine, timeout)` (poll status 1 s), `tts(...)` → binário/caminho.
  Estado espelhado em `Cache::store('database')` (`fishdub.models.{engine}`).
  Runner fora do ar → exceção `RunnerUnavailableException` com mensagem
  amigável ("inicie com `composer runner`").
- `app/Services/Tts/ChatterboxProvider.php` (registra em `config/engines.php`):
  `isConfigured()` = runner `/healthz` ok; `tts($text, Voice $voice, $style)`:
  exige `reference_audio_path` (senão `VoiceNotBoundException` "voz sem clipe de
  referência"), mapeia `style` → `(exaggeration, cfg_weight)` (normal/calmo/
  feliz/dramatico/zangado — usar presets documentados; default normal), grava
  wav em `storage/app/tmp/chatterbox-{uniqid()}.wav`, chama `/tts`, move o
  resultado para o disco `public`.
- **Conversão de áudio**: wav → mp3 128 k (padrão do projeto) via ffmpeg no
  próprio job (o mixdown espera mp3/flac no storage).

### 3. Migration `clip_generations` + job `GenerateClipAudio`

- Tabela: `clip_id` FK nullable (regenerate), `track_id` FK (faixa de legenda
  de origem), `user_id`, `kind` default `'generate'` (`generate|regenerate|convert`
  — `convert` é da T5), `engine`, `voice_id` FK, `style`, `strategy` default
  `'tts'`, `text` text nullable, `target_track_id` FK nullable, `status` default
  `'processing'` (`processing|loading|ready|failed`), `error` text nullable,
  `warning` string nullable (ex.: fallback), `media_path` string nullable,
  `completed_at`.
- Job `GenerateClipAudio` (template `SplitClipStems`, timeout 1800):
  1. `status='loading'` **apenas se `kind=local`** no registry (dispara
     `load(engine,'tts')` e `waitReady` — o frontend mostra o overlay com base
     nesse status). Engines cloud (fish/elevenlabs) vão direto a `processing`
     e **não tocam o Model Registry/runner** — decidir sempre pelo `kind`,
     nunca por id de engine.
  2. Resolve provider via `TtsManager->engine($this->engine)`; pega o binário;
     grava em `projects/{p}/chapters/{c}/audio/tts-{clipId}-{uniqid()}.{ext}`;
     ffprobe; **replica exatamente** a lógica atual do controller (casa clip por
     start_time ±1 ms ou regenera in place; `archiveClipHistory` antes de
     substituir; `end_time` pela duração; marca legenda `is_generated`).
  3. `status='ready'` + `media_path` + `completed_at`. Falha → `failed` + `error`;
     runner indisponível → mensagem do `RunnerUnavailableException`.
- Controllers: `generateAudio`/`regenerateAudio` passam a **validar e despachar**
  (criam `ClipGeneration` e retornam `{generation: id}` via Inertia — modal não
  bloqueia mais a request). Novas rotas:
  `GET /clips/generations/{generation}/status` (`clips.generateAudio.status`)
  → `{id, status, error, warning, media_url?, engine}` (policy dono).

### 4. Frontend

- `GenerateAudioModal`: após confirmar → POST (resposta imediata) → polling
  `clips.generateAudio.status` 2000 ms com estado "Gerando áudio..." no clip;
  `ready` → `router.reload()`; `failed` → alerta com `error`.
- **Overlay de modelo** `Components/Editor/ModelLoadingOverlay.tsx`: full-screen
  bloqueante com spinner + **"Carregando modelo {nomeDoModelo}, aguarde..."**
  (nome amigável: `chatterbox` → "Chatterbox Multilingual V3"; mapa em
  `config/engines.php` `label`). Acionado:
  1. **Na entrada do editor**: se o default do usuário for engine local e o
     registry não estiver `ready` → POST `models.load` indireto (ver abaixo) e
     overlay até `ready`.
  2. **Na troca de engine nas Configurações**: overlay enquanto a troca completa.
- Rotas auxiliares para o frontend orquestrar o registry:
  `GET /models/status` (`models.status`) e `POST /models/switch`
  (`models.switch` `{role: tts|sts, engine}`) — o switch faz
  `release(engine_antiga, role)` + `load(engine_nova, role)` via
  `LocalModelManager` e devolve o status (mantém a regra do ref-count: soltar
  `tts` de chatterbox não descarrega se `sts` ainda referencia).
- **Página Configurações — estender a `Settings/Engines` criada na T0B** (não
  criar página/rota nova; o link do menu e o select "Engine padrão" já
  existem): incluir as engines locais no select **Engine TTS padrão**
  (fish/elevenlabs/chatterbox) e adicionar **Engine STS padrão** (placeholder,
  populado na T5), salvos via `SettingsRepository`; ao trocar para engine
  local → chama `models.switch` → overlay; cards de engines locais mostram
  o status do runner (`models.status`).
- `Editor.tsx`: na montagem, props `defaultEngines` + `modelsStatus` (vindos do
  `ChapterController@show` via `LocalModelManager->status()`); dispara o fluxo
  de carga do(s) default(s) local(is) com overlay (só quando `idle/loading`).

### 5. Testes

- Unit `LocalModelManager` com Http::fake (load/waitReady/unload, runner fora).
- Feature geração assíncrona: `Queue::fake()` → POST cria `ClipGeneration` e
  despacha; rota status retorna ciclo; teste "happy path" completo com provider
  fake (gera wav fixture) validando clip atualizado + histórico arquivado.
- Feature `models.switch`: Http::fake do runner → assertions de release/load
  (incluindo: soltar `tts` de `chatterbox` com `sts` ativo NÃO chama unload —
  o fake do registry responde `refs` contendo `sts`).

## Fora de escopo

STS/`/sts` (T5) · Fish Speech local (licença NC — futura) · estratégia
`tts_sts` (T5) · credenciais/engines cloud novas (já entregues na T0B — aqui
elas apenas passam a rodar dentro do job) · download de modelo com barra de
progresso na UI (1ª carga usa o tempo do overlay; tela "Modelos locais" fica
para depois) · iniciar o runner automaticamente com o queue:work.

## Critérios de aceite

- [ ] Regressão zero fish: gerar/regenerar via Fish funciona igual (agora via
      job + polling, mesmo resultado final na timeline e no histórico).
- [ ] Com `composer runner` ativo: selecionar Chatterbox nas Configurações →
      overlay "Carregando modelo Chatterbox Multilingual V3, aguarde..." →
      pronto; gerar clip pt-BR com voz canônica (reference 10–30 s) produz mp3
      na timeline; segunda geração NÃO recarrega o modelo (registry `ready`).
- [ ] Entrar no editor com default chatterbox carrega o modelo automaticamente
      (overlay) sem interação do usuário.
- [ ] Regra do compartilhamento: com chatterbox em `tts`, um `models.switch`
      de `sts` não descarrega o modelo (validar `refs` no status).
- [ ] Runner desligado + engine local → `failed` com mensagem "inicie composer
      runner", sem stacktrace; fluxo fish segue funcionando.
- [ ] `php artisan test` + `vendor/bin/pint` verdes.

## Verificação

```bash
composer runner &            # terminal 1
php artisan queue:work &     # terminal 2
curl -s http://127.0.0.1:8765/healthz
# no app: Configurações → Engine TTS padrão = Chatterbox → overlay → gerar clip
curl -s http://127.0.0.1:8765/models/status
php artisan tinker --execute="App\Models\ClipGeneration::latest()->first()->only(['status','engine','strategy','media_path']);"
php artisan test --filter=GenerateClip && vendor/bin/pint
```
