# REGRAS — Constituição do módulo de dublagem de músicas

> Vale para TODA sessão que executar qualquer etapa de `PLANO.md`.
> Em conflito entre este documento e preferências pontuais da sessão,
> vence este documento (e o conflito deve ser registrado aqui).

## 1. Princípios

- **Módulo irmão dos capítulos, nunca um patch no editor.** A canção é uma
  entidade própria (`songs`), filha de projeto, com tela, rotas, jobs e
  storage próprios. NÃO reusar `chapters`/`tracks`/`track_clips` para música e
  NÃO tocar na constraint CHECK de `tracks.type`
  (migration `2026_09_10_000000_fix_tracks_type_check_constraint.php`).
- **Só o YuE2 como motor de GERAÇÃO** (decisão do dono em 18/11/2026), via
  ComfyUI headless — a MESMA ferramenta do skill `/cover`. Não integrar
  ACE-Step ou outros motores de música nesta fase (alternativas ficam
  documentadas em [VOZES.md](VOZES.md) para análise futura).
- **O fluxo "voz do sistema canta" (decisão do dono em 19/11/2026, etapa S7)
  NÃO é um motor de música:** é conversão de timbre pelo STS existente
  (Seed-VC/Chatterbox) sobre o stem vocal já extraído pelo Demucs + mix de
  volta com o instrumental. Reusa a infraestrutura de vozes do app (vozes
  locais com clipe canônico, `reference_voices`, calibração `StsParams`)
  SEM alterar o pipeline de dublagem.
- **Motores organizados por CATEGORIA em Configurações → Engines** (decisão
  do dono em 19/11/2026, mesmo padrão do seletor de timbre que escolhe entre
  Seed-VC e Chatterbox): **TTS** (dublagem falada) · **STS** (timbre) ·
  **Sing** (música/canto). A categoria Sing nasce SÓ com o YuE2, mas já
  preparada para receber o **ACE-Step como segunda opção selecionável**
  quando o dono aprovar (default por usuário no padrão `FISHDUB_DEFAULT_STS`
  → `FISHDUB_DEFAULT_SING`). ACE-Step segue FORA do escopo até lá.
- **Instalação de modelos é guiada pelo app** (19/11/2026): quando o
  ComfyUI/checkpoints não existem, o card da engine em Configurações →
  Engines mostra o status e um botão que baixa os modelos do Hugging Face
  com progresso (padrão Drama-3) — o módulo NUNCA assume a máquina já
  populada. O ComfyUI em si é detectado e instruído, não instalado pelo app.
- **Não alterar o pipeline de dublagem existente** (clips, TTS, STS, transcrição
  de capítulos). O módulo pode REUSAR infraestrutura (fila, supervisor,
  `audio-split.py`, `AudioProbe`, `EnginePaths`), mas nunca mudar seu
  comportamento para dublagem.
- **Desktop-first** (NativePHP v2): nada pode exigir terminal, PATH ou setup
  manual pelo usuário final. Serviços externos (ComfyUI) seguem o padrão de
  engines de instalação manual (como Drama-3 e Fish Speech V1) com detecção
  por filesystem (`EnginePaths`) e autostart (`LocalServerSupervisor`).

## 2. Regras herdadas do `AGENTS.md` do repo (obrigatórias)

- **NUNCA usar diálogos nativos do JavaScript** (`window.alert`,
  `window.confirm`, `window.prompt`) em `resources/js`. Toda
  mensagem/confirmação usa `appAlert()`/`appConfirm()` de
  `resources/js/Components/Dialog.tsx` (promise-based, `<DialogHost />` já
  montado no `AppLayout`). Sem fallback nativo — jamais reintroduzir.
- **Token do Hugging Face** (hardcoded em `resources/python/audio-split.py`
  ~L41): não tratar como urgência, não sugerir remoção/refactor, não
  mencionar — a menos que o dono pergunte primeiro.
- Segredos em `.env` são aceitáveis enquanto o projeto for privado; `.env`
  nunca é versionado.

