# Tasks de implementação — fishDub (leva 2026-09)

Pacote de tasks autocontidas para execução por IA (GLM 5.3), **uma task por
sessão/execução**. Cada arquivo especifica objetivo, contexto real do código
(caminhos e linhas — validar ao abrir, são referências aproximadas), escopo por
camada, fora de escopo, critérios de aceite e comandos de verificação.

Documentos de referência: `docs/ROTEIRO_EVOLUCAO.md` (rev. 3 — decisões de
arquitetura), `docs/DOCUMENTACAO_TECNICA.md` (estado atual), `docs/ANALISE_DESKTOP.md`.

## Ordem e dependências

```
T0A Segurança/ambiente ──→ T0B Fundações de engines ──→ T1 Detecção de GPU
                                                          ├──→ T2 Transcrição WhisperX  (paralelo com T3)
                                                          └──→ T3 Vozes canônicas ──→ T4 Geração async + Model Registry
                                                                                          └──→ T5 STS misto (TTS+STS) ──→ T8 OmniVoice TTS ──→ T9 OmniVoice Voice Design
                                                                                                          └──→ T6 NativePHP + executável
```

> **T7 permanece reservada** para a continuação desktop (ver "Fora desta leva"
> no fim do arquivo). OmniVoice entrou como **T8/T9** para não colidir.
>
> **Leva backup na nuvem (15/09/2026):** T10 → T11 → T12 (backup do usuário
> no Google Drive) e T13 (esboço futuro de workspaces colaborativos — só
> executar com o dono reativando o pedido). Sem servidor próprio (decisão do
> dono); provedor primeiro = Google Drive atrás da interface
> `CloudStorageProvider`.
>
> **Atualização (04/10/2026, decisão do dono):**
> - **T10–T12 (backup Google Drive) viraram TASK FUTURA** — o T10 (vínculo
>   OAuth por projeto) está implementado, mas falta `GOOGLE_CLIENT_ID`/`SECRET`
>   no `.env`; T11 (upload) e T12 (restauração) nem começaram. Executar quando
>   o backup voltar a ser prioridade.
> - **T7** (**REATIVADA em 04/10/2026** por decisão do dono: "a aplicação tem
>   que ser instalável, independente do ambiente do usuário" — o install dos
>   engines falhou no desktop porque o pacote levava `FISHDUB_PYTHON` do dev e
>   a venv apontava para um Python que não existe mais). Nova spec com marcos
>   M1–M6: [T7-desktop-autossuficiente.md](T7-desktop-autossuficiente.md).
>   **M1 concluído** (env limpo + optimize 1×/versão), **M2 e M3 concluídos
>   no núcleo** (ffmpeg/ffprobe e runtime CPython 3.11 embutidos via
>   `scripts/fetch-*.php` no prebuild + injeção de PATH/env no main do
>   Electron; refatoração dos call sites de ffmpeg = M2b opcional). Pendentes:
>   M4 (engines sem git), M5 (primeiro run assistido) e M6 (validação em
>   máquina limpa). O teste do 0.2.2 pelo dono expôs 3 regressões (boots
>   seguintes presos na splash — cache de config congelava secret/porta
>   voláteis; o S2-Pro instalava junto por typo `fish_speech_vv2` na
>   chave do flag; desinstalador "em loop" ao apagar as venvs das engines
>   + resíduos >260 chars) — **corrigidas no 0.2.4** (detalhes na spec da
>   T7).
> - **Fish Speech V2** segue **inativo** (`enabled=false` em
>   `config/engines.php`) até haver GPU com ~25 GB de VRAM para testes.
> - **Assinatura Free × Premium (F6) REMOVIDA** — projeto Open Source (GPL),
>   grátis para sempre; versões antecipadas para patrocinadores (rev. 4 do
>   ROTEIRO_EVOLUCAO.md).

