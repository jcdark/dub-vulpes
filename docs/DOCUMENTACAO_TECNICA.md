# fishDub — Documentação Técnica

> Versão do documento: 1.0 · Setembro/2026
> Escopo: referência de desenvolvimento para novos desenvolvedores e base para decisões de arquitetura (ex.: empacotamento desktop — ver `ANALISE_DESKTOP.md`).

---

## 1. Visão geral

**fishDub** é uma aplicação web de **dublagem assistida por IA** com editor de áudio multitrilha no estilo "Sony Vegas". O fluxo central do produto é:

1. Criar um **projeto** e fazer upload de um **vídeo/áudio original** por capítulo.
2. **Importar legendas** (`.srt` / `.ass`) que viram clipes de texto na timeline.
3. Atribuir **vozes** (buscadas, clonadas ou desenhadas na API do Fish Audio) a falas/trilhas.
4. **Gerar a dublagem por TTS** clipe a clipe, com presets de estilo/emocional.
5. **Separar stems** (voz original × instrumental × efeitos) com modelos de IA locais (UVR-MDX / Demucs / WhisperX).
6. **Mixar e exportar** o resultado final (mixdown do capítulo ou exportação por trilha) via FFmpeg.

O sistema é composto por **três runtimes que cooperam**:

| Runtimes | Papel |
|---|---|
| **PHP (Laravel 13)** | Aplicação web, API, ORM, filas, orquestração de tudo |
| **Python + IA** | Pipeline de separação de stems e diarização (`resources/python/audio-split.py`) |
| **FFmpeg/FFprobe** | Extração de áudio, corte, mixagem e exportação (chamado por PHP **e** por Python) |

Serviços externos:

- **Fish Audio** (`https://api.fish.audio`) — TTS, design/clone de vozes, gerenciamento de modelos de voz.
- **Hugging Face** — diarização de locutores (pipeline WhisperX + pyannote; exige token).

---

## 2. Stack tecnológica

### 2.1 Backend

| Tecnologia | Versão (composer) | Uso |
|---|---|---|
| PHP | `^8.3` | Runtime |
| Laravel Framework | `^13.17` | Aplicação, filas, Eloquent, Inertia server-side |
| Inertia.js (inertia-laravel) | `^2.0` | Ponte SPA React ↔ Laravel sem API separada |
| Laravel Sanctum | `^4.0` | Autenticação (presente no skeleton) |
| Spatie laravel-permission | `^8.3` | RBAC (roles/permissions) |
| Tightenco Ziggy | `^2.0` | Rotas nomeadas do Laravel disponíveis no front (`route()`) |
| Laravel Tinker | `^3.0` | REPL |

Dev: Breeze (scaffold de auth), Pint (formatação), Pail (logs), Pao, PHPUnit `^12.5`, Collision, Faker, Mockery.

### 2.2 Frontend

| Tecnologia | Uso |
|---|---|
| React 18 + @inertiajs/react | SPA renderizada pelo Inertia |
| Vite 8 + laravel-vite-plugin | Build/dev server |
| Tailwind CSS (`@tailwindcss/vite` 4 + config 3) + PostCSS + forms | Estilização |
| @headlessui/react | Componentes acessíveis |
| @dnd-kit (core, sortable, utilities) | Drag & drop da timeline (clipes e trilhas) |
| lucide-react | Ícones |
| concurrently | Usado por `php artisan dev` para orquestrar processos |

> ⚠️ Nota: o projeto contém **Tailwind 3 e Tailwind 4 ao mesmo tempo** (`tailwindcss ^3.2.1` + `@tailwindcss/vite ^4.0` + `tailwind.config.js` + `postcss.config.js`). Antes de qualquer upgrade, eliminar essa duplicidade.

### 2.3 Banco de dados e infra

