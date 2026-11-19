# Engines de voz do fishDub

Todas as engines (nuvem e local) seguem o mesmo contrato (`TtsProvider` /
`StsProvider`) e são registradas em `config/engines.php`. A UI decide tudo
pelo `kind` (`cloud`|`local`) e pelo `runtime` — nunca por id.

## Visão geral

| Engine | Tipo | Runtime | Requisito de voz | Licença/observação |
|---|---|---|---|---|
| Fish Audio | TTS nuvem | — | binding `fish` | chave de API por usuário (fallback `FISH_API_KEY`) |
| ElevenLabs | TTS nuvem | — | binding `elevenlabs` | chave de API por usuário |
| Chatterbox **Multilingual V3** | TTS local | ai-runner (8765) | clipe de referência | MIT; 23 idiomas (`language=pt` default); pesos `t3_mtl23ls_v3` baixam na 1ª carga |
| Fish Speech V1 (S1-mini) | TTS local | servidor próprio (8086) | referência **+ texto do clipe** (`example_text`) | pesos CC-BY-NC-SA — **uso pessoal** — instalação MANUAL (`auto_install=false`) |
| Fish Speech V2 (S2-Pro) | TTS local | servidor próprio (8087) | idem | 4B — recomendação oficial **≥24 GB VRAM** — ⚠️ **OCULTA** (`enabled=false`, pendente de desenvolvimento) |
| Fish **Drama-3 — small** | TTS local | audio.cpp (8768) | referência **+ texto do clipe** (`example_text`) | GGUF drama3-small IQ3_XXS (~10,5 GB — cabe em 16 GB VRAM); Fish Audio Community (**não comercial** <US$ 500 mil/ano); **Windows-only**; instalação MANUAL (`auto_install=false`) — `fish:drama3:install` baixa binário+CUDA runtime+GGUF; `fish:drama3` sobe o `audiocpp_server` (API `/v1/audio/speech`) |
| Fish Speech V2 (S2-Pro) | TTS local | servidor próprio (8087) | idem | 4B — recomendação oficial **≥24 GB VRAM** — ⚠️ **OCULTA** (`enabled=false`, pendente de desenvolvimento) |
| Chatterbox **VC** | STS local | ai-runner (8765) | clipe de referência | modelo **próprio** de conversão de timbre — o Multilingual V3 é somente TTS |
| Seed-VC V2 | STS local | sidecar próprio (8766) | clipe de referência | checkpoints baixam na 1ª carga |

> **Chatterbox: TTS × STS.** O projeto Chatterbox traz dois modelos distintos:
> o **Multilingual V3** (`ChatterboxMultilingualTTS`, só síntese de fala) e o
> **ChatterboxVC** (conversão de voz/timbre). Não existe STS no V3 — a etapa
> STS usa o ChatterboxVC (ou o Seed-VC V2, a escolha do usuário).

Os labels do registry **não** carregam o sufixo “(local)” — a UI acrescenta
“(local)/(nuvem)” a partir do `kind`, evitando duplicação tipo
“Chatterbox Multilingual V3 (local) (local)”.

### ⚠️ Engine oculta (fish_speech_v2)

O **Fish Speech V2 (S2-Pro)** está marcado com `'enabled' => false` em
`config/engines.php` (pendente de desenvolvimento). Com o flag ativo, a engine some de
**todos** os caminhos do sistema — select do modal Clonar Voz e tela TTS
(`tts.engines`), select de voz local e vozes por engine (`VoiceController`), badges do
editor (`ChapterController`/`enginesOfVoice`), Configurações → Engines
(`TtsManager::available()`), `/models/status` (a menos que o servidor 8087 legado
esteja no ar), instalação automática (`pendingEngineInstalls`, `FishEnginesInstallAllCommand`)
e validações de geração (`generate`, `GenerationStepPlanner::load`). CLI continua
funcionando para dev.

> **Para reabilitar:** flipar `'enabled' => true` no `fish_speech_v2` de
> `config/engines.php`. Todo o resto volta automaticamente (é o único lugar com o
> flag). Se os pesos não estiverem instalados, a instalação automática passa a
> incluí-la novamente.

## Estratégia TTS + STS

