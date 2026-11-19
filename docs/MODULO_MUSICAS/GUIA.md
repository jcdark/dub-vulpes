# GUIA — Guia técnico do módulo de dublagem de músicas

> Referência de implementação para as etapas de [PLANO.md](PLANO.md).
> Caminhos e comandos validados em 18/11/2026 na máquina do dono.

## 1. Arquitetura do módulo (visão geral)

```
┌──────────────────────────── Dub Vulpes (Laravel + Inertia/React) ───────────────────────────┐
│  Pages/Songs/Show.tsx (estúdio)                                                             │
│   ├─ Áudio (upload + extração vocal + áudio ativo)                                          │
│   ├─ Grade de letra (Romaji | pt-BR + tags de seção)                                        │
│   ├─ Configurações (style, seed, knobs YuE2, usar partitura)                                │
│   └─ COLUNA DIREITA: resultados (1 áudio por geração: player/renomear/excluir/favoritar)    │
│                                                                                             │
│  Rotas → SongController / SongGenerationController                                          │
│  Jobs (fila database): ExtractSongVocals · GenerateSongAudio · GenerateSongScore            │
│    ├─ Demucs (resources/python/audio-split.py, pick_device da policy)                       │
│    ├─ YuE2Provider (HTTP → ComfyUI headless :8189, placa da policy c/ fallback)             │
│    └─ SingSongWithSystemVoice (STS existente sobre o stem vocal + mix, S7)                  │
└─────────────────────────────────────────────────────────────────────────────────────────────┘
              │                                        │
              ▼ (Process Symfony)                      ▼ (HTTP localhost)
   audio-split.py --separate-vocals        ComfyUI (D:\Comfy-Desktop\ComfyUI-Installs\…)
   (venv .venv-fishdub, Demucs)            nodes YuE2 nativos + SheetSage2 + modelos
```

## 2. Caminhos fixos