- **PostgreSQL** (dev — `DB_CONNECTION=pgsql`) — migrations agnósticas via Schema builder (SQLite em testes e no desktop futuro).
- **Sessions, cache e fila no banco** (`SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`) — zero dependência de Redis para rodar. Isso é intencional e relevante para o empacotamento desktop.
- **Binários externos obrigatórios no PATH**: `ffmpeg`, `ffprobe`, `python` (com as libs de IA instaladas), `demucs` (CLI, para o modo `--effects`).

### 2.4 Ambiente Python (pipeline de IA)

Script: `resources/python/audio-split.py`. Dependências diretas:

| Pacote | Papel |
|---|---|
| `numpy`, `scipy`, `pandas` | Matemática de sinais (STFT/ISTFT do ensemble), DataFrame da diarização |
| `audio-separator` (+ `onnxruntime`) | Separação 2-stem com modelos UVR-MDX **ONNX locais** |
| `torch` (CUDA) | Backend do Demucs e do WhisperX; no Windows, as DLLs CUDA do torch também são adicionadas ao PATH para o onnxruntime achar a GPU |
| `demucs` | Separação 4-stems (modo `--effects`) |
| `whisperx` | Transcrição + alinhamento + diarização (modo `--split`) |
| `ffmpeg/ffprobe` (sistema) | Extração, corte e mixagem |

Modelos embarcados no repositório (`resources/python/models/`):

- `UVR-MDX-NET-Voc_FT.onnx` (vocal)
- `UVR-MDX-NET-Inst_HQ_2.onnx`, `_HQ_3.onnx`, `_HQ_5.onnx`, `UVR-MDX-NET-Inst_Main.onnx` (instrumental — usados no modo ensemble)

Modelos baixados sob demanda (não no repositório): `htdemucs` (Demucs) e `medium` (Whisper) + modelo de alinhamento e pyannote (HF).

---

## 3. Arquitetura

```text
┌────────────────────────────────────────────────────────────────────────┐
│                              NAVEGADOR                                  │
│   React (Inertia) — Pages: Projects, Editor (timeline), Voices, ...     │
│   dnd-kit (drag&drop) · waveform · polling de status de jobs            │
└───────────────────────────┬────────────────────────────────────────────┘
                            │ HTTP (Inertia + rotas nomeadas Ziggy)
┌───────────────────────────▼────────────────────────────────────────────┐
│                          LARAVEL (PHP 8.3)                              │
│  Routes/web.php → Controllers                                          │
│   ├─ ProjectController / ChapterController / TrackController            │
│   ├─ VoiceController / EmotionController                               │
│   ├─ Services: FishAudioApi · FishAudioTts · SubtitleParser             │
│   └─ Queue (driver: database)                                          │
│        ├─ SplitClipStems  ──┐                                          │
│        ├─ SplitAudioStems ──┼─► spawn `python audio-split.py`           │
│        ├─ ExportTrackAudio ─┼─► spawn `ffmpeg`                          │
│        └─ MixdownChapterAudio ┘                                         │
│  PostgreSQL dev / SQLite testes (dados + sessão + cache + fila)                                │
└───────┬──────────────────────────────────┬─────────────────────────────┘
        │ cURL (REST)                      │ Process (subprocess)
┌───────▼────────────┐          ┌──────────▼──────────────────────────────┐
│  Fish Audio API    │          │  PYTHON (audio-split.py)                │
│  - POST /v1/tts    │          │   - audio-separator (ONNX/DirectML)     │
│  - voice design    │          │   - demucs (CUDA)                       │
│  - model CRUD      │          │   - whisperx + pyannote (HF token)       │
│  - clone multipart │          │   - ffmpeg/ffprobe                       │
└────────────────────┘          └─────────────────────────────────────────┘
        │                                  │
        └──────── arquivo ###################### storage/app/public ############
```

### Decisões de arquitetura relevantes

