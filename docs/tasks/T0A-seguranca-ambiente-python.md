# Task T0A — Segurança e ambiente Python controlado

> **Depende de:** — (primeira task) · **Item do pedido:** pré-requisito · **Fase do roteiro:** F0 (§2.1 e §2.4)
> **Pré-condição manual:** nenhuma — revogação do token HF **adiada** por decisão do dono (04/09/2026: projeto em teste, privado, sem publicação; revogar só quando for publicar — ver `README.md` §"Antes de começar").

## Objetivo

Remover o segredo hardcoded do pipeline Python, criar o lockfile de dependências
(hoje inexistente), adicionar a flag `--device` (eliminando o `-d cuda` fixo do
Demucs), tornar o binário do Python configurável e corrigir dois bugs/divergências
de baixo risco encontrados no levantamento.

## Contexto do projeto (estado atual)

- `resources/python/audio-split.py` (501 linhas):
  - **Token HF hardcoded** nas linhas ~41–42 (`HF_TOKEN = "hf_..."`), usado apenas
    em `DiarizationPipeline(use_auth_token=HF_TOKEN, ...)` (~linha 274, dentro de
    `split_by_speakers()`).
  - **Demucs com `-d cuda` fixo** na linha ~203
    (`cmd = ['demucs', '-n', 'htdemucs', '-d', 'cuda', ...]`) — quebra em máquina
    sem NVIDIA.
  - **WhisperX já escolhe device sozinho**: `device = "cuda" if torch.cuda.is_available() else "cpu"`
    (~linha 248) e `compute_type` `float16`(cuda)/`int8`(cpu) (~linha 254).
  - **ONNX/audio-separator usa DirectML**: `separator.onnx_execution_provider = ['DmlExecutionProvider', 'CPUExecutionProvider']`
    (~linhas 432 e 463).
  - argparse nas linhas ~333–360: flags `--language --vocal --background --effects
    --ensemble --split` (strings `'true'/'false'`); **não existe** `--device`.
  - Processa toda mídia do cwd e grava em `./extraction/` com temp `.temp_extract`.
- **Não existe** `requirements.txt`/lockfile em `resources/python/` (só
  `audio-split.py` e `models/` com 5 ONNX). A lista de deps vive como texto em
  `docs/DOCUMENTACAO_TECNICA.md` (linha ~348): numpy pandas scipy torch
  audio-separator onnxruntime demucs whisperx.
- **Python invocado como literal `'python'`**: `app/Jobs/SplitClipStems.php`
  linhas ~63–68 (`new Process(['python', $scriptDir . '\audio-split.py', '--effects', 'true'], $workDir)`).
  `app/Jobs/SplitAudioStems.php` chama `demucs` direto (placeholder legado).
- **Config existente:** `config/fish.php` (api_key/base_url/model/verify_ssl/ca_bundle).
  Nada de Python/HF em `config/` nem `.env.example`.
- **Bug:** `app/Http/Controllers/VoiceController@adopt()` (~linha 290) grava
  `description` via `updateOrCreate`, mas a tabela `voices`
  (`database/migrations/2026_08_18_230002_create_voices_table.php`) **não tem a
  coluna** `description` (em PostgreSQL isso falha silenciosamente/erro conforme
  config). Model `app/Models/Voice.php` também não tem no `$fillable`.
- **Divergência de doc:** `.env` real usa `DB_CONNECTION=pgsql`;
  `DOCUMENTACAO_TECNICA.md` descreve SQLite.

## Escopo

### 1. Segredo HF → variável de ambiente

Em `resources/python/audio-split.py`:
- Substituir a constante hardcoded por leitura de ambiente:
  ```python
  HF_TOKEN = os.environ.get("FISHDUB_HF_TOKEN", "")
  ```
- No ponto de uso (~linha 274): se `HF_TOKEN` estiver vazio **e** a diarização for
  pedida, falhar com mensagem clara no stderr
  (`"FISHDUB_HF_TOKEN não configurada (necessária para diarização)"`) e exit code 2.
- Confirmar que o valor antigo do token não existe mais em nenhum arquivo do repo
  (grep por `hf_` em `resources/`, `docs/` — manter apenas referências genéricas).

### 2. `config/fishdub.php` + `.env.example`

Criar `config/fishdub.php`:
```php
return [
    'python' => env('FISHDUB_PYTHON', 'python'),      // caminho/absoluto ou nome no PATH
    'hf_token' => env('FISHDUB_HF_TOKEN', ''),
    'models_dir' => env('FISHDUB_MODELS_DIR', storage_path('app/models')),
];
```
Adicionar a `.env.example` (comentado, com explicação):
`FISHDUB_PYTHON=python`, `FISHDUB_HF_TOKEN=`. Popular o `.env` local com o token
ATUAL (revogação/troca por token novo adiada — somente quando o projeto for
publicado, por decisão do dono) — **sem commitar**.

### 3. Passar o token e o python nos jobs