| Papel | Caminho |
|---|---|
| Instalação do ComfyUI (repo + venv próprio) | `D:\Comfy-Desktop\ComfyUI-Installs\ComfyUI\ComfyUI\` |
| Venv do ComfyUI (Python 3.13) | `D:\Comfy-Desktop\ComfyUI-Installs\ComfyUI\ComfyUI\.venv\Scripts\python.exe` |
| YAML de modelos do cover | `D:\Comfy-Desktop\ComfyUI-Cache\extra_model_paths_cover.yaml` (base: `D:\Comfy-Desktop\ComfyUI-Shared\models`) |
| Checkpoint YuE2 | `D:\Comfy-Desktop\ComfyUI-Shared\models\checkpoints\yue2_3b_int8_convrot.safetensors` (3,96 GB) |
| Audio encoder SheetSage2 | `D:\Comfy-Desktop\ComfyUI-Shared\models\audio_encoders\sheetsage2_bf16.safetensors` (1,39 GB) |
| Pasta input do ComfyUI | `D:\Comfy-Desktop\ComfyUI-Shared\input\` |
| Pasta output do ComfyUI | `D:\Comfy-Desktop\ComfyUI-Shared\output\` |
| Log do servidor 8189 | `D:\Comfy-Desktop\ComfyUI-Cache\servidor_8189.log` |
| Estado do servidor (porta + device + nome da placa em uso) | `storage/app/local-engines/comfyui-server.json` (padrão `drama3-server.json` — gravado pelo `fish:comfyui`) |
| **Workflow de referência (10 nodes)** | `D:\Comfy-Desktop\ComfyUI-Cache\cover_yue2_vocal_a_api.json` (+ `…_b_api.json`) |
| Script de montagem de workflow (referência) | `D:\Comfy-Desktop\ComfyUI-Cache\scripts\monta_cover_workflow.py` |
| Script de submit+poll (referência) | `D:\Comfy-Desktop\ComfyUI-Cache\scripts\gera_cover_yue2.py` |
| Nodes YuE2 (código fonte) | `D:\Comfy-Desktop\ComfyUI-Installs\ComfyUI\ComfyUI\comfy_extras\nodes_yue2.py` |
| Blueprint oficial (UI) | `…\ComfyUI\blueprints\Music Cover (YuE2).json` (+ `Text to Music (YuE2).json`) |
| Template oficial do workflow | `…\.venv\Lib\site-packages\comfyui_workflow_templates_json\templates\audio_yue2_music_cover.json` (+ `audio_yue2_text2music.json`) |
| Python do fishDub (venv dedicada) | `C:\wamp64\www\fishDub\.venv-fishdub\Scripts\python.exe` (`FISHDUB_PYTHON`) |
| Script de áudio do fishDub | `C:\wamp64\www\fishDub\resources\python\audio-split.py` |
| FFmpeg/ffprobe | `C:/ffmpeg/ffmpeg.exe` · `C:/ffmpeg/ffprobe.exe` (`config('fishdub.ffmpeg')`) |

Porta do ComfyUI do módulo: **8189** (mesma do skill `/cover` — se o servidor
já estiver no ar de uma rodada do skill, REUSAR, não subir de novo). **A
placa é resolvida pela policy** (`gpu-policy.json`, casada por nome — REGRAS
§5): o `fish:comfyui` calcula o `--cuda-device` na ordem do torch e grava o
device usado no estado `comfyui-server.json`; quando a principal está cheia,
o supervisor re-sobe com o device de apoio (GUIA §16).

## 3. ComfyUI — ciclo de vida

Boot (comando do skill `/cover`; no `fish:comfyui` o `--cuda-device` vem da
policy, não é fixo):

```bash
cd /d/Comfy-Desktop/ComfyUI-Installs/ComfyUI/ComfyUI
# <DEVICE> = índice torch da placa primária da policy (gpu_policy.py);
# em fallback, o supervisor re-sobe com o índice da placa de apoio
nohup .venv/Scripts/python.exe main.py --user-directory "D:\Comfy-Desktop\ComfyUI-Installs\ComfyUI\user\default" --extra-model-paths-config "D:\Comfy-Desktop\ComfyUI-Cache\extra_model_paths_cover.yaml" --input-directory "D:\Comfy-Desktop\ComfyUI-Shared\input" --output-directory "D:\Comfy-Desktop\ComfyUI-Shared\output" --cuda-device <DEVICE> --port 8189 > "D:\Comfy-Desktop\ComfyUI-Cache\servidor_8189.log" 2>&1 &
```

- Health check: `curl -s http://127.0.0.1:8189/system_stats` responde com
  `comfyui_version`. Boot ~35 s.
- **NÃO usar pipe com `head`** no log/boot (sufoca e mata o processo).
- Se já responder no health check, **usar o que está no ar** (o skill `/cover`
  deixa levantado entre rodadas; supervisor do app só sobe quando fora do ar
  e com debounce — padrão `LocalServerSupervisor`).
- Desligar apenas quando o trabalho acabou e passou >30 min sem interação, ou
  a pedido do dono (mesma regra do skill).

## 4. API HTTP do ComfyUI (contrato usado pelo módulo)

| Operação | Chamada | Nota |
|---|---|---|
| Health | `GET /system_stats` | `comfyui_version` no corpo; **`devices[].vram_free/vram_total` = VRAM livre da placa em uso — é a checagem pré-geração do fallback (REGRAS §5, GUIA §16)** |
| Submeter workflow | `POST /prompt` com `{"prompt": <workflow>, "client_id": "<uuid>"}` | devolve `prompt_id`; **HTTP 400 = campos avançados faltando no node** (ler o corpo!) |
| Poll resultado | `GET /history/{prompt_id}` | poll ~3 s; pronto quando `status.completed == true`; outputs em `outputs[nid][audios]` com `filename/subfolder/type` |
| Entrada de áudio | copiar o wav para o **input dir** (mesma máquina) e referenciar pelo nome no node `LoadAudio` | alternativa: `POST /upload/image` multipart (o ComfyUI usa esse endpoint para áudio também); a cópia direta é o que o skill faz — recomenda-se manter |
| Saída | arquivo em `output\<subfolder>\<filename>` (numeração automática `_00002`, `_00003`… nunca sobrescreve) | o job copia para o storage da canção |