- **TTS é síncrono, separação/mixagem são assíncronos.** `generateAudio()` chama o Fish Audio dentro da requisição HTTP (timeout curl 120 s); split e exportação entram na fila e o frontend faz **polling** dos endpoints `*/status` (`TrackExport`, `ChapterExport`, `ChapterSplit` têm máquina de estados `pending → ready/failed`).
- **Frontend compilado é estático.** Em runtime não há Node — `public/build` serve o bundle pronto. Importante para empacotamento.
- **Processos externos são invocados por nome** (`python`, `ffmpeg`, `ffprobe`, `demucs`) — dependem do PATH do usuário. No desktop isso precisa ser trocado por caminhos absolutos dos binários embarcados.

---

## 4. Modelo de dados

```text
User 1──N Project N──N Tag (project_tags)
                │
                ├──N Category (categorias de vozes)
                │        └──N Voice (N:N com Category)
                ├──N Voice (vozes adotadas/clonadas pelo usuário)
                │
                └──N Chapter ──1N Track ──1N TrackClip ──1N TrackClipHistory
                       │            │           │
                       │            └─ N:1 Voice│(clip pode ter voz própria)
                       ├──N ChapterSplit (status da separação por clip)
                       ├──N ChapterExport (mixdown)
                       └── TrackExport (export por trilha)
Emotion (dicionário de emoções pt/en usado no editor)
```

### Tabelas principais (colunas de negócio)

| Modelo | Campos-chave | Observações |
|---|---|---|
| `Project` | `user_id`, `name`, `description`, `cover_path` | `cover_url` é appended attribute |
| `Chapter` | `project_id`, `name`, `original_video_path`, `original_audio_path`, `duration_seconds`, `position` | `position` para ordenação manual |
| `Track` | `chapter_id`, `type` (audio/video), `name`, `is_muted`, `volume`, `voice_id`, `avatar`, `position` | `voice`/`avatar` dão identidade visual de "personagem" |
| `TrackClip` | `track_id`, `start_time`, `end_time`, `content` (texto da fala), `media_path`, `media_offset`, `voice_id`, `is_generated` | **Modelo Vegas**: `start/end` = posição na timeline; `media_offset` = ponto de entrada dentro da mídia |
| `TrackClipHistory` | versões anteriores de áudio gerado por clip | alimenta o `ClipHistoryModal` (voltar para geração anterior) |
| `Voice` | `user_id`, `name`, `fish_audio_voice_id`, `reference_audio_path`, `example_text`, `avatar` | espelha vozes do Fish Audio no banco local |
| `ChapterSplit` | `chapter_id`, `clip_id`, `user_id`, `mode` (vocal/instrumental/both), `status`, `error`, `completed_at` | fila do `SplitClipStems` |
| `TrackExport` / `ChapterExport` | `status`, `file_path`, `error`, `completed_at` | fila de exportações |
| `Emotion` | `emotion_br`, `emotion_en` | vocabulário usado no `EmotionTextarea` do editor |
| `Tag`, `ProjectTag`, `Category` | metadados de organização | — |

Migrations em `database/migrations/` (ordem cronológica 2026_08_*). Fila/sessions/cache usam as tabelas padrão do Laravel (`jobs`, `sessions`, `cache_*`).

### Layout de arquivos em `storage/app/public/`

```text
projects/{project_id}/chapters/{chapter_id}/
├── ...vídeo/áudio originais do capítulo
├── stems/        → saída do SplitAudioStems (nível capítulo)
├── audio/        → stems gerados por clip (SplitClipStems)
└── exports/      → FLACs de exportação e mixdown
storage/app/tmp/  → workdirs temporários (split-*, export-*, mixdown-*)
```

---

## 5. Backend — superfície HTTP

Todas as rotas de negócio exigem autenticação (`auth` middleware; registro/login padrão do Breeze). Rotas completas em `routes/web.php`. Resumo funcional:

### Projetos e capítulos (`ProjectController`, `ChapterController`)