- `app/Jobs/SplitClipStems.php` (~linhas 62–68): usar
  `config('fishdub.python')` no lugar de `'python'` e passar env no Process:
  ```php
  $process = new Process(
      [config('fishdub.python'), $scriptDir . '/audio-split.py', '--effects', 'true'],
      $workDir,
      ['FISHDUB_HF_TOKEN' => config('fishdub.hf_token')],
  );
  ```
  (usar `DIRECTORY_SEPARATOR` como hoje; conferir os demais `new Process` de
  `app/Jobs/*` que chamam python/demucs e nivelar pelo mesmo padrão onde chamam
  `audio-split.py`; `SplitAudioStems.php` é placeholder legado — apenas trocar o
  binário se trivial, sem refactor.)

### 4. Flag `--device auto|cuda|cpu|dml` no `audio-split.py`

- Novo argumento no argparse: `--device` (default `'auto'`, choices
  `auto|cuda|cpu|dml`).
- Resolver no início do main:
  - `auto` → `cuda` se `torch.cuda.is_available()`, senão `cpu`
    (a T1 fará `auto` ler o perfil detectado; aqui o comportamento local basta).
  - `cuda` pedido mas `torch.cuda.is_available()` falso → erro claro no stderr
    ("GPU CUDA não disponível; use --device cpu ou auto") e exit 2.
  - `dml` → válido apenas para o caminho ONNX (audio-separator); **Demucs não
    suporta DirectML** → quando `dml`, Demucs roda `cpu` (log de aviso);
    WhisperX não suporta DirectML → `dml` cai para `cpu` (aviso).
- Aplicar:
  - Demucs (linha ~203): `'-d', demucs_device` onde `demucs_device = device if device in ('cuda','cpu') else 'cpu'`.
  - WhisperX (~linha 248): usar o device resolvido no lugar do ternário;
    manter `compute_type` `float16`/`int8` como hoje.
  - ONNX separator: manter `DmlExecutionProvider` como está (já é o caminho DML).
- Atualizar o epílogo de ajuda (linhas ~337–351) com exemplos usando `--device`.

### 5. `resources/python/requirements-base.txt` (lockfile inicial)

- Criar `resources/python/requirements-base.txt` com as deps atuais PINADAS nas
  versões do env em uso (rodar `pip freeze` no ambiente atual e pinar: numpy,
  scipy, pandas, audio-separator, onnxruntime, demucs, whisperx, torch,
  torchaudio — comentar no topo que torch/onnxruntime variam por perfil de GPU e
  serão gerenciados pelo `setup_env.py` da T1, que criará overlays).
- NOTA: instalar com `pip install -r requirements-base.txt` deve reproduzir o
  env atual; não mudar versões nesta task.

### 6. Correções pequenas

- **Coluna `description` em `voices`**: migration
  `..._add_description_to_voices_table.php` (`$table->text('description')->nullable()`
  → `after('name')`); adicionar `description` ao `$fillable` de `app/Models/Voice.php`.
  (Isso conserta o `adopt()` sem tocar no controller.)
- **Doc do banco**: em `docs/DOCUMENTACAO_TECNICA.md`, onde descreve SQLite,
  ajustar para "PostgreSQL (dev) — migrations agnósticas via Schema builder".

## Fora de escopo

Criar venv/perfis de GPU/detecção (T1) · modo `--transcribe` (T2) · qualquer
service TtsProvider/StsProvider (T0B) · trocar `-d cuda` por outra aceleração no
Demucs (não existe; CPU é o fallback documentado).

## Critérios de aceite

- [ ] `grep -rn "hf_" resources/ docs/` não retorna token real (só placeholders).
- [ ] Sem `FISHDUB_HF_TOKEN` no ambiente, `--split true` falha com a mensagem
      clara e exit 2; com a variável setada, o fluxo de diarização recebe o token.
- [ ] `audio-split.py --help` mostra `--device`; em máquina sem NVIDIA,
      `--device auto` executa stems (CPU/DML como hoje) sem erro de cuda.
- [ ] `--device cuda` em máquina sem NVIDIA → erro claro (exit 2), não stacktrace.
- [ ] `SplitClipStems` roda com o python de `config('fishdub.python')` e propaga
      `FISHDUB_HF_TOKEN` (verificar em máquina do projeto: split de clip segue ok).
- [ ] `resources/python/requirements-base.txt` existe com versões pinadas.
- [ ] `php artisan migrate` cria `voices.description`; `POST voices.adopt` passa a
      persistir description sem erro (checar no banco).
- [ ] `vendor/bin/pint` e `php artisan test` verdes.

## Verificação

```bash
python resources/python/audio-split.py --help
python resources/python/audio-split.py --device cpu   # em pasta com 1 wav de teste, --effects false
php artisan migrate && php artisan test
vendor/bin/pint --test
grep -rn "hf_" resources docs | grep -v "FISHDUB_HF_TOKEN"
```