O workflow submetido é o **formato API** (o JSON de referência já é nesse
formato). O `client_id` pode ser um uuid fixo por geração.

## 5. Workflow YuE2 — os 10 nodes (`cover_yue2_vocal_a_api.json`)

| nid | class_type | Entradas-chave | Papel |
|---|---|---|---|
| 1 | `CheckpointLoaderSimple` | `ckpt_name: yue2_3b_int8_convrot.safetensors` | checkpoint único (text encoder + DiT + VAE) |
| 2 | `AudioEncoderLoader` | `audio_encoder_name: sheetsage2_bf16.safetensors` | extrator de melodia |
| 3 | `LoadAudio` | `audio: <slug>.wav` (no input dir) | áudio de referência (original/vocal) |
| 4 | `SheetSage2AudioToABC` | encoder (2), audio (3), `mode: melody` | **partitura ABC extraída do áudio** |
| 5 | `YuE2GenerateMusic` | `clip: ["1",1]`, `style`, `lyrics`, `abc: ["4",0]`, `seed`, `mode: melody`, `max_duration`, `temperature`, `top_p`, `top_k`, `repetition_penalty` | condicionamento completo |
| 6 | `ConditioningZeroOut` | conditioning (5) | negative (CFG 1.0) |
| 7 | `EmptyYuE2LatentAudio` | `seconds: ["5",1]`, batch 1 | latent com duração calculada |
| 8 | `KSampler` | model(1), positive(5), negative(6), latent(7), `seed` (igual ao 5), `steps: 32`, `cfg: 1.0`, `dpm_2`, `sgm_uniform`, `denoise: 1.0` | amostragem |
| 9 | `VAEDecodeAudio` | samples(8), vae(`["1",2]`) | waveform |
| 10 | `SaveAudioMP3` | audio(9), `filename_prefix: "<slug>/yue2_vocal_a"`, `quality: 320k` | mp3 de saída |

### Parâmetros do node `YuE2GenerateMusic`

| Campo | Default vencedor (fixado pelo dono) | Range/notas |
|---|---|---|
| `mode` | `melody` (só melodia — recomendado para covers) | `full` = melodia + acordes |
| `seed` | 20261121 (base; consecutivas para N versões) | 0–2^64-1; **repetir em node 5 E node 8** |
| `temperature` | 0.7 | default upstream 1.0; **obrigatório** |
| `top_p` | 0.85 | default upstream 0.95; **obrigatório** |
| `top_k` | 50 | default upstream 100; **obrigatório** |
| `repetition_penalty` | 1.2 | **obrigatório** |
| `max_duration` | duração do áudio ativo **+ 2 s** | default 360; máx 900; reduzido automaticamente para prompts longos |
| `cfg_scale` | 1.0 (no KSampler do workflow) | 1.0 desativa CFG |
| `abc` | saída do node 4, OU string de partitura editada, OU vazio (modo "off") | é aqui que entra a partitura da S4 |

### Variantes do workflow (todas derivam do mesmo JSON)

1. **Cover padrão (S3)**: os 10 nodes como estão.
2. **Cover com partitura editada (S4)**: remover o node 4 e enviar `abc`
   como **string** (o `.abc` salvo/editado).
3. **Só partitura (S4 — job de score)**: manter nodes 2/3/4 apenas; o ABC sai
   na saída do node 4 (ler do `history` — campo text/output do node).

### Contexto técnico (diagnóstico)

- YuE2 3B int8 gera tokens semânticos (~25 tok/s) → KSampler 32 steps →
  waveform → VAEDecodeAudio; `FRAMES_PER_SECOND = 25`, contexto 24.576 tokens,
  modos de instrução `off/melody/full` (`comfy/text_encoders/yue2.py`).
- WARNING "token budget" = saída pode vir esticada — registrar duração medida
  pelo ffprobe e mostrar warning na geração.
