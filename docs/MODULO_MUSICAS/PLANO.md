# PLANO — Etapas S0–S7 do módulo de dublagem de músicas

> Executar UMA etapa por sessão, na ordem. Antes de começar: ler
> [REGRAS.md](REGRAS.md) e o capítulo correspondente do [GUIA.md](GUIA.md).
> Estimativas em "sessões de implementação" (não são horas).
> S0.5 (bootstrap de modelos) e S7 (voz do sistema canta) adicionados na
> revisão de 19/11/2026.

> **STATUS (19/11/2026)**: implementação das etapas S0–S7 CONCLUÍDA nesta
> sessão (backend + front + locales + testes automatizados). As caixas
> deixadas abertas são as que dependem de verificação na MÁQUINA do dono
> (downloads reais, boot do ComfyUI, Demucs/GPU, queue:work) — a lista
> completa está na "Verificação end-to-end" da S6.

## Grafo de dependências

```
S0 (fundação)
 └─ S0.5 (bootstrap YuE2: instalar modelos + fish:comfyui)
     └─ S1 (upload + extração vocal)
         └─ S2 (grade de letra)
             ├─ S3 (motor YuE2 + resultados)   ← etapa maior
             │   └─ S4 (partitura ABC)
             ├─ S7 (voz do sistema canta)      ← depende só de S1
             └─ S5 (integração com projetos)
                 └─ S6 (polimento + verificação final)
```

S3, S5 e S7 podem ser feitas em qualquer ordem depois de S2 (S7 exige só
S1); S4 depende de S3; S6 é sempre a última.

## Visão geral

| Etapa | Nome | Resumo | Estimativa |
|---|---|---|---|
| S0 | Fundação | Migrations, models, rotas, telas em branco, menu, config de engines | 1 sessão |
| S0.5 | Bootstrap da engine YuE2 | Card manual em Configurações → Engines com download dos modelos do HF, `fish:comfyui` com device da policy, supervisor | 1 sessão |
| S1 | Upload + extração de vocal | Upload do áudio, pergunta "extrair vocal?", Demucs two-stems, áudio ativo | 1 sessão |
| S2 | Grade de letra | Linhas Romaji \| pt-BR com tags de seção e montagem do txt | 1 sessão |
| S3 | Motor YuE2 + resultados | Provider ComfyUI, workflow dos 10 nodes, job de geração com checagem de VRAM/fallback, coluna de resultados | 2 sessões |
| S4 | Partitura ABC | Gerar ABC do áudio (SheetSage2), visualizar/editar só letras, exportar `.abc` | 1 sessão |
| S5 | Integração com projetos | "Adicionar canção" na tela do projeto, listagens, navegação | ½ sessão |
| S7 | Voz do sistema canta | STS (Seed-VC/Chatterbox) sobre o stem vocal com voz clonada do app + mix com o instrumental | 1–2 sessões |
| S6 | Polimento | Ejeção de VRAM + trava global, presets de style, avisos, docs, i18n completo, verificação end-to-end | 1 sessão |

---

## S0 — Fundação

### Objetivo
Estrutura completa do módulo funcionando "vazia": banco, models, rotas, telas
em branco navegáveis, item de menu, config de engines/config geral.

### Escopo — banco (`database/migrations/`)
- [x] `2026_11_18_000001_create_songs_table.php` — `id`, `project_id` FK
      cascade, `name`, `position`, `original_audio_path` (nullable),
      `original_duration_seconds` (nullable), `vocal_audio_path` (nullable),
      `instrumental_audio_path` (nullable), `extract_status`
      (default `pending`), `extract_error` (nullable), `extracted_at`
      (nullable), `active_audio_source` (default `original`),
      `style` (text nullable), `last_params` (json nullable),
      `score_abc_path` (nullable), `score_source` (nullable), timestamps.
- [x] `2026_11_18_000002_create_song_lines_table.php` — `id`, `song_id` FK
      cascade, `position`, `romaji` (text nullable), `lyrics_pt` (text),
      `section_tag` (varchar nullable — `verse|pre-chorus|chorus|bridge|outro`),
      `moras` (int nullable), `syllables` (int nullable), timestamps.
