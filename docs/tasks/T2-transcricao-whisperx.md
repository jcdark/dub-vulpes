# Task T2 — Transcrição de áudio para texto (WhisperX)

> **Depende de:** T1 (venv + perfil de GPU) · **Item do pedido:** #1 · **Fase do roteiro:** F1 (§3)

## Objetivo

Fecha o ciclo da dublagem sem SRT externo: com o áudio original do capítulo já no
sistema, um clique gera a transcrição com timestamps (WhisperX) e cria os clips
de legenda na timeline. Fluxo completo: capítulo com vídeo/áudio → "Transcrever"
→ job → preview → "Criar clips" → gerar vozes → mixdown, sem sair do app.

## Contexto do projeto (estado atual)

- `resources/python/audio-split.py` **já importa whisperx** (lazy, dentro de
  `split_by_speakers()`, linhas ~241–274): `whisperx.load_model('medium', device,
  compute_type=...)`, `model.transcribe(audio, batch_size=..., language=...)`,
  `load_align_model` para alinhamento por palavra, `DiarizationPipeline` com
  `FISHDUB_HF_TOKEN` (T0A). O modo `--split` usa isso só para fatiar por locutor.
- **Não existe** modo `--transcribe` nem saída JSON/SRT — o script só escreve
  wavs em `extraction/`.
- Padrão de job assíncrono a copiar: `app/Jobs/SplitClipStems.php`
  (timeout 3600, workdir `storage/app/tmp/...`, `Process` com
  `config('fishdub.python')` + env `FISHDUB_HF_TOKEN`/`FISHDUB_ENV_PROFILE` após
  T0A/T1, status machine no model, `failed()`, cleanup no `finally`).
- Tabelas de status existentes como modelo:
  `chapter_splits` / `track_exports` / `chapter_exports`
  (`status` default `processing` `processing|ready|failed`, `error`,
  `file_path`, `completed_at`).
- **Criação de clips a partir de legendas** (modelo a reusar):
  `TrackController@importSubtitle` (linhas ~278–319) — valida arquivo, chama
  `SubtitleParser::parse()`, **apaga os clips da faixa** e cria 1 clip por bloco
  com `start_time`/`end_time`/`content`. `SubtitleParser::parseSrt()` (linhas
  ~28–58) retorna `[{start: float, end: float, text: string}]`.
- `Chapter` tem `original_audio_path` (FLAC extraído do vídeo no upload —
  `ChapterController@uploadVideo` ~136–174) e `duration_seconds`.
- Rotas/polling de referência: `chapters.mixdown/status` (`routes/web.php`
  ~108–109) e `clips.splitStems.status` (~104–105); frontend:
  `Editor.tsx → splitClipStems` (~1180–1233, `setInterval` 3000 ms, `router.reload()` no ready).
- Faixa de legenda: `tracks.type === 'subtitle'`; clips com `content`.

## Escopo

### 1. Python — modo `--transcribe` no `audio-split.py`

Novo grupo de argumentos (argparse ~333–360): `--transcribe` (caminho do arquivo
de entrada — quando presente, executa SÓ a transcrição e ignora o fluxo de
stems), `--model` (`small|medium|large-v3`, default `medium`),
`--language` (BCP-47 curto, default `pt` — reutilizar a flag existente),
`--device` (da T0A; `auto` respeita o `device_hint.whisperx` do env-profile),
`--out` (caminho do JSON de saída).

Comportamento:
1. `audio = whisperx.load_audio(input)` (16 kHz mono).
2. `model = whisperx.load_model(args.model, device, compute_type=...)`
   (`float16` em cuda, `int8` em cpu — como no modo `--split`).
3. `result = model.transcribe(audio, batch_size=16, language=args.language)`.
4. Alinhamento: `model_a, metadata = whisperx.load_align_model(args.language, device)`
   → `whisperx.align(...)` (try/catch: idioma sem modelo de alinhamento → segue
   sem `words`, com warning no stderr).
5. Escrita:
   - JSON (`--out`): `{language, model, device, duration, segments: [{start,
     end, text, words: [{start, end, word}]}]}` (times em segundos, 3 casas).
   - SRT (ao lado do `--out`, mesmo basename `.srt`): blocos numerados no formato
     que o `SubtitleParser::parseSrt` já lê (`HH:MM:SS,mmm --> HH:MM:SS,mmm`).
6. Progresso no stdout em linhas simples (`[whisperx] modelo carregado`,
   `[whisperx] transcrevendo...`, `[whisperx] alinhando...`,
   `[whisperx] N segmentos`) — o PHP não precisa parsear, é para log do job.
7. Download do modelo Whisper: cache em `config('fishdub.models_dir')` passado
   via env `FISHDUB_MODELS_DIR` (default do HF cache se vazio). GPU indisponível
   → segue CPU (aviso) — nunca falhar por falta de CUDA.

### 2. Migration `chapter_transcriptions`

`chapter_id` FK cascade, `user_id` FK cascade, `status` default `'processing'`,
`error` text nullable, `language` string default `pt`, `model` string,
`device` string nullable, `json_path` string nullable, `srt_path` string
nullable, `segments_count` unsigned int nullable, `duration_seconds` decimal
nullable, `completed_at` timestamp nullable. Model
`App\Models\ChapterTranscription` (fillable + cast `completed_at`).

### 3. Job `TranscribeChapterAudio`

Template `SplitClipStems`:
- Constructor com `public ChapterTranscription $transcription` (promoted),
  `public int $timeout = 3600`.