Em **Configurações → Engines** o usuário escolhe a estratégia (`tts` ou
`tts_sts`) e o **motor STS** (ChatterboxVC × Seed-VC V2) — usado tanto na
estratégia mista quanto na ação manual “Converter com STS” do clip. A
seleção fica no setting `default_sts_engine` (criptografado por usuário).

### Voz de referência por faixa (timbre-alvo do STS)

Com a estratégia **TTS + STS** ativa, o **botão direito** no cabeçalho de
uma faixa de áudio abre o modal *Voz de referência*: busca com autocomplete
(setas + Enter) na biblioteca `reference_voices` do usuário, cadastro
rápido (nome + áudio 3–60 s + foto de avatar, salvos em
`storage/app/public/referencias`) e remoção do vínculo. A voz vinculada
aparece como segundo avatar sobreposto no cabeçalho da faixa (o dominante).
Prioridade do timbre no STS: **voz de referência da faixa > clipe canônico
da voz do locutor**.

## Motores locais adicionais — instalação e boot

Cada motor ganha clone próprio em `engines/` (gitignored) + venv dedicada,
para não conflitar com os pins da venv principal (torch 2.6, fixado pelo
Chatterbox):

```bash
# Fish Speech V1 (S1-mini ~0,5B — roda na RTX 3060 12 GB)
php artisan fish:engines --install=fish-speech --weights=v1

# Fish Speech V2 (S2-Pro 4B, ~16 GB de download — exige ≥24 GB VRAM)
php artisan fish:engines --install=fish-speech --weights=v2

# Seed-VC V2 (STS)
php artisan fish:engines --install=seed-vc

# Drama-3 (audio.cpp + GGUF ~14 GB no total)
php artisan fish:drama3:install          # --backend=cuda13.3|cuda12.4|cpu, --force
```

Sem `--install`, `fish:engines` imprime um relatório do que está instalado.

### Instalação automática × MANUAL (`auto_install`)

A instalação automática (disparada ao abrir Configurações → Engines) cobre
apenas **Seed-VC** e **OmniVoice** — `pendingEngineInstalls()` honra dois
flags do registry: `enabled=false` oculta a engine e `auto_install=false`
torna a instalação **manual**, pelo botão **Instalar** no card (POST
`settings.engines.manual-install.start`). Hoje os manuais são
**fish_speech_v1** (S1-mini) e **drama3** — decisão do dono em 29/10/2026
(nada de GB baixando sem o usuário pedir).

Cada instalação manual escreve o passo a passo no **slot próprio**
(`EnginesInstallStatus` com slot = id do motor; o Drama-3 em
`drama3-install-status.json`, o S1-mini em `fish_speech_v1-install-status.json`)
— o `fish:engines:install-all` aceita `--only={engine}` + `--slot={slot}`
para instalar um único motor no arquivo de status certo. O `fish:drama3:install`
é comando próprio (binários audio.cpp + GGUF, sem venv Python).

### Boot manual (opcional — desenvolvimento)

O dia a dia **não exige terminal**: quando um job/status precisa de um
serviço local e ele está fora do ar, o `LocalServerSupervisor` sobe o
comando artisan correspondente em segundo plano (log em
`storage/logs/{runner,fishspeech-v1,seedvc}.log`) e repete a chamada. Em
desenvolvimento ainda é possível subir manualmente, para ver o log no
console:

```bash
composer runner                                        # ai-runner: Chatterbox TTS/VC (8765)
composer fishspeech          # ou: php artisan fish:fishspeech --version=v1   # Fish Speech (8086/8087)
composer seedvc              # ou: php artisan fish:seedvc                     # Seed-VC V2 (8766)
```

Como funciona o início automático:

- **Gatilhos**: status `/models/status` (UI mostra “Iniciando…” e faz
  polling) e as chamadas de geração (`/tts`, `/sts`, `/models/load`) — um
  `ConnectionException` dispara o boot e uma repetição única da chamada.
- **Debounce**: marcador em `storage/app/local-engines/*.boot` evita dois
  boots simultâneos (janela de 10 min).
- **Timeouts** (`.env`): `FISHDUB_BOOT_TIMEOUT_RUNNER` (240 s),
  `FISHDUB_BOOT_TIMEOUT_SEEDVC` (600 s), `FISHDUB_BOOT_TIMEOUT_FISHSPEECH`
  (600 s). Desativa com `FISHDUB_AUTOSTART_LOCAL=false`.