- O fraseado (sílaba→nota) é **amostrado**: mudanças pequenas em linhas
  vizinhas podem deslocar o fraseado; para recuperar um fraseado específico,
  gerar com outra seed mantendo os demais parâmetros.

## 6. Formato da letra que entra no node 5 (`lyrics`)

Texto multilinha gerado pela grade (serviço `LyricsBuilder`), mesmo formato
que o skill usa no `letra_ptbr.txt`:

```
[verse]
Né, agora, por que foi que a gente brotou?
Né, olha só, por que foi que a gente se encontrou?
[pre-chorus]
…
[chorus]
…
[outro]
Esta mão que entrelacei
```

- Tags de seção vêm da coluna de tag da grade (`verse`, `pre-chorus`,
  `chorus`, `bridge`, `outro`); ficam só no txt (não existem no grid como
  linha).
- `/` na coluna pt-BR → quebra de linha real (frase separada — é a forma
  suportada de dividir a melodia).
- Última linha com tag `[outro]` ancora o desfecho contra "delírio de cauda".
- Grafia normalizada, vírgula solta no início de linha removida (ruído pro
  modelo).

## 7. Formato ABC (partitura)

- O ABC do SheetSage2 vem em **duas vozes**: `"Vocal"` e `"Ins"`.
- Linhas de letra ficam nas linhas `w:` alinhadas às notas — **é só isso que
  o dono edita** (REGRAS/decisão: notas read-only).
- Regras da edição (S4): diff linha a linha contra o `.abc` salvo; apenas
  linhas `w:` podem mudar. Gravar de volta em `score/partitura.abc`.
- Exportação = download direto do `.abc`.

## 8. Extração de vocal — modo novo do `audio-split.py`

O app já roda Demucs/UVR/WhisperX por `resources/python/audio-split.py`
(modos existentes: `--effects` Demucs 4 stems, `--ensemble` UVR-MDX 2 stems,
`--split` diarização, `--transcribe` WhisperX). Adicionar o modo:

```
--separate-vocals <entrada>
```

- Executa `python -m demucs --two-stems vocals -n htdemucs -o <dir-temp> <entrada>`
  (o pacote `demucs 4.1.0` já está na `.venv-fishdub`; modelo HTDemucs no HF
  cache). Seguir o padrão dos demais modos: `--device auto|cuda|cpu|dml`, env
  `FISHDUB_MODELS_DIR`, `FISHDUB_ENV_PROFILE`, `FISHDUB_GPU_POLICY`,
  `FISHDUB_HF_TOKEN`, `FISHDUB_FFMPEG_DIR`; saída wav.
- **Sem `CUDA_VISIBLE_DEVICES` fixo**: o modo escolhe a placa pelo
  `FISHDUB_GPU_POLICY` + `pick_device` comum (principal → apoio; GUIA §16).
- O job `ExtractSongVocals` renomeia as saídas para `vocal.wav` /
  `instrumental.wav`.
- Validação pós-extração (como o skill faz): rodar a análise espectro no
  instrumental para avisar vazamento de voz (o `audio-split.py` já tem base
  de análise; opcional na primeira fase).

## 9. Transcrição romaji (opcional, S2)

- Reuso direto do modo `--transcribe` existente (WhisperX, JSON/SRT) sobre o
  **áudio ativo**; idioma selecionável (`ja` para romaji en um passo:
  transliterar os segmentos com lib local ou enviar os segmentos para revisão
  manual do dono; modelo `medium` já baixado no HF cache do app).
- O dono revisa/complete o romaji na grade — a transcrição é só pré-preenchimento.

## 10. Modelo de dados