| Rota | Ação |
|---|---|
| `GET/POST` `/projects`, `GET/PATCH/DELETE` `/projects/{project}` | CRUD de projetos (+ capas) |
| `POST` `/projects/{project}/chapters` | cria capítulo |
| `POST .../chapters/{chapter}/video` (`destroy` p/ remover) | **upload do vídeo/áudio original** |
| `POST .../chapters/reorder`, `PATCH/DELETE .../chapters/{chapter}` | ordenação/edição/exclusão |
| `GET .../chapters/{chapter}/editor` | renderiza o editor (Inertia `Editor`) |
| `POST .../chapters/{chapter}/mixdown` + `/status` + `/download` | mixdown completo do capítulo (assíncrono) |

No upload, a duração é obtida por **ffprobe no servidor** (`probeDuration()`), com fallback para o valor informado pelo front; trilhas "originais" são criadas automaticamente (`ensureOriginalTracks()`).

### Trilhas e clipes (`TrackController` — o controller central, ~870 linhas)

| Grupo | Rotas |
|---|---|
| Trilhas | `store`, `update`, `destroy`, `reorder`, `autosave`, `syncClips` |
| Clipes | `storeClip`, `updateClip`, `destroyClip`, `moveClip`, `moveClipToTrack`, `splitClip` |
| TTS | `clips/{clip}/generate-audio`, `regenerate-audio`, `history` + `history/{history}/use` |
| Importação | `import-subtitle` (SRT/ASS → clipes), `import-audio` |
| Exportação | `export-srt`, `export-audio` + `status` + `download` |
| Separação | `chapters/{chapter}/split-stems`, `clips/{clip}/split-stems` + `status` |

### Vozes e emoções (`VoiceController`, `EmotionController`)

| Rota | Ação |
|---|---|
| `GET /voices/search`, `GET /voices/mine` | busca no catálogo Fish Audio / vozes do usuário |
| `POST /voices/adopt` | "adota" uma voz do Fish Audio no banco local |
| `POST /voices/clone` | cria voz clonada (multipart com até 20 áudios) |
| `POST /voices/design` | **voice design** por prompt de texto |
| `GET /voices/sample/{voice}` + `download` | áudio de exemplo da voz |
| `GET/POST/DELETE /emotions` | dicionário de emoções do usuário |

### Services

**`FishAudioApi`** (`app/Services/FishAudioApi.php`) — cliente HTTP cURL puro do Fish Audio:

- `request()` JSON (GET/PATCH/DELETE), `requestMultipart()` (upload de vozes com boundary manual), header `model: S2.1-Pro` (configurável).
- SSL configurável (`FISH_CA_BUNDLE`, `FISH_VERIFY_SSL`) — importante no Windows sem `cacert.pem`.
- Métodos: `voiceDesign()`, `listModels()`, `getModel()`, `updateModel()`, `deleteModel()`, `createModel()`.

**`FishAudioTts`** (estende `FishAudioApi`) — `tts($text, $referenceId, $style)`:

- Payload: `temperature`, `top_p`, `chunk_length=300`, `normalize`, `format=mp3` 128 kbps, `prosody`, `repetition_penalty`.
- Presets de estilo (`STYLES`): `normal`, `calmo`, `feliz`, `dramatico`, `zangado` — cada um ajusta temperature/top_p/normalize/repetition_penalty.

**`SubtitleParser`** — parser estático de `.srt` e `.ass/.ssa`:

- SRT: blocos `[start, end, texto]`, tolerante a índice ausente e vírgula/ponto nos milissegundos.
- ASS/SSA: lê `Format:`/`Dialogue:`, remove overrides `{\...}`, tags residuais (`\b1` etc.), comandos de *drawing*, converte `\N` em quebra; respeita `Marked` (SSA).

### Jobs (fila)