- **EXE (NativePHP)**: defina `FISHDUB_PHP_BINARY` apontando para o php
  empacotado — no WAMP/Apache o `PHP_BINARY` pode apontar para o httpd.
- **Render de páginas nunca faz HTTP**: `TtsManager/StsManager::available()`
  expõem `configured` a partir do filesystem (`installed()`); a saúde real
  vem só do polling `/models/status` (com `connect_timeout` curto).

- **Fish Speech** roda o `tools/api_server.py` oficial do clone — modelo
  sempre residente no processo do servidor; o provider só fala HTTP
  (`POST /v1/tts` com o clipe de referência + `example_text` em base64).
- **Seed-VC V2** roda o sidecar `resources/python/seed_vc_server.py`
  (venv do clone), com o mesmo contrato `/models/*` do ai-runner: carga em
  background, ref-count por papel e `/sts` escrevendo wav.

### Ports e URLs (configuráveis via .env)

`FISHDUB_RUNNER_URL` (8765) · `FISHDUB_FISHSPEECH_V1_URL` (8086) ·
`FISHDUB_FISHSPEECH_V2_URL` (8087) · `FISHDUB_SEEDVC_URL` (8766).

## YuE2 — ComfyUI do módulo de músicas (categoria Sing)

Engine de GERAÇÃO musical (docs/MODULO_MUSICAS): gera covers cantados
(melodia do áudio original + letra pt-BR da grade) pelo ComfyUI headless na
porta **8189** — a mesma instalação do skill `/cover`
(`D:\Comfy-Desktop\…`, configurável por env).

- **Instalação MANUAL (padrão Drama-3)**: o app NUNCA instala o ComfyUI —
  detecta o dir (`FISHDUB_COMFYUI_DIR` + venv) e instrui; os MODELOS são
  baixados pelo botão "Instalar modelos" na tela Engines
  (`fish:yue2:install`, slot `yue2` do `EnginesInstallStatus`): checkpoint
  `yue2_3b_int8_convrot.safetensors` (~3,7 GB) + encoder
  `sheetsage2_bf16.safetensors` (~1,3 GB) do HF `Comfy-Org/YuE2`, para o
  models dir declarado no `extra_model_paths_cover.yaml`.
- **Boot**: `php artisan fish:comfyui` (ou automático pelo supervisor quando
  uma geração precisa dele). A placa é resolvida pela **policy por NOME**
  na ordem do TORCH (`--cuda-device`) — o device usado fica no estado
  `storage/app/local-engines/comfyui-server.json` e aparece no card.
- **Fallback de VRAM (REGRAS §5 do módulo)**: antes de gerar, o job ejeta os
  motores de voz residentes e consulta `/system_stats`; com menos de
  `FISHDUB_COMFYUI_VRAM_MIN_MB` (default 6144) livres, o supervisor RE-SOBE
  o ComfyUI na placa de apoio compatível. Nenhuma placa comporta → a
  geração falha com mensagem clara (nunca CPU).
- **API**: `GET /system_stats` (health/VRAM), `POST /prompt` (workflow no
  formato API; HTTP 400 = campos avançados faltando no node — corpo sempre
  logado), `GET /history/{id}` (poll ~3 s). Workflow: 10 nodes espelhando
  `cover_yue2_vocal_a_api.json` (builder `App\Services\Music\YuE2Workflow`).
- **Campos obrigatórios** do node `YuE2GenerateMusic`: temperature, top_p,
  top_k, repetition_penalty (defaults vencedores: 0.7 / 0.85 / 50 / 1.2;
  steps 32, cfg 1.0, dpm_2 + sgm_uniform, seed base 20261121).

## Notas de operação

- **Após alterar código PHP dos jobs**, reinicie o `php artisan queue:work`
  (o worker mantém as classes antigas em memória).
- A página **Configurações → Engines** mostra o status de cada servidor
  (ativo / iniciando automaticamente… / erro) e continua sondando enquanto
  houver serviço subindo.
- `engines/` está excluído do build desktop (`cleanup_exclude_files`) — o
  bundling do runtime Python continua sendo escopo da T7.