| Task | Arquivo | Depende de | Item do pedido | Tamanho |
|---|---|---:|---|:--:|
| T0A | [T0A-seguranca-ambiente-python.md](T0A-seguranca-ambiente-python.md) | — | (pré-requisito) | P |
| T0B | [T0B-fundacoes-engines.md](T0B-fundacoes-engines.md) | T0A | (pré-requisito) + engines nuvem c/ credenciais (Fish/ElevenLabs) | G |
| T1 | [T1-deteccao-gpu.md](T1-deteccao-gpu.md) | T0B | **#2 GPU/libs otimizadas** | M |
| T2 | [T2-transcricao-whisperx.md](T2-transcricao-whisperx.md) | T1 | **#1 transcrição áudio→texto** | M |
| T3 | [T3-vozes-canonicas-seletor.md](T3-vozes-canonicas-seletor.md) | T0B | **#4 seletor de voz clonada** | M |
| T4 | [T4-geracao-async-model-registry.md](T4-geracao-async-model-registry.md) | T1, T3 | (pré-requisito do STS) | G |
| T5 | [T5-sts-estrategia-mista.md](T5-sts-estrategia-mista.md) | T4 | **#3 STS / modelo misto** | M |
| T6 | [T6-nativephp-executavel.md](T6-nativephp-executavel.md) | T5 (mín. T4) | **executável desktop** | G |
| T8 | [T8-omnivoice-tts.md](T8-omnivoice-tts.md) | T4, T5 | **OmniVoice como TTS** (clonagem local) | G |
| T9 | [T9-omnivoice-voice-design.md](T9-omnivoice-voice-design.md) | T8 | OmniVoice no Criar Voz | M |
| T10 | [T10-backup-conta-google.md](T10-backup-conta-google.md) | — | **Backup: conta Google + provider de nuvem** (futura — 04/10) | G |
| T11 | [T11-backup-projetos.md](T11-backup-projetos.md) | T10 | **Backup: projetos (gerados + manifesto)** (futura — 04/10) | G |
| T12 | [T12-backup-banco-restauracao.md](T12-backup-banco-restauracao.md) | T10 | **Backup: base de dados + restauração** (futura — 04/10) | M |
| T13 | [T13-workspaces-colaboracao.md](T13-workspaces-colaboracao.md) | T10–T12 | (esboço futuro — não executar sem o dono) | — |

Mapeamento pedido → tasks: **#1** = T2 · **#2** = T1 · **#3** = T5 (com T4 como
base) · **#4** = T3 (com T0B como base) · **executável** = T6.

## Antes de começar (uma única vez, manual)

1. **Token do Hugging Face** hardcoded em `resources/python/audio-split.py`
   (linha ~41): a troca no código pela env `FISHDUB_HF_TOKEN` é parte da T0A. A
   **revogação manual foi adiada por decisão do dono (04/09/2026)** — projeto em
   teste, privado, sem publicação em nenhum local; revogar somente quando for
   publicar (o dono avisará).
2. **Inicializar Git** (o projeto não é repositório ainda): `git init`, conferir
   `.gitignore` (`.env`, `dev-certs-server.crt/.key`, `storage/`), commit inicial.
   Uma task por commit daqui em diante.

## Como executar cada task com a IA

1. Abra uma sessão com UMA task: "Execute a task descrita em
   `docs/tasks/T<n>-*.md`. Siga o escopo literal; não implemente itens do 'Fora de
   escopo'. Ao terminar rode os comandos de verificação da task."
2. A IA deve ler os arquivos citados no "Contexto do projeto" antes de editar.
3. Ao final: rodar verificação da task + `vendor/bin/pint` + `php artisan test`
   + commit (`feat: T<n> — <título>`).
4. Só iniciar a task seguinte após os critérios de aceite estarem verdes.

## Convenções do projeto (vale para todas as tasks)

- **Stack:** Laravel 13 / PHP 8.3, Inertia 2 + React 18 (TSX nas páginas novas,
  JSX legado do Breeze), Tailwind 3, `lucide-react` para ícones, Ziggy para rotas.
  Sem dependências JS novas sem necessidade.
- **Padrão de job assíncrono** (copiar de `app/Jobs/SplitClipStems.php`):
  model de status próprio (tabela com `status` default `processing`
  `processing|ready|failed`, `error`, `completed_at`), constructor com promoção do
  model, `public int $timeout`, `handle()` com try/catch/finally, workdir em
  `storage/app/tmp/{nome}-{id}-{uniqid()}`, `Symfony Process` com
  `setTimeout($this->timeout)`, cleanup recursivo no `finally`, método `failed()`.