- [x] `2026_11_18_000003_create_song_generations_table.php` — `id`, `song_id`
      FK cascade, `user_id` FK, `engine` (default `yue2`), `status`
      (default `pending`), `stage` (nullable), `steps` (json nullable),
      `params` (json), `lyrics_txt_path` (nullable), `abc_path` (nullable),
      `audio_path` (nullable), `name` (nullable — display/renomeável),
      `duration_seconds` (nullable), `is_favorite` (bool default false),
      `error` (nullable), `warning` (nullable), `completed_at` (nullable),
      timestamps. Índices: `song_id`, `(song_id, is_favorite)`.
- [x] Rodar em pgsql (dev) e sqlite (testes) sem ajustes manuais.

### Escopo — backend
- [x] Models `App\Models\Song`, `SongLine`, `SongGeneration` (relations,
      casts json, ordenação por `position` nas lines; scope `favorites`).
- [x] `App\Http\Controllers\SongController` — `index`, `store` (cria canção no
      projeto), `show` (payload estilo `TtsController`/`ChapterController@show`:
      song + lines + generations + engines disponíveis), `update` (renomear),
      `destroy`.
- [x] `App\Http\Controllers\SongGenerationController` — `index`, `store`
      (dispara geração; corpo do job chega na S3, aqui grava registro
      `pending` e responde 202), `status`, `update` (renomear/favoritar),
      `destroy`, `download`.
- [x] Rotas em `routes/web.php` (grupo `auth`), seguindo o padrão de nomes
      Ziggy: `songs.index`, `songs.show`, `projects.songs.store`,
      `songs.generations.*` — ver [GUIA.md](GUIA.md) §12.
- [x] Config: seção `'sing'` em `config/engines.php`
      (`'yue2' => ['label' => 'YuE2 (ComfyUI)', 'kind' => 'local',
      'runtime' => 'comfyui', 'enabled' => false até S3]`) e bloco
      `comfyui` em `config/fishdub.php` (url/dir/input/output/yaml/timeout —
      ver [GUIA.md](GUIA.md) §14) + chaves no `.env.example`.

### Escopo — front
- [x] `resources/js/Pages/Songs/Index.tsx` — biblioteca de canções (cards com
      projeto, nome, status da última geração; botão nova canção escolhendo
      projeto).
- [x] `resources/js/Pages/Songs/Show.tsx` — layout do estúdio com placeholders
      das 4 regiões (áudio, letra, configurações, resultados à direita) e
      breadcrumb Projeto › Canção.
- [x] Item "Músicas" no `resources/js/Components/AppSidebar.tsx` (ícone
      lucide `Music`, rota `songs.index`, entre "Projetos" e "Vozes").
- [x] Locales: chaves `nav.songs` + `music.*` iniciais nos 5 idiomas
      (`resources/js/locales/{pt,en,es,fr,ch}/`).

### Fora de escopo
Upload, extração, letra, geração, partitura (etapas seguintes).

### Critérios de aceite
- [x] `php artisan migrate` ok no pgsql; `php artisan migrate --env=testing`
      (ou suite sqlite) ok.
- [x] Menu "Músicas" aparece nos 5 idiomas e navega para `songs.index`.
- [x] Criar canção via tela do projeto (rota `projects.songs.store` já
      acessível por curl/Postman) redireciona para `songs.show`.
- [x] Nenhuma mudança no comportamento do editor/dublagem existente.
- [x] `php artisan queue:work` sem erros com o app rodando.

---

## S0.5 — Bootstrap da engine YuE2 (instalação de modelos + boot policy-aware)

> Decisão do dono em 19/11/2026: o módulo NÃO assume a máquina já populada.
> Quando o ComfyUI ou os checkpoints não existem, a tela de engines guia o
> dono — e o app baixa os MODELOS do Hugging Face automaticamente (o ComfyUI
> em si é detectado e instruído, não instalado pelo app).

### Objetivo
Card "YuE2 (ComfyUI)" funcional em Configurações → Engines: status
detectado/não instalado/fora do ar, botão "Instalar modelos" com progresso em
tempo real (padrão Drama-3) e boot do ComfyUI na placa principal da policy.

### Escopo — backend
- [x] `App\Support\EnginePaths::comfyUi()` — detecção filesystem: dir do
      ComfyUI (`FISHDUB_COMFYUI_DIR`) + venv python + modelos no models dir
      do yaml (`checkpoint` YuE2 + `audio_encoders/sheetsage2`), lidos do
      `extra_model_paths_cover.yaml`.