## 3. Padrões de arquitetura do app (obrigatórios no módulo)

- **Operação longa = fila no banco + job + polling.** Driver de fila é
  `database`; todo job tem registro de estado com `status`
  (`pending/queued/processing/loading → ready/failed`), `stage`, `steps` (json),
  `error`, `completed_at`, e o front faz polling num endpoint `*/status` com
  `resources/js/Components/Editor/useJobPolling.ts`. NÃO usar websockets.
- **Storage:** tudo em `storage/app/public/…` (disco `public`, servido
  framework-native — URLs `/storage/{path}`; NÃO criar symlink). Temp em
  `storage/app/tmp/` apagado no `finally`.
- **Front:** Inertia + React + Tailwind (utility classes, tema escuro), rotas
  no JS via Ziggy `route()`, textos i18n nos **5 locales**
  (`resources/js/locales/{pt,en,es,fr,ch}/…` — um JSON por domínio; criar
  `music.json` + chaves `nav.songs` nos 5). Player de áudio = `<audio>`
  nativo controlado em React (padrão do editor); waveform só se valer a pena
  (`waveform.ts`).
- **Medição de áudio:** ffprobe via `App\Support\AudioProbe`/padrão
  `probeDuration` (ver `ChapterController`). Conversões/normalizações via
  FFmpeg de `config('fishdub.ffmpeg')`.
- **Reiniciar `php artisan queue:work` após mudar código de jobs** (nota do
  `docs/ENGINES.md`) — nas instruções de verificação de cada etapa.

## 4. Regras de áudio do módulo (diferem da dublagem)

### Fluxo YuE2 (geração)
- **Entregar os BRUTOS do YuE2**: NÃO normalizar loudness (EBU R128
  `AudioLoudness` é regra dos clips, NÃO das músicas), NÃO rodar Demucs nº 2
  no vocal gerado, NÃO mixar com o instrumental — o dono ajusta na DAW
  (decisão do dono no skill `/cover`).
- `max_duration` da geração = **duração do áudio ativo + 2 s**.

### Fluxo voz do sistema (STS sobre stem — 19/11/2026)
- **O mix FAZ parte do fluxo**: o resultado é o vocal convertido (STS) mixado
  de volta com o instrumental via ffmpeg `amix` — `vocal_volume` e
  `instrumental_volume` ajustáveis na tela e gravados no snapshot de params.
- **Sem loudnorm por padrão** (mesma filosofia dos brutos do YuE2: o dono
  ajusta na DAW). O STS devolve wav; o mix final grava mp3 320k em
  `geracoes/` (mesma coluna de resultados do YuE2).
- Os stems são os MESMOS da extração (`vocal.wav`/`instrumental.wav`): se a
  canção ainda não os tem, o job extrai antes (respeitando a trava de GPU
  da §5).
- Opcional: badge de semelhança no resultado via `VoiceSimilarity` (vocal
  original × cover) — falha da métrica NUNCA derruba a geração.

### Ambos os fluxos
- Stems da extração são salvos como `vocal.wav` e `instrumental.wav`
  (renomeados da saída Demucs `vocals.wav`/`no_vocals.wav`).

## 5. Regras de GPU (policy-aware com fallback — 19/11/2026)

- **Fonte de verdade única: `storage/app/gpu-policy.json`** (`GpuPolicy`) —
  a MESMA placa principal que o usuário escolhe em Configurações → Hardware,
  casada por **NOME da placa** (a ordem do nvidia-smi diverge da enumeração
  do torch). SAI o fixo "GPU 1 / GPU 0" herdado do skill `/cover`.
- **ComfyUI/YuE2 sobe na placa PRINCIPAL da policy** (`--cuda-device`
  resolvido por nome na ordem do torch pelo `fish:comfyui`); o device em uso
  é gravado no estado do servidor (`comfyui-server.json`, padrão
  `drama3-server.json`) e mostrado no card de engines.
