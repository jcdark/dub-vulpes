# Task T8 — OmniVoice (k2-fsa): engine TTS local de clonagem multilíngue no ai-runner

> **Depende de:** T4 (geração async + Model Registry) e T5 (estratégia mista) · **Item do pedido:** OmniVoice como TTS (STS não existe no modelo) · **Tamanho:** G
>
> **Atualização (09/09/2026, pós-implementação):** o plano original (runtime
> `ai_runner` na venv principal) foi **pivotado para sidecar dedicado** ao se
> descobrir na prática que `omnivoice` exige `transformers>=5.3` enquanto o
> `qwen-tts` pinna `transformers==4.57.3` — incompatíveis na mesma venv.
> Implementado como sidecar próprio (porta 8767, venv em `engines/omnivoice`),
> mesmo padrão do Seed-VC. As seções abaixo já refletem a arquitetura final.

## Objetivo

Registrar o **k2-fsa/OmniVoice** como engine TTS local (`kind: 'local'`,
`runtime: 'ai_runner'`) com **clonagem zero-shot por clipe de referência**,
cobrindo **todos os pontos do sistema** onde as engines existentes
(chatterbox/qwen3) já entram:

1. **Sidecar dedicado**: `resources/python/omnivoice_server.py` (porta 8767)
   com o contrato do ai-runner — `/healthz`, `/models/status|load|unload`,
   `/tts` (clonagem com `ref_audio` + `ref_text` opcional) e `/voice-design`
   (backend pronto para a T9).
2. **PHP**: entrada em `config/engines.php` + provider `OmnivoiceProvider`
   (contrato `TtsProvider`) + mapas por id que listam engines por voz.
3. **UI**: tela TTS, modal Gerar Áudio do editor (círculo carregado, vozes
   compatíveis, plano de etapas ejeção/carga), Configurações → Engines,
   Dashboard, badge/filtro em Vozes.
4. **Instalação**: pacote `omnivoice` na venv principal; pesos baixam do HF
   na primeira carga (mesmo mecanismo do qwen3).

**STS:** o OmniVoice **não possui modo de conversão de timbre** (só síntese
com clonagem embutida) — não vira engine STS. O STS do sistema segue
chatterbox_vc/seed_vc. A etapa STS pós-geração (estratégia `tts_sts`)
mantém o comportamento do qwen3: aplicada quando a estratégia/referência
pede, pois re-imprime o timbre da **referência da faixa** (que pode diferir
da voz usada no TTS).

## Decisões

| Questão | Decisão |
|---|---|
| Runtime | Sidecar **dedicado** (porta 8767, venv `engines/omnivoice`) — o pacote `omnivoice` exige `transformers>=5.3`, incompatível com o `qwen-tts` da venv do ai-runner. Mesmo contrato `/models/*` do ai-runner (padrão Seed-VC), então o `LocalModelManager` é reaproveitado apontando a baseUrl. Residência 1 TTS + 1 STS, planner de etapas e status passivo funcionam por config. |
| dtype | `bf16` em CUDA com suporte, senão `fp32`; override env `FISHDUB_OMNIVOICE_DTYPE`. Mesma política que corrigiu o NaN do qwen3 (README oficial usa fp16; bf16 tem a faixa do fp32 e é o seguro em Ampere). |
| Instalação | `php artisan fish:engines --install=omnivoice` cria a venv `engines/omnivoice` (torch 2.6 trio do perfil + `omnivoice` + fastapi/uvicorn). Pesos `k2-fsa/OmniVoice` baixam do HF na 1ª carga (cache na própria engines/); env `FISHDUB_OMNIVOICE_MODEL` permite trocar de variante. |
| `ref_text` | `example_text` da voz quando existir (ICL, melhor fidelidade); sem ela o Whisper embutido do próprio modelo transcreve o clipe (baixa o Whisper na 1ª utilização). |
| Estilos | `styles()` = `[]` — o modelo não tem parâmetro de estilo; a UI mostra o conjunto default neutro. |
| Voice design | Fica na T9 (mesmo modelo, modo instruct). |

## Contexto do projeto (estado atual — verificado 09/09/2026)

- `config/engines.php`: tts `fish`/`elevenlabs` (cloud), `chatterbox`/`qwen3`
  (`ai_runner`), `fish_speech_v1/v2` (runtime null); sts `chatterbox_vc`
  (`ai_runner`) + `seed_vc` (`seedvc`). Controllers/editor decidem por
  `kind`/`runtime` — nunca por id.