- [x] Card na tela Engines: adicionar `yue2` em `MANUAL_INSTALLS`
      (`EngineSettingsController` L530) + `INSTALL_STEP_DEFS`/`INSTALL_COMMANDS`
      no front — passos `comfyui → checkpoint → encoder → done`
      (`comfyui` = verificação do ComfyUI presente, sem download; `checkpoint`
      = YuE2 3,96 GB; `encoder` = SheetSage2 1,39 GB).
- [x] `resources/python/setup_engines.py` — modo novo `--yue2-models`: baixa
      os checkpoints do HF para o models dir do yaml usando o padrão
      `download_weights()` (token via `FISHDUB_HF_TOKEN`/profile). Repo IDs
      prováveis `Comfy-Org/YuE2_ComfyUI_repackaged`
      (`split_files/checkpoints/yue2_3b_int8_convrot.safetensors` +
      `split_files/audio_encoders/sheetsage2_bf16.safetensors`) — **confirmar
      os repo/path reais na implementação** comparando com os arquivos
      validados na máquina do dono (GUIA §2).
- [x] `App\Console\Commands\FishYue2InstallCommand` (padrão
      `FishDrama3InstallCommand`) — orquestra os passos acima escrevendo no
      slot `yue2` do `EnginesInstallStatus`; janela fresh de 7200 s
      (download pesado).
- [x] `App\Console\Commands\FishComfyuiCommand` (padrão `FishDrama3Command`)
      — sobe o ComfyUI headless (porta 8189, `extra_model_paths_cover.yaml`)
      com `--cuda-device` resolvido pela **policy por NOME** na ordem do
      torch (`gpu_policy.py` — ver GUIA §16); grava `comfyui-server.json`
      (porta + device + nome da placa).
- [x] `LocalServerSupervisor` — `ensureComfyui()/waitComfyui()` (health
      `GET /system_stats`, debounce padrão) + re-boot na placa de apoio
      quando requisitado pelo job (S3).
- [x] Config: `fishdub.comfyui` ganha `'device' => env('FISHDUB_COMFYUI_DEVICE',
      'auto')` (auto = policy; override explícito para diagnóstico) e
      `'vram_min_mb' => 6144`.

### Escopo — front
- [x] **Categorização da tela Engines** (decisão do dono em 19/11/2026):
      agrupar os cards por categoria — **TTS** (dublagem falada) ·
      **STS** (timbre: Seed-VC × Chatterbox) · **Sing** (música/canto: YuE2)
      — com o card YuE2 dentro de Sing. Mudança VISUAL na tela existente
      (nenhum comportamento muda — REGRAS §1); quando a categoria Sing tiver
      >1 motor (ACE-Step no futuro), select de default por usuário no padrão
      `FISHDUB_DEFAULT_STS` → `FISHDUB_DEFAULT_SING`.

### Fora de escopo
Uso da engine na geração (S3), partitura (S4).

### Critérios de aceite
- [ ] : o card mostra "não instalado",
      o botão roda os passos e ao final os 2 checkpoints estão no models dir
      (progresso visível no `InstallStepsModal`).
- [ ]  "instalado" sem oferecer download.
- [ ]  com instrução clara (caminho
      esperado + env var), sem quebrar o app.
- [ ]  (verificado por
      `comfyui-server.json` + `nvidia-smi`) e `/system_stats` responde.
- [x] `php artisan queue:work` sem erros.

---

## S1 — Upload do áudio original + extração de vocal

### Objetivo
Fluxo 1 do dono: carregar o áudio da música; perguntar se quer extrair o
vocal; sim → Demucs two-stems e o vocal vira o áudio do projeto; não → usa o
áudio como está.

### Escopo — backend
- [x] `POST songs/{song}/audio` — upload `mimes:mp3,wav,flac,m4a,ogg`,
      salva em `storage/app/public/projects/{p}/songs/{s}/original/` com nome
      slugificado, mede duração com ffprobe (`AudioProbe`), grava
      `original_audio_path` + `original_duration_seconds`.
- [x] `resources/python/audio-split.py` — **modo novo** `--separate-vocals`:
      Demucs `htdemucs` **two-stems** (vocals/no_vocals), mesmo padrão dos
      modos existentes (`--device auto|cuda|cpu|dml`, env `FISHDUB_*`, saída
      wav 44.1 kHz). Spec completa em [GUIA.md](GUIA.md) §8. **Não alterar os
      modos existentes** (`--effects`, `--ensemble`, `--split`, `--transcribe`).