```sql
-- songs (resumo; conferir nomes finais na migration)
CREATE TABLE songs (
  id BIGSERIAL PRIMARY KEY,
  project_id BIGINT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  name VARCHAR(255) NOT NULL,
  position INT NOT NULL DEFAULT 0,
  original_audio_path VARCHAR(255),
  original_duration_seconds DECIMAL(10,3),
  vocal_audio_path VARCHAR(255),
  instrumental_audio_path VARCHAR(255),
  extract_status VARCHAR(20) NOT NULL DEFAULT 'pending',   -- pending|processing|ready|failed
  extract_error TEXT,
  extracted_at TIMESTAMP,
  active_audio_source VARCHAR(10) NOT NULL DEFAULT 'original', -- original|vocal
  style TEXT,
  last_params JSONB,
  score_abc_path VARCHAR(255),
  score_source VARCHAR(20),                                 -- sheetsage|yue2_abc
  created_at/updated_at
);

-- song_lines: um verso = uma linha (grade Romaji | pt-BR)
CREATE TABLE song_lines (
  id BIGSERIAL PRIMARY KEY,
  song_id BIGINT NOT NULL REFERENCES songs(id) ON DELETE CASCADE,
  position INT NOT NULL,
  romaji TEXT,
  lyrics_pt TEXT NOT NULL,
  section_tag VARCHAR(20),                                  -- verse|pre-chorus|chorus|bridge|outro
  moras INT, syllables INT,                                 -- opcionais, sem automação nesta fase
  created_at/updated_at
);

-- song_generations: uma linha da coluna de resultados
CREATE TABLE song_generations (
  id BIGSERIAL PRIMARY KEY,
  song_id BIGINT NOT NULL REFERENCES songs(id) ON DELETE CASCADE,
  user_id BIGINT NOT NULL REFERENCES users(id),
  engine VARCHAR(30) NOT NULL DEFAULT 'yue2',
  status VARCHAR(20) NOT NULL DEFAULT 'pending',            -- pending|processing|ready|failed
  stage VARCHAR(30),                                        -- preparing|submitting|queued|running|retrieving
  steps JSONB,
  params JSONB NOT NULL,                                    -- snapshot completo (reprodutibilidade)
  lyrics_txt_path VARCHAR(255),
  abc_path VARCHAR(255),
  audio_path VARCHAR(255),
  name VARCHAR(255),                                        -- display renomeável (rename também move o arquivo)
  duration_seconds DECIMAL(10,3),
  is_favorite BOOLEAN NOT NULL DEFAULT FALSE,
  error TEXT, warning TEXT, completed_at TIMESTAMP,
  created_at/updated_at
);
```

## 11. Máquina de estados (padrão do app)

```
pending → processing(stage: preparing → submitting → queued → running → retrieving) → ready
                                                                                    ↘ failed(error)
```

- `steps` (json) alimenta o modal de etapas no front (padrão
  `GenerationStepsModal`/`clip_generations.steps`).
- Front poll: `useJobPolling` em `GET songs/{song}/status` (extração) e
  `GET song-generations/{id}/status` (geração/score).
- Reiniciar `php artisan queue:work` após qualquer mudança em jobs.

## 12. Rotas (nomes Ziggy)

```
GET    /songs                                songs.index
POST   /projects/{project}/songs             projects.songs.store
GET    /songs/{song}                         songs.show
PUT    /songs/{song}                         songs.update        (renomear)
DELETE /songs/{song}                         songs.destroy
POST   /songs/{song}/audio                   songs.audio.store   (upload original)
POST   /songs/{song}/extract-vocals          songs.extract
GET    /songs/{song}/status                  songs.status        (polling extração)
PATCH  /songs/{song}/active-audio            songs.active-audio
PUT    /songs/{song}/lines                   songs.lines.update
GET    /songs/{song}/lyrics-preview          songs.lyrics-preview
POST   /songs/{song}/transcribe-romaji       songs.transcribe    (opcional)
POST   /songs/{song}/score                   songs.score.store
GET    /songs/{song}/score                   songs.score.show
PUT    /songs/{song}/score/lyrics            songs.score.lyrics
GET    /songs/{song}/score/download          songs.score.download
POST   /songs/{song}/generations             songs.generations.store
GET    /songs/{song}/generations             songs.generations.index
GET    /song-generations/{generation}/status song-generations.status
PATCH  /song-generations/{generation}        song-generations.update  (rename/favorito)
DELETE /song-generations/{generation}        song-generations.destroy
GET    /song-generations/{generation}/download song-generations.download
```