- `resources/python/ai_runner/main.py`:
  - `LOADERS` (~L112-117): `chatterbox`, `chatterbox_vc`, `qwen3`,
    `qwen3_design` — ponto único de registro; `/models/load`, `/models/unload`
    e `/tts` rejeitam engine fora do dict.
  - `_load_qwen3` (~L81-101): política de dtype a copiar (override
    `FISHDUB_QWEN3_DTYPE` → bf16/fp32).
  - `/tts` (~L218-284): ramo `if request.engine == "qwen3":` com
    `generate_voice_clone` + `soundfile`; default chatterbox com `torchaudio`.
    `TtsRequest` (~L153-164) já tem `engine/text/language/reference_path/
    out_path/ref_text/exaggeration/cfg_weight`.
  - `_cuda_context_corrupted`/`_schedule_runner_restart` (~L120-140):
    auto-restart em device-side assert (usar nos handlers novos).
- `app/Services/Tts/QwenTtsProvider.php`: template do provider —
  `ttsWith('qwen3', [...])` com `ref_text`; `installed()` =
  `EnginePaths::runnerInstalled()`; `assertVoice` exige
  `reference_audio_path`; ffmpeg wav→mp3 no final.
- Geração: `GenerationStepPlanner` (etapas eject/load/tts/sts por
  kind/runtime — genérico), jobs `GenerateTtsAudio`/`GenerateClipAudio` com
  `steps` persistidas e polling `/generations/{id}/status`.
- UI genérica por config (sem mudança para listar): tela TTS
  (`tts.engines`), `GenerateAudioModal` (círculo via `/models/status`,
  filtro por `voice.engines`, etapas com label do backend), Dashboard,
  filtro de Vozes, `LocalVoiceModal`.
- **Mapas por id (pontos manuais)**: `ChapterController` (~L134-143, engines
  por voz do editor) e `VoiceController::enginesOfVoice` (~L168-193, engines
  da voz para a tela Vozes/badges). `TtsController::voicesForEngine` default
  (`reference_audio_path !== null`) já cobre o OmniVoice.
- `resources/js/Components/VoiceCard.tsx` `ENGINE_BADGES` (~L15-22): ordem
  fish, elevenlabs, chatterbox, qwen3, fish_speech_v1, fish_speech_v2.
- `resources/js/Pages/Settings/Engines.tsx`: notas locais via
  `LOCAL_NOTE_KEYS`/`localNotes` (~L95-101/157-163) + i18n
  `settings.notes.<id>`.
- Venv principal `.venv-fishdub` (overlays cuda/dml/cpu do `setup_env.py`);
  runner sobe via `fish:runner` (env `FISHDUB_MODELS_DIR`,
  `FISHDUB_ENV_PROFILE`, `FISHDUB_HF_TOKEN`).
- `resources/python/ai_runner/requirements.txt`: fastapi, uvicorn,
  chatterbox-tts (o `qwen_tts` foi instalado manualmente — dívida conhecida;
  para o omnivoice, pinar no arquivo).
- Testes de referência: `LocalEnginesTest` (config), `DashboardTest`
  (registro do qwen3 ~L57-63), `EditorVoicesEnginesTest` (engines da voz),
  `GenerateClipAudioTest` (plano/residência), `TtsScreenTest` (plano com
  labels).

## Escopo

### 1. Sidecar — ai_runner (`resources/python/ai_runner/`)

- `load_omnivoice()` (copiar a política do `_load_qwen3`):
  `OmniVoice.from_pretrained(os.environ.get("FISHDUB_OMNIVOICE_MODEL",
  "k2-fsa/OmniVoice"), device_map=resolve_device(), dtype=bf16|fp32 com
  override FISHDUB_OMNIVOICE_DTYPE)`.
- `LOADERS["omnivoice"] = load_omnivoice`.
- `/tts`: ramo `if request.engine == "omnivoice":` junto ao do qwen3 —
  `model.generate(text=request.text, ref_audio=request.reference_path,
  ref_text=request.ref_text or None, num_step=32)` → áudio 24 kHz →
  `soundfile.write(out_path, audio[0], 24000)` → resposta padrão
  `{out_path, sample_rate: 24000, duration}`. Sem campos novos no
  `TtsRequest`.
- Except do ramo novo: manter `_cuda_context_corrupted` →
  `_schedule_runner_restart`.
- `requirements.txt` += `omnivoice` (pin da versão validada no ambiente).

### 2. PHP

- `config/engines.php` (após `qwen3`): `'omnivoice' => ['label' =>
  'OmniVoice', 'kind' => 'local', 'runtime' => 'ai_runner', 'provider' =>
  OmnivoiceProvider::class]` + `use`.
- Novo `app/Services/Tts/OmnivoiceProvider.php` (template
  `QwenTtsProvider`): `name() 'omnivoice'`; `isConfigured()` = runner
  healthy; `installed()` = `EnginePaths::runnerInstalled()`;
  `assertVoice()` exige `reference_audio_path`; `styles()` = `[]`;
  `tts()` → `LocalModelManager::ttsWith('omnivoice', [text, language,
  reference_path, out_path, ref_text = voice->example_text quando houver])`
  + ffmpeg wav→mp3 (padrão existente).