- [x] Job `App\Jobs\ExtractSongVocals` (fila database, timeout 1800):
      roda o modo novo SEM `CUDA_VISIBLE_DEVICES` fixo — o `audio-split.py`
      escolhe a placa via `FISHDUB_GPU_POLICY` + `pick_device` comum
      (principal → apoio; ver REGRAS §5 e GUIA §16), copia
      `vocals.wav → stems/vocal.wav` e `no_vocals.wav →
      stems/instrumental.wav` para o storage da canção, atualiza
      `extract_status` (`pending → processing → ready/failed`),
      `extract_error`, `extracted_at`, `vocal_audio_path`,
      `instrumental_audio_path`.
- [x] `POST songs/{song}/extract-vocals` (guarda: só se `extract_status` não
      estiver `processing`) + `GET songs/{song}/status` para polling
      (status da extração + duração).
- [x] `PATCH songs/{song}/active-audio` — define `active_audio_source`
      (`original|vocal`); bloquear `vocal` se extração não `ready`.

### Escopo — front (`Pages/Songs/Show.tsx`)
- [x] Região "Áudio": card de upload (drag-and-drop estilo Explorer já usado
      no app) com player `<audio>` do áudio ativo.
- [x] Após upload, **modal "Extrair vocal da música?"** via `appConfirm`
      (padrão do fluxo descrito pelo dono): sim → dispara extração e mostra
      barra de progresso/polling (`useJobPolling` no `songs.status`);
      não → deixa o original como ativo.
- [x] Radio "Áudio ativo": Original × Vocal (habilitado quando extração
      `ready`), usado nas etapas seguintes (partitura/geração/máx duração).
- [x] Estados de erro com `appAlert` (ex.: extração falhou, formato inválido).

### Fora de escopo
Transcrição, letra, geração.

### Critérios de aceite
- [ ] , mostra duração e toca no player.
- [ ]  na placa da policy (pick_device) e ao
      final os dois stems aparecem no storage; status passa por
      processing → ready no polling.
- [ ]  e o fluxo segue.
- [ ] .
- [x] `php artisan queue:work` reiniciado e sem erro no log
      (`storage/logs/`).

---

## S2 — Grade de letra (Romaji | pt-BR)

### Objetivo
Fluxo 2 do dono: caixinhas de texto onde cada linha = um verso da música,
coluna romaji e coluna tradução pt-BR (a que vai para a produção). Tags de
seção espelham a estrutura original.

### Escopo — backend
- [x] `PUT songs/{song}/lines` — gravação em lote do grid (array ordenado:
      `{position, romaji, lyrics_pt, section_tag, moras?, syllables?}`),
      substitui as linhas da canção numa transação (delete+insert ou upsert
      por id); devolve as linhas salvas.
- [x] Montagem do `letra_ptbr.txt` (serviço `App\Services\Music\LyricsBuilder`):
      tags de seção antes das linhas correspondentes, **`/` na coluna pt-BR
      vira quebra de linha real**, última linha com tag `outro` quando
      marcada; arquivo gravado em
      `storage/.../songs/{s}/letra/letra_ptbr.txt` na hora da geração (S3) e
      disponível para preview (`GET songs/{song}/lyrics-preview`).
- [ ] **Opcional** `POST songs/{song}/transcribe-romaji` — job
      `TranscribeSongRomaji` rodando `audio-split.py --transcribe` (WhisperX)
      no áudio ativo, idioma selecionável (auto/ja/pt), pré-preenche a coluna
      romaji com os segmentos (o dono revisa). Reuso do padrão
      `TranscribeChapterAudio`.

### Escopo — front
- [x] Grid editável: linha = verso com campo **Romaji** + campo **pt-BR**
      (textarea de 1 linha que cresce), botões adicionar/duplicar/remover,
      reordenação drag-and-drop (dnd-kit já no app), select de tag de seção
      por linha.
- [x] Salvar em lote (botão + autosave leve padrão `useAutosave`); indicador
      de não salvo.
- [x] Preview do txt gerado (expansível) para o dono conferir tags/quebras.
- [x] Botão opcional "Transcrever para pré-preencher romaji" com seleção de
      idioma (quando o opcional backend for feito).