## 13. Storage e URLs

```
storage/app/public/projects/{project_id}/songs/{song_id}/
├── original/            áudio original enviado
├── stems/               vocal.wav · instrumental.wav (extração Demucs)
├── letra/               letra_ptbr.txt (snapshot por geração)
├── score/               partitura.abc
└── geracoes/            {generation}.mp3 (brutos do YuE2)
```

URLs no front: `/storage/{path}` (disco `public` com `'serve' => true` —
NÃO criar symlink). Temp de trabalho do job em `storage/app/tmp/song-*`,
apagado no `finally`.

## 14. Config e variáveis de ambiente

`config/fishdub.php` (novo bloco):

```php
'comfyui' => [
    'url'          => env('FISHDUB_COMFYUI_URL', 'http://127.0.0.1:8189'),
    'dir'          => env('FISHDUB_COMFYUI_DIR', 'D:/Comfy-Desktop/ComfyUI-Installs/ComfyUI/ComfyUI'),
    'python'       => env('FISHDUB_COMFYUI_PYTHON'),           // default: dir/.venv/Scripts/python.exe
    'input_dir'    => env('FISHDUB_COMFYUI_INPUT', 'D:/Comfy-Desktop/ComfyUI-Shared/input'),
    'output_dir'   => env('FISHDUB_COMFYUI_OUTPUT', 'D:/Comfy-Desktop/ComfyUI-Shared/output'),
    'model_paths'  => env('FISHDUB_COMFYUI_MODEL_PATHS', 'D:/Comfy-Desktop/ComfyUI-Cache/extra_model_paths_cover.yaml'),
    'log'          => env('FISHDUB_COMFYUI_LOG', 'D:/Comfy-Desktop/ComfyUI-Cache/servidor_8189.log'),
    'device'       => env('FISHDUB_COMFYUI_DEVICE', 'auto'),   // auto = placa primária da policy; "0"/"1" = override p/ diagnóstico
    'vram_min_mb'  => 6144,                                    // VRAM livre mínima p/ gerar sem re-boot na placa de apoio
    'boot_timeout' => 120,                                     // ~35 s na máquina do dono
    'poll_interval'=> 3,                                       // segundos no /history
],
```

`config/engines.php` (nova seção, espelha tts/sts — categorização escolhida
pelo dono em 19/11/2026: **TTS · STS · Sing**; o ACE-Step entraria aqui como
segunda engine da categoria Sing quando aprovado, com default por usuário no
padrão `FISHDUB_DEFAULT_SING`):

```php
'sing' => [
    'yue2' => [
        'label'        => 'YuE2 (ComfyUI)',
        'kind'         => 'local',
        'runtime'      => 'comfyui',
        'auto_install' => false,   // instalação MANUAL, como Drama-3/Fish Speech V1
        'enabled'      => false,   // vira true na S3
        'provider'     => App\Services\Music\YuE2Provider::class,
    ],
],
```

## 15. Referências de código do repo (o que reusar e onde olhar)