| Job | Trigger | O que faz | Timeout |
|---|---|---|---|
| `SplitClipStems` | "separar stems" de um clip | copia a mídia p/ workdir, roda `python audio-split.py --effects true` (Demucs), move `_Vocal`/`_Background` p/ `audio/`, cria trilhas novas espelhando o clip | 3600 s |
| `SplitAudioStems` | separação nível capítulo | `demucs --two-stems=vocals` no vídeo original; cria trilhas Vocal/Background. **Placeholder parcial** (comando fixo, sem broadcast de status) | 1800 s |
| `ExportTrackAudio` | exportar uma trilha | gera silêncio-base + `adelay`/`amix` encadeados por clip → FLAC | 1800 s |
| `MixdownChapterAudio` | mixdown do capítulo | **uma única passada FFmpeg**: deduplica mídias (`asplit`), `aformat` + `atrim(media_offset)` + `adelay` + `volume` por clip, `amix` final, corta na duração total | 1800 s |

Todos gravam `status/error/file_path/completed_at` no modelo correspondente — o frontend faz polling.

---

## 6. Pipeline Python (`resources/python/audio-split.py`)

CLI autônoma (também usável manualmente). Modos:

| Modo | Comando | Motor | Saída |
|---|---|---|---|
| **2-stem padrão** | `python audio-split.py` | 1 modelo MDX vocal via `audio-separator` (ONNX) | `{nome}_Vocal.wav`, `{nome}_Background.wav` em `./extraction/` |
| **Ensemble** | `--ensemble true` | 2 modelos MDX (vocal + instrumental) + **max/min spectrogram** (STFT/ISTFT scipy) | vocal combinado por máximo, instrumental por mínimo |
| **Effects/Demucs** | `--effects true` | Demucs oficial `htdemucs` com `-d cuda` (4 stems) | Vocal, Background (drums+bass), Effects (other) |
| **Split por locutores** | `--split true [--language auto]` | WhisperX (`medium`, int8/fp16) + alinhamento + **pyannote diarization** (HF token) | pasta `extraction/{nome}/Locutor N/segmento_####.wav` |

Detalhes de implementação relevantes:

- Processa **toda mídia presente no cwd** (vídeo ou áudio); por isso o `SplitClipStems` cria um workdir temporário com `input.{ext}`.
- Seleção de faixa de áudio por idioma via `ffprobe` (tags `language`, com variantes pt/por/pt-br etc.).
- ONNX roda com **`DmlExecutionProvider` (DirectML)** — GPU AMD/Intel/NVIDIA no Windows sem CUDA; Demucs roda com **CUDA forçado** (`-d cuda`) — exige GPU NVIDIA + torch CUDA.
- Truque Windows: DLLs CUDA do PyTorch são adicionadas ao `os.add_dll_directory`/PATH para o onnxruntime encontrá-las.
- `safe_wav_write()` faz retry de 5×2 s para arquivos travados (AV/players).

### Matriz de hardware

| Recurso | CPU only | DirectML (qualquer GPU Win) | NVIDIA CUDA |
|---|---|---|---|
| MDX 2-stem / ensemble | ✔ (lento) | ✔ | ✔ |
| Demucs (`--effects`) | ✖ (script força cuda) | ✖ | ✔ |
| WhisperX | ✔ (int8) | ✖ | ✔ (fp16) |

> Para empacotamento desktop o script precisa de um flag `--device` (auto/cpu/cuda/dml) e o token HF movido para variável de ambiente — hoje está **hardcoded** (ver §10).

---

## 7. Frontend

### Páginas (Inertia)

| Página | Função |
|---|---|
| `Projects/Index.tsx`, `Projects/Show.tsx` | biblioteca de projetos, capas, tags, criação de capítulos |
| **`Pages/Editor.tsx`** (~1.8k linhas) | editor multitrilha completo |
| `Voices/Index.tsx` | catálogo de vozes (busca Fish Audio, clone, design) |
| `Emotions/Index.tsx` | CRUD do dicionário de emoções |
| `Dashboard`, `Profile/*`, `Auth/*` | scaffold Breeze |