### Fora de escopo
Contagem automática de sílabas (colunas `moras`/`syllables` existem no banco
mas ficam sem automação nesta fase — edição manual opcional).

### Critérios de aceite
- [x] Grade salva, recarrega fiel (ordem incluída) e reordenação persiste.
- [x] Preview do txt reflete tags de seção e `/` como quebra de linha.
- [x] (Se implementado o opcional) transcrição preenche romaji e o dono
      consegue editar por cima.

---

## S3 — Motor YuE2 + coluna de resultados (etapa maior)

### Objetivo
Fluxos 5 e 6 do dono: clicar "Gerar" com as configurações → o YuE2 gera o
cover → o resultado aparece na **coluna à direita, um áudio por linha**, com
excluir, renomear (arquivo + registro) e favoritar.

### Escopo — backend
- [x] `App\Services\Music\YuE2Provider` — cliente HTTP do ComfyUI:
      `health()` (`/system_stats`), `submit(array $workflow)` (`POST /prompt`),
      `result(string $promptId)` (`GET /history/{id}`), extração do arquivo
      de saída (padrão do `gera_cover_yue2.py`: imprime
      `ARQUIVO[nid]: subfolder/filename`). Reusa o padrão de
      `App\Services\Tts\Drama3Provider` (servidor dedicado com autostart +
      retry via `LocalServerSupervisor`).
- [x] `App\Support\EnginePaths::comfyUi()` — detecção filesystem
      (`FISHDUB_COMFYUI_DIR` + modelos presentes no `FISHDUB_COMFYUI_OUTPUT`
      yaml) — **já criada na S0.5**; aqui só o uso na tela/estúdio.
- [x] Comando `php artisan fish:comfyui` + supervisor (`ensureComfyui`) —
      **já criados na S0.5** (porta 8189, `--cuda-device` resolvido pela
      policy — ver [GUIA.md](GUIA.md) §3/§16); aqui o provider só garante o
      health check + autostart/retry no momento da geração.
- [x] Builder do workflow: `config/workflows/yue2_cover.php` (ou array em
      service) **espelhando os 10 nodes de
      `D:\Comfy-Desktop\ComfyUI-Cache\cover_yue2_vocal_a_api.json`** — placeholder
      por campo (`style`, `lyrics`, `seed`, `mode`, `max_duration`,
      `temperature`, `top_p`, `top_k`, `repetition_penalty`, `steps`, `cfg`,
      `sampler`, `scheduler`, `filename_prefix`, `audio` de entrada). Cópia do
      áudio de referência para o input dir do ComfyUI antes do submit
      ([GUIA.md](GUIA.md) §4). **Campos obrigatórios**: temperature/top_p/
      top_k/repetition_penalty (HTTP 400 sem eles).
- [x] Job `App\Jobs\GenerateSongAudio` (fila database, timeout 1800):
      snapshot da letra (`LyricsBuilder` → `lyrics_txt_path`) e dos params
      json → **etapa de GPU**: ejetar engines de voz residentes
      (`EngineResidency`) e checar a VRAM livre da placa do ComfyUI
      (`GET /system_stats`) — se livre < `vram_min_mb`, pedir ao supervisor
      o RE-BOOT do ComfyUI na placa de APOIO (stage `relocating`; REGRAS §5,
      GUIA §16) → copia áudio ativo ao input dir → build workflow → submit →
      poll `/history` (intervalo ~3 s, sem `head`) → copia o mp3 de saída
      para `storage/.../songs/{s}/geracoes/{gen}.mp3` → ffprobe duração →
      `status ready`, `warning` em caso de "token budget". `stages`:
      `preparing → ejecting → relocating? → submitting → queued → running →
      retrieving → ready|failed`.
- [x] `POST songs/{song}/generations` valida params (ranges do
      [GUIA.md](GUIA.md) §5), cria `SongGeneration` `pending`, despacha job,
      responde 202 com id. `GET song-generations/{g}/status` para polling.
- [x] `PATCH song-generations/{g}` — rename (registro **e** arquivo no disco)
      e `is_favorite`; `DELETE song-generations/{g}` — apaga arquivo +
      registro.