| Arquivo | Papel no módulo |
|---|---|
| `app/Services/Tts/Drama3Provider.php` | **modelo de provider de servidor dedicado** com autostart + retry (`LocalServerSupervisor`) e payload grande — o YuE2Provider segue este desenho |
| `app/Services/LocalServerSupervisor.php` | autostart/debounce/logs de serviço local — incluir o ComfyUI (`ensureComfyui/waitComfyui` + re-boot na placa de apoio) |
| `app/Support/EnginePaths.php` | detecção "instalado?" por filesystem — novo `comfyUi()` |
| `app/Console/Commands/FishDrama3Command.php` | modelo para `fish:comfyui` (device resolvido pela policy + estado `*-server.json`) |
| `app/Console/Commands/FishDrama3InstallCommand.php` | modelo do instalador com passos (`bin → cudart → gguf → done`) — o bootstrap `comfyui → checkpoint → encoder → done` (S0.5) segue este desenho |
| `app/Support/EnginesInstallStatus.php` + `EngineSettingsController` (`MANUAL_INSTALLS`) | slot `yue2` de status de instalação manual + card na tela Engines |
| `app/Support/GpuPolicy.php` + `resources/python/gpu_policy.py` | fonte de verdade da placa principal — ganhar `pick_device(estimate_mb)` portado do ai-runner e resolução por NOME na ordem do torch (GUIA §16) |
| `resources/python/ai_runner/main.py` (`pick_device` L157–183) | a lógica de fallback (principal → apoio → melhor livre) a portar para o `gpu_policy.py` comum |
| `app/Jobs/GenerateVoiceLabAudio.php` + `app/Services/VoiceSimilarity.php` | padrão do fluxo S7 (ejeção + carga de STS, entrega) e o medidor de semelhança do badge |
| `app/Services/Sts/StsManager.php` + `StsParams.php` | conversão de timbre e sanitização dos knobs da S7 (mesmos engines do Voice Lab) |
| `app/Jobs/SplitClipStems.php` + `ChapterSplit` | padrão de job com Demucs (`audio-split.py`) + máquina de status de extração |
| `app/Jobs/GenerateClipAudio.php` + `app/Services/GenerationStepPlanner.php` | máquina de estados completa do job (status/stage/steps, ejeção de modelos, ffprobe) |
| `app/Http/Controllers/TtsController.php` + `resources/js/Pages/Tts/Index.tsx` | o "estúdio" independente mais próximo da tela de músicas (menu interno, geração com etapas, biblioteca persistida) |
| `app/Http/Controllers/ChapterController.php` (`uploadVideo`, `probeDuration`, `ensureOriginalTracks`) | padrão de upload + ffprobe + payload da página |
| `app/Services/AudioProbe.php`, `App\Support\AudioFilename` | medição/nomes de arquivo |
| `resources/js/Components/VoiceLab/EngineKnobs.tsx` | knobs de STS renderizados do `param_schema` — o painel "voz do sistema" (S7) reusa o mesmo desenho |
| `resources/js/Components/AppSidebar.tsx` | onde entra o item "Músicas" |
| `resources/js/Components/Dialog.tsx` | `appAlert`/`appConfirm` (obrigatório) |
| `resources/js/Components/Editor/useJobPolling.ts` · `GenerationStepsModal.tsx` | polling e modal de etapas |
| `resources/js/Pages/Projects/Show.tsx` | onde entra "Adicionar canção" (S5) |
| `resources/python/audio-split.py` | modo novo `--separate-vocals` (§8) e `--transcribe` (§9) |
| `docs/ENGINES.md` | registro da engine `yue2` na S6 |
| `database/migrations/2026_09_10_000000_fix_tracks_type_check_constraint.php` | NÃO tocar (lembratório da REGRAS §1) |

Externos (só leitura, não são dependência em runtime): workflow de referência
`D:\Comfy-Desktop\ComfyUI-Cache\cover_yue2_vocal_a_api.json`,
`scripts\monta_cover_workflow.py`, `scripts\gera_cover_yue2.py`, blueprint
`…\ComfyUI\blueprints\Music Cover (YuE2).json` e template
`…\templates\audio_yue2_music_cover.json`.

## 16. Bootstrap de modelos e gestão de GPU (19/11/2026)

### 16.1 Bootstrap — "Instalar modelos" (S0.5)

O módulo NÃO assume a máquina populada. Estado na tela Configurações →
Engines (card YuE2, padrão manual Drama-3):

```
ComfyUI presente? (FISHDUB_COMFYUI_DIR + .venv python)      passo `comfyui`
  ├─ NÃO → passo falha com instrução (caminho esperado + env var);
  │        o app NÃO instala o ComfyUI — link/instrução ao dono
  └─ SIM → baixar checkpoints do HF (passo `checkpoint` + `encoder`):
        yue2_3b_int8_convrot.safetensors      3,96 GB → <models>/checkpoints/
        sheetsage2_bf16.safetensors           1,39 GB → <models>/audio_encoders/
        (<models> = base do extra_model_paths_cover.yaml; download via
         snapshot_download do HF com FISHDUB_HF_TOKEN — padrão
         download_weights() do setup_engines.py)
```