### Componentes do editor (`Components/Editor/`)

| Componente | Responsabilidade |
|---|---|
| `Timeline.tsx` (~1.1k linhas) | trilhas + clipes, zoom/scroll, seleção, drag&drop (dnd-kit), waveforms |
| `TrackHeader.tsx` | nome, mute, volume, voz/avatar da trilha |
| `GenerateAudioModal.tsx` | geração TTS: escolhe locutor/voz, texto (`EmotionTextarea`) e **estilo** (normal/calmo/feliz/dramático/zangado) |
| `ChooseVoiceModal.tsx`, `CreateVoiceModal.tsx`, `CloneVoiceModal.tsx`, `EditVoiceModal.tsx` | fluxos de voz |
| `ClipHistoryModal.tsx` | histórico de gerações do clip |
| `ContextMenu.tsx` | ações do clip (mover, dividir, deletar, separar stems, exportar...) |
| `waveform.ts` | decodificação/desenho de waveform |

Autosave: mudanças estruturais disparam `tracks.autosave` / `tracks.syncClips`; operações longas (TTS, split, export) atualizam por **polling** de status.

---

## 8. Fluxos ponta a ponta

### 8.1 Dublar um capítulo (fluxo feliz)

```text
Criar projeto → criar capítulo → upload vídeo
  → ChapterController@uploadVideo (ffprobe pega duração, cria trilhas originais)
→ importar .srt/.ass na trilha de legenda
  → TrackController@importSubtitle → SubtitleParser → cria TrackClips
→ escolher voz por trilha/clip (Fish Audio: search/adopt/clone/design)
→ gerar áudio por clip (generateAudio)
  → FishAudioTts::tts() (síncrono, mp3 128k) → media_path + is_generated
  → regenerações ficam em TrackClipHistory
→ (opcional) separar stems do vídeo: clips.splitStems → SplitClipStems
  → python audio-split.py --effects true → Demucs → novas trilhas Vocal/Background
→ mixdown do capítulo (chapters.mixdown) → MixdownChapterAudio → FLAC
→ polling status → download
```

### 8.2 Separação por clip (estado)

`ChapterSplit.status`: `pending` (job na fila) → `ready` (trilhas criadas) / `failed` (campo `error` preenchido). O job limpa o workdir temporário no `finally`.

### 8.3 Exportações

`TrackExport`/`ChapterExport` seguem o mesmo padrão `pending → ready/failed`; arquivo final em `storage/app/public/projects/.../exports/*.flac`, download via rota autenticada.

---

## 9. Configuração e setup de desenvolvimento

### Pré-requisitos

- PHP ≥ 8.3 com extensões: `curl` (obrigatório — o cliente Fish Audio usa cURL direto), `pdo_pgsql` (dev; `pdo_sqlite` para testes), `openssl`, `mbstring`, `fileinfo`, `dom`, `xml`, `zip`, `gd`.
- Composer 2, Node 20+ / npm.
- **`ffmpeg` e `ffprobe` no PATH** (Windows: colocar antes de testar upload/mixdown).
- **cacert.pem** configurado no `php.ini` (`curl.cainfo`) OU `FISH_CA_BUNDLE` apontando para o arquivo — sem isso as chamadas ao Fish Audio falham com erro SSL.
- Python 3.10–3.12 com: `numpy pandas scipy torch audio-separator onnxruntime demucs whisperx` (CUDA ou CPU conforme §6). Para diarização, token do Hugging Face com acesso ao modelo pyannote.

### Variáveis de ambiente (`.env`)

```dotenv
FISH_API_KEY=sk-fish-...          # obrigatória (TTS/vozes)
FISH_BASE_URL_API="https://api.fish.audio"
FISH_MODEL="S2.1-Pro"
FISH_VERIFY_SSL=true
FISH_CA_BUNDLE="C:/wamp/cacert.pem"   # Windows, opcional
# Banco (pgsql no dev) / fila/sessão/cache no database driver
FISHDUB_PYTHON=python
FISHDUB_HF_TOKEN=  # só para diarização
```