### Escopo — front (`Pages/Songs/Show.tsx` + componentes)
- [x] A rota de GERAÇÃO usa o motor ativo da categoria **Sing** (`config
      'engines.sing'` — hoje só YuE2; quando a categoria tiver >1 motor, o
      select de default por usuário fica nas Configurações, não no estúdio).
- [x] Painel "Configurações" (na tela, conforme pedido do dono): style
      (textarea), seed (campo + botão "manter última seed"), modo
      (melody/full, default melody), temperature/top_p/top_k/steps/cfg/
      repetition_penalty com **defaults vencedores pré-preenchidos**,
      `max_duration` calculado (duração ativa + 2 s, mostrado como leitura).
      Validação client-side com os mesmos ranges.
- [x] Botão **Gerar** → POST → modal/painel de progresso por etapas
      (padrão `GenerationStepsModal`) com polling.
- [x] **Coluna de resultados à direita** (alinhada ao pedido do dono): uma
      linha por geração — player `<audio>`, nome (edição inline → PATCH),
      botão excluir (`appConfirm`), estrela de favorito (favoritos no topo),
      download, duração e seed exibidas; lista ordenada por criado_em desc
      com favoritos primeiro.
- [x] Status da engine YuE2 na tela (detectado/não instalado/fora do ar) com
      botão "iniciar" quando aplicável (padrão de engines manuais) **e a
      placa em uso** (`comfyui-server.json` — REGRAS §5).

### Fora de escopo
Partitura ABC (S4), ejeção fina de VRAM com política (S6 refina), presets de
style (S6), múltiplas versões em lote (gerar N com seeds consecutivas —
futura; hoje 1 por clique, alinhado ao modelo do skill).

### Critérios de aceite
- [ ]  (~60 s): texto da letra com tags
      entra no node 5, mp3 aparece na coluna e toca.
- [ ] 
      silencioso — o corpo da resposta do ComfyUI é logado).
- [x] Renomear muda o arquivo no disco e o registro; excluir remove ambos;
      favoritar reordena.
- [ ]  resultado comparável (convenção
      do skill).
- [ ]  (`fish:comfyui`) e a geração
      não vira erro silencioso.
- [ ]  → ComfyUI
      re-sobe na placa de apoio e a geração conclui lá; nenhuma placa
      comporta → falha com mensagem clara (REGRAS §5).

---

## S4 — Partitura ABC

### Objetivo
Fluxo 3 do dono: opção de exportar/editar a partitura que o YuE2 trabalha —
**em texto, editável apenas nas letras** (notas read-only).

### Escopo — backend
- [x] Job `App\Jobs\GenerateSongScore` — gera o ABC a partir do **áudio
      ativo** usando `AudioEncoderLoader` + `LoadAudio` +
      `SheetSage2AudioToABC (mode melody)` (nodes 2/3/4 do workflow — sub-
      conjunto do workflow do YuE2, mesmo cliente HTTP); alternativa sem
      áudio de referência: node `YuE2GenerateABC` (style+lyrics). Salva
      `storage/.../songs/{s}/score/partitura.abc`, grava `score_abc_path` +
      `score_source` (`sheetsage|yue2_abc`), status via polling do próprio
      song ou tabela de steps no job.
- [x] `GET songs/{song}/score` — conteúdo atual do `.abc` + `score_source`.
- [x] `PUT songs/{song}/score/lyrics` — grava de volta o `.abc` **validando
      que só as linhas de letra (`w:`) mudaram** (diff linha a linha: linhas
      de nota/bloco idênticas às salvas; senão rejeita com erro claro).
- [x] `GET songs/{song}/score/download` — download do `.abc` (response()->download).
- [x] Uso na geração: `POST songs/{song}/generations` aceita
      `use_score: true` — o workflow variante envia o ABC salvo como **string
      no campo `abc`** do node `YuE2GenerateMusic` (sem o node 4).
      [GUIA.md](GUIA.md) §5/§7.

### Escopo — front
- [x] Aba/região "Partitura": botão "Gerar partitura do áudio ativo"; depois
      de pronta, **visualizador de texto** do ABC com as linhas de nota
      read-only e as linhas de letra (`w:`) editáveis inline; botão salvar
      (PUT) e botão **exportar `.abc`**.
- [x] Checkbox "Usar partitura na geração" no painel de configurações
      (habilitado quando `score_abc_path` existe).
- [x] Mensagem clara quando não há partitura/geração nova necessária.