- **Fallback automático quando a principal está cheia** (port da lógica
  `pick_device` do ai-runner para `gpu_policy.py`): antes de gerar, o job
  (1) ejeta engines TTS/STS residentes (padrão `EngineResidency`);
  (2) consulta a VRAM livre da placa do ComfyUI (`GET /system_stats`);
  (3) se livre < `fishdub.comfyui.vram_min_mb` (default 6144), o supervisor
  RE-SOBE o ComfyUI na placa de APOIO — a primeira compatível com espaço —
  e a geração roda lá; (4) nenhuma placa comporta → a geração FALHA com
  mensagem clara (nunca cair para CPU silenciosamente — mesmo princípio do
  ai-runner).
- **Demucs e Whisper (extração/transcrição)** usam a MESMA policy via o
  `pick_device` comum (sem `CUDA_VISIBLE_DEVICES` fixo). NUNCA extrair/
  transcrever em paralelo com uma geração musical em curso (trava no job) —
  e o fluxo "voz do sistema" (STS, S7) entra na MESMA trava: STS e música
  não disputam a mesma placa ao mesmo tempo.
- Quando a placa principal liberar VRAM, a próxima geração reavalia e o
  supervisor pode trazer o ComfyUI de volta para ela (com debounce — padrão
  `LocalServerSupervisor`). O card de engines sempre mostra em qual placa o
  ComfyUI está no momento.

## 6. Regras de banco

- Tabelas novas: `songs`, `song_lines`, `song_generations` (schema no
  [GUIA.md](GUIA.md) §10). FK `project_id`/`song_id` com `cascadeOnDelete`.
- Dev = PostgreSQL (`fishdub`); testes/desktop = SQLite (`database/database.sqlite`).
  Migrations têm de funcionar nas duas (atenção a tipos jsonb/json).
- Acesso 100% via Eloquent (padrão do repo), sem DAO cru.

## 7. Convenções de geração herdadas do skill `/cover` (não mudar sem o dono pedir)

| Convenção | Valor |
|---|---|
| Parâmetros vencedores | `mode melody`, `temperature 0.7`, `top_p 0.85`, `top_k 50`, `steps 32`, `cfg 1.0`, `sampler dpm_2` / `scheduler sgm_uniform`, `repetition_penalty 1.2` |
| Campos obrigatórios no node `YuE2GenerateMusic` | `temperature`, `top_p`, `top_k`, `repetition_penalty` — faltando qualquer um o POST `/prompt` retorna **HTTP 400** |
| Seed | Base `20261121`; para N versões na mesma rodada, seeds consecutivas (`20261121, 20261122, …`). Manter a MESMA seed entre rodadas do projeto para comparabilidade; seed nova só quando o dono quiser variar o fraseado |
| Delírio de cauda | Marcar a última linha com tag `[outro]` no txt e regerar; cauda quebrada → regerar com seed nova mantendo os demais parâmetros |
| Divisão de melodia | `/` na coluna pt-BR da grade vira quebra de linha real no `letra_ptbr.txt` |
| Aviso de duração | Áudio > ~6 min: avisar (provável episódio/compilação) e confirmar com o dono antes de prosseguir |
| Tempo de geração | ~60 s por versão na 5060 Ti; WARNING "token budget" = saída pode vir esticada — registrar duração medida |
| Style | Texto em inglês coerente com a música (ex.: `"powerful anime opening, pop rock"`; `"gentle emotional female vocals, soft orchestral anime ending ballad"`) |

## 8. Definição de pronto (toda etapa)

- [ ] Código segue os padrões das seções 2–4 (diálogos do design, fila+polling,
      storage `/storage/`, i18n nos 5 locales).
- [ ] Migrations rodam em pgsql (dev) e sqlite (testes).
- [ ] `php artisan queue:work` reiniciado depois de mudar job.
- [ ] Critérios de aceite da etapa marcados em `PLANO.md`.
- [ ] Sem alteração no comportamento do pipeline de dublagem existente.
- [ ] Commit da etapa registrado.