### Passos

```bash
composer install          # ou composer run setup (inclui migrate+build)
npm install && npm run dev # front (hot reload)
php artisan queue:work     # OBRIGATÓRIO: split/export/mixdown rodam na fila
# atalho: composer run dev → php artisan dev (sobe servidor + Vite etc. via concurrently)
```

### Testes

```bash
composer run test   # php artisan test (PHPUnit)
```

Cobertura atual concentra-se no scaffold (tests/Feature, tests/Unit). Não há testes automatizados para o pipeline Python nem para os jobs de FFmpeg — pontos a evoluir.

---

## 10. Segurança — pendências conhecidas

| # | Problema | Onde | Risco | Recomendação |
|---|---|---|---|---|
| 1 | **Token Hugging Face hardcoded** | `resources/python/audio-split.py:42` (`HF_TOKEN = "hf_..."`) | Token público no código; qualquer pessoa com acesso ao repositório usa sua cota/pyannote | Mover para variável de ambiente (ex.: `FISHDUB_HF_TOKEN`), ler via `os.environ` no script e passar pelo job; **revogar e gerar novo token** |
| 2 | Chave Fish Audio em `.env` real | `.env` | Baixo **se** o `.env` nunca for versionado — confirmar `.gitignore` antes de criar o repo | Mantém `.env.example` sem valores reais |
| 3 | Certificados de dev no raiz | `dev-certs-server.crt/.key` | Vazamento da chave privada se versionada | Remover do repositório; adicionar ao `.gitignore` |
| 4 | Execução de binários via PATH (`python`, `ffmpeg`, `demucs`) | Jobs + audio-split.py | Em desktop, hijack de PATH pode executar binário malicioso | Resolver caminhos absolutos dos binários embarcados (ver análise desktop) |
| 5 | Uploads sem verificação de tipo/MIME profunda | Controllers | Risco clássico de upload | Validar MIME real (finfo) + limites de tamanho |

---

## 11. Dívidas técnicas e melhorias sugeridas

1. **`SplitAudioStems` está parcialmente placeholder** (comando `demucs` fixo, sem modelo de status como `ChapterSplit`, sem feedback ao front) — unificar com a abordagem do `SplitClipStems`.
2. **Sem broadcast/websockets**: todo o feedback é polling. Reverb/Pusher deixariam o editor mais fluido (opcional).
3. **TTS síncrono** trava a requisição por até 120 s em textos longos; mover geração para fila `pending→ready` seguiria o padrão do resto do app.
4. **Sem lock/concorrência** na edição simultânea de clipes (autosave pode sobrescrever).
5. **Tailwind 3 + 4 coexistindo** (ver §2.2).
6. **Sem CI** (sem GitHub Actions): sugerir pipeline `pint + phpunit + npm build`.
7. **Sem lockfile Python** (requirements.txt/environment.yml ausentes) — documentado em §2.4 por inspeção do código; formalizar pinos exatos de versão (essencial para reprodutibilidade e para o empacotamento desktop).
8. `MixdownChapterAudio` monta `filter_complex` dinâmico — para capítulos com centenas de clipes, considerar particionar o gráfico (limite prático de filtros do ffmpeg).

---

## 12. Referências rápidas

- Rotas: `routes/web.php`, `routes/auth.php` · Comandos: `php artisan route:list`
- Clientes Fish Audio: `app/Services/FishAudioApi.php`, `FishAudioTts.php`
- Orquestração de mídia: `app/Http/Controllers/TrackController.php`, `ChapterController.php`
- Assíncrono: `app/Jobs/*.php` (fila `database` → `php artisan queue:work`)
- IA local: `resources/python/audio-split.py` + `resources/python/models/*.onnx`
- Front: `resources/js/Pages/Editor.tsx`, `resources/js/Components/Editor/*`