- **Polling no frontend:** `setInterval` 2000–3000 ms na rota `...status`,
  `router.reload()` ao ficar `ready` (ver `Editor.tsx` → `splitClipStems`).
- **Fila:** `QUEUE_CONNECTION=database`; `php artisan queue:work` manual é
  obrigatório para rodar jobs.
- **Binários externos:** sempre via config, nunca hardcoded — Python vem de
  `config('fishdub.python')` (T0A), FFmpeg/ffprobe seguem no PATH.
- **Segredos:** nunca em código; `.env` + `config/` só como fallback global.
  Chaves de API por usuário na tabela `settings` com cast `encrypted` (T0B),
  com UI de conexão/validação em **Configurações → Engines** (T0B §6) e
  fallback global `FISH_API_KEY`/`ELEVENLABS_API_KEY`.
- **Migrations:** nome `YYYY_MM_DD_HHMMSS_descricao_table.php` seguindo a série
  existente em `database/migrations/`.
- **UI:** textos em português; seguir o tema escuro existente do `AppLayout`.
- **Testes:** PHPUnit (não há Pest). Feature tests para rotas novas; unit tests
  para services novos; fake provider para não depender de API real.

## Divergências conhecidas (descobertas no levantamento)

- **Banco real é PostgreSQL** (`DB_CONNECTION=pgsql` no `.env`), embora
  `DOCUMENTACAO_TECNICA.md` descreva SQLite. As tasks usam migrations agnósticas
  (Schema builder padrão). Corrigir a doc na T0A.
- **`VoiceController::adopt()` grava `description`** em coluna inexistente da
  tabela `voices` (bug). Corrigido na T0A (a coluna passa a existir).
- **Geração de voz atual é síncrona no request HTTP** (`TrackController@generateAudio`).
  A conversão para job assíncrono acontece na T4 — até lá, T0B/T3 não mudam isso.

## Fora desta leva (não implementar; já previstas no roteiro)

Clonagem de voz via API do ElevenLabs (a T0B cobre importação/consumo) ·
gating Free × Premium (F6 — **removido do projeto**, rev. 4 do roteiro) ·
landing page (F2) · gravação de voz no navegador
(MediaRecorder) · diarização no modo transcrição.

> **Atualização (04/09/2026, pós-implementação):** ElevenLabs (T0B), Fish
> Speech local V1/V2 e Seed-VC V2 **entraram no escopo** e estão implementados
> como engines do registry — veja [docs/ENGINES.md](../ENGINES.md).

> **Atualização (09/09/2026):** criadas as tasks **T8/T9 — OmniVoice**
> (k2-fsa/OmniVoice): TTS local de clonagem multilíngue no ai-runner + voice
> design na aba Criar Voz. O modelo **não tem modo STS** — o STS do sistema
> segue chatterbox_vc/seed_vc. Qwen3-TTS (implementado em 08–09/09/2026) não
> ganhou task retrospectiva; T8 segue o mesmo padrão de integração dele.

> **Atualização (15/09/2026):** política de **GPU principal + GPU de apoio**
> implementada direto (sem task): aba Configurações → Hardware, arquivo de
> máquina `storage/app/gpu-policy.json`, escolha em `pick_device()` por
> estimativa de VRAM (`resources/python/ai_runner/main.py`), GPU única = a
> principal incondicionalmente. Mesma política nos sidecars
> (`resources/python/gpu_policy.py`, omnivoice/seed_vc/audio-split).
> Criadas as tasks **T10–T12 (backup Google Drive)** e **T13 (esboço de
> workspaces)** — o pedido original de réplica colaborativa foi reposcopado
> pelo dono para backup.

Desktop — **T7 reativada (04/10/2026)**, spec em
[T7-desktop-autossuficiente.md](T7-desktop-autossuficiente.md): runtime Python
embutido (python-build-standalone/micromamba), downloads com progresso e
perfis lite/core/full, FFmpeg embutido, engines sem git, boot sem erro de
escrita; auto-update e assinatura efetiva (Azure Trusted Signing) ficam para a
sequência; build mac/linux depois.