- `ChapterController` mapa engines por voz (~L134-143): `'omnivoice' =>
  $voice->supportsTts('omnivoice')`.
- `VoiceController::enginesOfVoice` (~L168-193): incluir `omnivoice`.
- **Automático (não tocar)**: `TtsManager`, `LocalModelManager`
  (`registryEngines`/`ttsWith`), `ModelsController` (allStatus/switch/eject),
  `EngineResidency`, `GenerationStepPlanner`, jobs, `TtsController`
  (engines/generate/`voicesForEngine` default), `EngineSettings::
  updateDefaults`, `Voice::supportsTts` (default = tem clipe),
  `VoiceController::localEngines/storeLocal`.

### 3. Frontend

- `VoiceCard.tsx` `ENGINE_BADGES` += `{id: 'omnivoice', label: 'OmniVoice'}`.
- `Settings/Engines.tsx`: `LOCAL_NOTE_KEYS`/`localNotes` += omnivoice (nota
  local; sem `INSTALL_COMMANDS` — não há instalador dedicado).
- Locales pt/en: `settings.notes.omnivoice`.
- **Sem mudança** (genéricos): tela TTS, `GenerateAudioModal`
  (dot/filtro/etapas), Dashboard, filtro de Vozes, `LocalVoiceModal`,
  `generationSteps.ts`.

### 4. Instalação e ativação

1. `pip install omnivoice` na `.venv-fishdub` → validar
   `python -c "import omnivoice"` e que a versão do torch não mudou.
2. Pinar no `requirements.txt`; restart do runner (encerrar
   `php artisan fish:runner` + processo python — o supervisor sobe no
   próximo uso).
3. `POST /models/load {"engine":"omnivoice","role":"tts"}` baixa os pesos na
   1ª carga; smoke test GPU: `/tts` com clipe de referência (wav 24 kHz,
   tempo de carga e VRAM — RTX 3060 12 GB; a residência 1 TTS já cobre a
   troca com chatterbox/qwen3).

### 5. Testes

- `LocalEnginesTest`: config inclui `omnivoice` (label/kind/runtime).
- `DashboardTest`: `test_omnivoice_esta_registrado_como_engine_tts_local`
  (padrão do teste do qwen3).
- `EditorVoicesEnginesTest`: `assertContains('omnivoice', ...)` na voz local
  com clipe.
- Suite completa + `npm run build`.

## Fora de escopo

Voice design por atributos (T9) · engine STS OmniVoice (o modelo não tem
conversão de timbre) · cache de `VoiceClonePrompt` por voz
(`create_voice_clone_prompt` — otimização futura) · instalador dedicado em
`engines/` via `setup_engines.py` · streaming/batch (omnivoice-streaming) ·
mudar o default TTS dos usuários.

## Critérios de aceite

- [ ] Tela TTS lista OmniVoice (local) e gera com clonagem a partir do
      clipe da voz.
- [ ] Modal Gerar Áudio do editor: dot cinza (não carregado) → Gerar ejeta o
      TTS residente, carrega OmniVoice (plano de etapas eject/load/tts[/sts]
      com label "OmniVoice"), gera e fecha sozinho; dot verde depois.
- [ ] Voz com `reference_audio_path` é listada como compatível (Outras
      vozes/locutores); sem clipe não lista.
- [ ] Configurações → Engines mostra o card com load/eject; Dashboard lista
      OmniVoice como TTS local.
- [ ] Card de voz mostra o badge OmniVoice.
- [ ] Primeira carga baixa os pesos sem rebaixar o torch da venv.
- [ ] `php artisan test` + `vendor/bin/pint` verdes.

## Verificação

```bash
# 1. instalar e reiniciar o runner
.venv-fishdub/Scripts/pip install omnivoice
.venv-fishdub/Scripts/python -c "import omnivoice, torch; print(torch.__version__)"
# encerrar o runner atual (php artisan fish:runner + processo python) — o
# supervisor sobe um novo no próximo uso

# 2. smoke test direto no runner (payload em arquivo por causa dos acentos)
curl -s -X POST http://127.0.0.1:8765/models/load -H "Content-Type: application/json" \
  -d '{"engine":"omnivoice","role":"tts"}'
curl -s -X POST http://127.0.0.1:8765/tts -H "Content-Type: application/json" -d @omnivoice-smoke.json
# omnivoice-smoke.json: {"engine":"omnivoice","text":"Olá, teste de clonagem.",
#   "reference_path":"<caminho do clipe de referência>","out_path":"storage/app/tmp/omnivoice-smoke.wav"}

# 3. navegador: tela TTS, editor (modal Gerar Áudio), Configurações, Vozes
php artisan test --filter="LocalEngines|Dashboard|EditorVoicesEngines|GenerateClipAudio|TtsScreen"
vendor/bin/pint && npm run build
```