- **Repo IDs definitivos** (confirmados na implementação de 19/11/2026 contra
  os arquivos validados na máquina do dono): **`Comfy-Org/YuE2`** —
  `checkpoints/yue2_3b_int8_convrot.safetensors` (3,69 GB) +
  `audio_encoders/sheetsage2_bf16.safetensors` (1,29 GB). Download direto via
  `…/resolve/main/<path>` (padrão do instalador Drama-3, token via
  FISHDUB_HF_TOKEN).
- Progresso em tempo real: slot `yue2` do `EnginesInstallStatus` + passos no
  `InstallStepsModal` (mesma UX de `drama3`).
- Detecção de "instalado": `EnginePaths::comfyUi()` = dir + venv + os 2
  checkpoints presentes. Só o ComfyUI sem modelos = "modelos pendentes" (o
  download é oferecido; o boot da engine não).
- "Carregar o modelo": o ComfyUI carrega o checkpoint **lazy na primeira
  geração** (node 1 do workflow). Não há preload obrigatório — a primeira
  geração é mais lenta (carga do 3B) e o modal de etapas cobre a espera;
  opcional futuro: botão "Preparar engine" que roda um workflow mínimo de
  CheckpointLoader para aquecer.

### 16.2 Gestão de GPU — policy-aware com fallback (REGRAS §5)

- **Resolução da placa (boot)**: `gpu_policy.py` ganha
  `primary_torch_index()` — casa a `primary_gpu_name` da policy contra
  `list_gpus()` (enumeração do TORCH, que é a mesma do ComfyUI) com fallback
  para índice e para maior VRAM compatível. O `fish:comfyui` usa esse índice
  no `--cuda-device` e grava `comfyui-server.json`
  `{port, device, device_name, updated_at}`.
- **Port do `pick_device`** (hoje só no ai-runner, main.py L157–183) para o
  `gpu_policy.py` comum: `pick_device(estimate_mb)` → principal se
  `free_mb >= estimate_mb` → senão a primeira compatível com espaço (apoio)
  → senão a de maior livre. Usado por: Demucs/Whisper (modo
  `--separate-vocals` e `--transcribe`), e como fonte da lista de apoio para
  o re-boot do ComfyUI. `ENGINE_VRAM_MB` do módulo: demucs ~3000,
  whisperx ~3000, yue2 = `fishdub.comfyui.vram_min_mb` (6144).
- **Fallback da geração (job `GenerateSongAudio`, stage `relocating`)**:

```
1. EngineResidency: ejetar TTS/STS residentes
2. vram_free da placa atual do ComfyUI (GET /system_stats)
3. vram_free >= vram_min_mb?  → gerar onde está
4. senão: existe placa de apoio compatível com espaço (pick_device)?
   → supervisor para o ComfyUI (pidsListeningOn + killPid, padrão
     stopDrama3) e re-sobe com --cuda-device da apoio (debounce pulado:
     re-boot legítimo); gerar lá; estado gravado + card atualiza
5. nenhuma placa comporta → FAILED com mensagem clara
   ("libere VRAM na placa principal — nenhum fallback cabível")
```

- **Voltar para a principal**: a próxima geração re-executa o fluxo acima
  naturalmente (se a principal liberou, o passo 3 usa-a) — o re-boot só
  acontece quando muda a placa alvo (debounce do supervisor protegendo
  contra flip-flop).
- **Nunca CPU**: sem placa viável = erro explícito (mesmo princípio do
  ai-runner, "melhor o erro estourar").
- **S7 (voz do sistema)**: o STS usa os engines existentes (ai-runner /
  sidecar seedvc) — a residência deles continua regida por
  `EngineResidency` (1 TTS + 1 STS); a trava global do módulo impede que STS
  da S7 e geração YuE2 disputem a mesma placa ao mesmo tempo (REGRAS §5).
  Opcional: badge de semelhança no resultado via `VoiceSimilarity`
  (vocal original × cover, CPU — não disputa VRAM).