### Fora de escopo
Piano roll visual, edição de notas, renderização gráfica da partitura
(fase futura — port do protótipo Cover Studio, ver [VOZES.md](VOZES.md) §4).

### Critérios de aceite
- [ ] .
- [x] Editar só letras no visualizador salva; tentativa de alterar notas é
      rejeitada com mensagem.
- [ ]  com a melodia do ABC editado.

---

## S5 — Integração com projetos

### Objetivo
Fluxo 7 do dono: a canção é vinculada ao projeto — no lugar onde hoje se cria
capítulo, também se adiciona uma canção.

### Escopo — backend
- [x] A rota `projects.songs.store` (já criada em S0) exposta no
      `ProjectController@show` payload (canções do projeto com última geração).
- [x] Navegação/breadcrumb coerente (projetos › canções › canção).

### Escopo — front
- [x] `resources/js/Pages/Projects/Show.tsx` — botão **"Adicionar canção"**
      ao lado de criar capítulo (modal com nome) → cria e navega para
      `songs.show`.
- [x] Seção/aba **"Canções"** na tela do projeto listando as canções (nome,
      status, duração, última geração), com excluir (cascade via FK) e
      renomear.
- [x] `Songs/Index.tsx` — filtro por projeto + abertura da tela do projeto.

### Fora de escopo
Inserir a canção gerada como track/clipe na timeline do editor (possível
extensão futura — registrar no `ROTEIRO_EVOLUCAO.md` se o dono quiser).

### Critérios de aceite
- [x] Criar canção pela tela do projeto funciona e navega.
- [x] Lista de canções no projeto reflete criação/exclusão/renome.
- [x] Excluir projeto apaga canções (cascade) sem órfãos no storage.

---

## S7 — Voz do sistema canta (STS sobre stem + mix)

> Decisão do dono em 19/11/2026 ([VOZES.md](VOZES.md) Caminho C): segunda
> rota de geração no mesmo estúdio — o vocal da música convertido para o
> timbre de uma voz CLONADA do app pelo STS existente, mixado de volta com
> o instrumental. Reusa íntegramente `StsManager`/`StsParams`, a calibração
> por voz e o `VoiceSimilarity` do Voice Lab — NADA muda no pipeline de
> dublagem.

### Objetivo
Escolher uma voz do sistema (ou voz de referência), ajustar os knobs de
STS e o volume do mix, clicar "Cantar com voz do sistema" → o cover com a
voz escolhida aparece na MESMA coluna de resultados da canção.

### Escopo — backend
- [x] `POST songs/{song}/sing` — valida `{voice_id | reference_voice_id,
      sts_engine (StsManager::available), knobs[], vocal_volume
      (0–2, default 1), instrumental_volume (0–2, default 1)}`; resolve o
      caminho do timbre (voz local = `voices.reference_audio_path`;
      `ReferenceVoice` = `absoluteAudioPath()`), cria `SongGeneration`
      com `engine = 'system_voice'` e snapshot completo de params, despacha
      o job, responde 202 com id.
- [x] Job `App\Jobs\SingSongWithSystemVoice` (fila database, timeout 1800):
      (1) trava anti-paralelismo com extração/geração (REGRAS §5) e extração
      dos stems se a canção ainda não os tem (reusa `ExtractSongVocals`/
      modo `--separate-vocals`); (2) ejeção de engines residentes conforme o
      sts_engine escolhido (padrão `GenerateVoiceLabAudio`: seedvc =
      ejetar + `LocalModelManager` load/waitReady); (3) `StsManager::
      engine($sts_engine)->convert(vocal.wav, null, $referencePath, $knobs)`
      — knobs da requisição sanitizados com `StsParams::sanitizeFor`,
      defaults = `StsParams::effective` da voz quando for `ReferenceVoice`;
      (4) mix ffmpeg `amix` (vocal convertido × `vocal_volume` +
      instrumental × `instrumental_volume`, mesma duração — sem loudnorm,
      REGRAS §4) → mp3 320k em `storage/.../songs/{s}/geracoes/` → ffprobe →
      `ready` (com `warning` quando a similaridade não puder ser medida).
- [x] Opcional (mesma etapa): `VoiceSimilarity::compare(vocal.wav, cover)`
      → `similarity` na `SongGeneration` (badge na coluna de resultados);
      falha não derruba.