- `handle()`: workdir `storage/app/tmp/transcribe-{id}-{uniqid()}`; copia o
  `original_audio_path` do capítulo (disco `public`) para `input.flac`;
  `Process([config('fishdub.python'), script.'\audio-split.py', '--transcribe',
  'input.flac', '--model', $model, '--language', $lang, '--device', 'auto',
  '--out', 'transcription.json'], $workdir, env + FISHDUB_HF_TOKEN +
  FISHDUB_ENV_PROFILE + FISHDUB_MODELS_DIR)` com `setTimeout`;
- Sucesso: valida o JSON (segmentos ≥ 1), grava os dois arquivos em
  `projects/{pid}/chapters/{cid}/transcriptions/transcription-{id}.json|.srt`
  (disco `public`), atualiza `status='ready'`, `segments_count`,
  `duration_seconds`, `paths`, `completed_at`.
- Exceção: `status='failed'` + `error` (msg do processo truncada em ~2000 chars);
  `finally`: cleanup do workdir; `failed()` espelha o padrão existente.

### 4. Rotas + controller

Rotas em `routes/web.php` (grupo auth, antes do resource de chapters, padrão
existente — nomes `chapters.*`):
- `POST /projects/{project}/chapters/{chapter}/transcribe` →
  `chapters.transcribe` — valida `model` in [small, medium, large-v3],
  `language` default `pt`; cria `ChapterTranscription` (`processing`),
  despacha o job, retorna redirect/back com o id (Inertia).
- `GET .../transcriptions/{transcription}/status` → `chapters.transcription.status`
  — payload `{id, status, error, segments_count, duration_seconds}`
  (polices: transcription pertence ao chapter/project do usuário).
- `GET .../transcriptions/{transcription}/srt` → `chapters.transcription.srt`
  — download streamed do `srt_path`.
- `POST .../transcriptions/{transcription}/apply` →
  `chapters.transcription.apply` — payload `{track_id?, mode: replace|append}`;
  lê `json_path` (não o SRT — segmentos já alinhados); faixa alvo: `track_id`
  informado (type subtitle, do capítulo) **ou cria** "Legenda (transcrição)"
  se nenhuma existir; `replace` = apagar clips da faixa (igual
  `importSubtitle`), `append` = adicionar ao final dos existentes; cria clips
  `start_time/end_time/content` idêntico ao parser; retorna
  `{created: n}` + redirect para o editor.

### 5. Frontend

- `resources/js/Components/Editor/TranscribeModal.tsx` (novo): select de modelo
  com dicas (`small ~500 MB · mais rápido`, `medium ~1,5 GB · recomendado`,
  `large-v3 ~3 GB · melhor precisão`), idioma (default `pt`), aviso de tempo em
  CPU (lê o perfil: prop nova `envProfile` no Editor vinda do
  `ChapterController@show` via cache `fishdub.env_profile`), botão iniciar.
- `Editor.tsx`: botão **"Transcrever áudio"** no painel do capítulo (ao lado de
  "Separar stems"/"Mixdown"); estado + polling `chapters.transcription.status`
  3000 ms com overlay/spinner e mensagem "Transcrevendo áudio, aguarde..."
  (progresso indeterminado + elapsed); no `ready`: preview inline
  (`{segments_count} segmentos · {duration}`) com botões **"Criar clips"**
  (modal: faixa alvo + modo substituir/acrescentar → `apply` → `router.reload()`)
  e **"Baixar SRT"**; no `failed`: alerta com `error`.
- Usar `lucide-react` (ícone `FileAudio`/`Captions`) e Tailwind no tema atual.

### 6. Testes

- Feature: criar project/chapter/track; fake do job (`Queue::fake()`) valida
  rota cria transcription `processing` e despacha `TranscribeChapterAudio`;
  rota status com transcription `ready` fixture; `apply` cria N clips com tempos
  corretos nos modos replace/append; policy (usuário dono).
- Unit do SRT gerado: rodar o `parseSrt` do PHP sobre um SRT fixture do formato
  novo → roundtrip start/end/text idêntico ao JSON fixture.

## Fora de escopo

Diarização/split por locutor na transcrição (o modo `--split` já existe; futuro:
`--diarize` opcional) · transcrição de arquivos fora do capítulo · edição inline
dos segmentos antes do apply (v2) · rodar em máquina sem o env da T1.

## Critérios de aceite

- [ ] Capítulo com vídeo/áudio → "Transcrever áudio" → job na fila → status
      `ready` com contagem de segmentos; SRT baixável e compatível com
      `SubtitleParser::parseSrt`.
- [ ] "Criar clips" (replace) cria os clips de legenda com `content` e tempos
      corretos na faixa escolhida/criada; `append` soma aos existentes.
- [ ] Sem NVIDIA: transcreve em CPU com aviso de tempo no modal (não falha).
- [ ] Áudio de 1–2 min transcreve sem estourar timeout; falha do python vira
      `status=failed` com mensagem, sem deixar workdir para trás.
- [ ] `php artisan test` + `vendor/bin/pint` verdes.

## Verificação

```bash
php artisan queue:work &
# no editor: capítulo com vídeo → "Transcrever áudio" (medium/pt) → aguardar ready
php artisan tinker --execute="App\Models\ChapterTranscription::latest()->first()->only(['status','segments_count','device']);"
# "Criar clips" → conferir clips na faixa de legenda
# download do SRT → importar manualmente em outro projeto (roundtrip)
php artisan test --filter=Transcription && vendor/bin/pint
```