- [x] `POST songs/{song}/singing-options` (ou payload no `songs.show`) —
      vozes elegíveis para o select: vozes locais do usuário com
      `capabilities.sts` + `referenceVoices`; schemas/defaults dos knobs
      (mesma fonte do Voice Lab: `config('engines.sts.*.param_schema')`).
- [x] Resultado reusa TODA a mecânica existente da coluna (status/patch/
      delete/download de `song_generations`).

### Escopo — front (`Pages/Songs/Show.tsx`)
- [x] Alternador de motor no painel de configurações: **YuE2 × Voz do
      sistema** (o painel troca de conteúdo; max_duration não se aplica à
      rota STS — a duração é a do vocal).
- [x] Select de voz com avatar (padrão `AvatarSelect`) + preview de play da
      voz escolhida; select do sts_engine (Seed-VC V2 × Chatterbox VC, só os
      instalados).
- [x] Knobs de STS renderizados do `param_schema` (padrão `EngineKnobs` do
      Voice Lab — estado local da tela, sem persistir) + sliders de
      `vocal_volume`/`instrumental_volume`.
- [x] Botão "Cantar com voz do sistema" → mesmo fluxo de progresso/polling
      da coluna de resultados; badge de semelhança quando houver.
- [x] Aviso quando os stems ainda não foram extraídos (o job extrai, mas o
      dono vê o tempo extra).

### Fora de escopo
SVC dedicado a canto (treino de modelo), separação em 4 stems, edição de
pitch — possíveis extensões futuras.

### Critérios de aceite
- [ ] : audível, melodia/fraseado do
      vocal original preservados, mix equilibrado nos volumes default.
- [ ]  o fluxo inteiro.
- [x] Knob fora do schema é descartado (sanitização); knobs default vêm da
      calibração da voz.
- [ ]  → ejeção/trava sem OOM.
- [ ]  (sem fallback silencioso
      para o YuE2 — são rotas independentes).

---

## S6 — Polimento + verificação end-to-end

### Objetivo
Regras de GPU, conveniência do dono (presets), documentação e bateria final.

### Escopo
- [x] **Residência de VRAM + GPU policy**: antes da geração musical, ejetar
      engines TTS/STS locais residentes (padrão
      `EngineResidency`/`GenerationStepPlanner`) e reagir ao
      `gpu-policy.json` com o fallback de placa de apoio (REGRAS §5);
      reavaliar a placa principal a cada geração — quando ela liberar VRAM,
      o supervisor traz o ComfyUI de volta (com debounce); garantir que
      extração/transcrição, STS da S7 e geração nunca rodam em paralelo na
      MESMA GPU (trava simples no job: nenhuma extração/transcrição/sing de
      canção em `processing` enquanto houver geração `running`).
- [x] **Presets de style** salvos por usuário (settings existentes ou tabela
      leve `song_style_presets`), com 2–3 presets iniciais pré-cadastrados
      (os aprovados no skill: OP energico / balada emocional). Select no painel
      de configurações + salvar preset atual.
- [x] **Aviso de duração** > 6 min no upload (`appConfirm`) — REGRAS §7.
- [x] **docs/ENGINES.md** atualizado: engine `yue2` (ComfyUI, porta 8189,
      device pela policy com fallback, requisitos de modelos, boot via
      `fish:comfyui`, instalação guiada pelo botão — S0.5).
- [x] **i18n completo**: todos os textos do módulo nos 5 locales (varredura).
- [x] Notas de uso no README da pasta (como o dono opera o módulo).

### Verificação end-to-end (bateria única, no fim — REGRAS §8)
- [ ] : card do
      YuE2 em "não instalado" → botão "Instalar modelos" baixa do HF com
      progresso → status vira "instalado".
- [ ] .
- [ ]  → vocal ativo.
- [x] Grade de letra com ≥2 seções + `/` em uma linha → preview do txt correto.
- [ ]  → exportar `.abc`.
- [ ]  → resultado na
      coluna direita → renomear → favoritar → excluir um resultado antigo.
- [ ] .
- [ ]  com uma voz clonada do app →
      cover na coluna com badge de semelhança → alternar volumes e regerar.
- [ ]  re-sobe na
      placa de apoio e a geração conclui; card mostra a placa correta.
- [ ] 
      musical → ejeção/residência se comporta sem OOM.
- [ ] , pgsql e sqlite
      com migrations iguais.
