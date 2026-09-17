# Task T1 — Detecção de GPU e instalação das bibliotecas otimizadas

> **Depende de:** T0A (flag `--device`, `config/fishdub.php`) e T0B · **Item do pedido:** #2 · **Fase do roteiro:** F0 §2.4 + antecipação do bootstrap de hardware do F7

## Objetivo

Detectar a GPU da máquina (NVIDIA/CUDA, AMD/Intel/DirectML ou CPU), criar uma
**venv dedicada do projeto** e instalar nela o perfil correto de bibliotecas
otimizadas (torch CUDA/CPU, onnxruntime-directml, whisperx, demucs,
audio-separator). O resultado fica persistido em `storage/app/env-profile.json`,
é consultado pelo `--device auto` do `audio-split.py` e exposto pelo comando
`php artisan fish:env`. É a fundação para WhisperX (T2) e motores locais (T4/T5).

## Contexto do projeto (estado atual)

- Python usado hoje é o **global do sistema** (`'python'` do PATH —
  `SplitClipStems` ~63–68; T0A tornou configurável via `config('fishdub.python')`).
- `requirements-base.txt` existe (T0A) com as versões pinadas do env atual —
  torch/onnxruntime marcados como "gerenciados por perfil".
- `audio-split.py` tem `--device auto|cuda|cpu|dml`; `auto` hoje =
  `torch.cuda.is_available()`; Demucs não suporta DML (cai p/ CPU); WhisperX
  (ctranslate2) **só CPU/CUDA**; ONNX separator já usa `DmlExecutionProvider`.
- Não há nenhum comando artisan custom (`app/Console/Commands` não existe;
  `routes/console.php` só tem `inspire`).
- Docs de referência: `docs/ANALISE_DESKTOP.md` (linhas ~91–109: conda-lock,
  `--index-url download.pytorch.org/whl/cu124`, detecção via `nvidia-smi`) e
  `docs/ROTEIRO_EVOLUCAO.md` §13 (matriz CPU/DML/CUDA por recurso).

## Escopo

### 1. `resources/python/setup_env.py` (novo script)

CLI: `python setup_env.py [--install] [--json]` (roda com o python base do PATH;
ele mesmo cria a venv). Fluxo:

1. **Detecção** (função `detect()` → dict):
   - **NVIDIA/CUDA**: rodar `nvidia-smi` (subprocess). Se existir, extrair nome da
     GPU (`--query-gpu=name --format=csv,noheader`) e a versão CUDA suportada pelo
     driver (regex `CUDA Version:\s*(\d+\.\d+)` no header do `nvidia-smi`).
     Perfil `cuda` se CUDA ≥ 12.4 (escolher wheel `cu126` se ≥ 12.6, senão `cu124`).
   - **DirectML**: Windows sem NVIDIA → listar GPUs via
     `wmic path win32_VideoController get name` (ou fallback PowerShell
     `Get-CimInstance Win32_VideoController`). Se houver GPU AMD/Intel (qualquer
     adaptador não-NVIDIA com nome não-vazio) → perfil `dml`.
   - Senão → perfil `cpu`.
   - Registrar também RAM total (útil para sugestão de modelo Whisper na T2;
     `wmic ComputerSystem get TotalPhysicalMemory`).
2. **Resultado** (`env-profile.json`) em `storage/app/env-profile.json`:
   ```json
   {
     "profile": "cuda|dml|cpu",
     "gpu_vendor": "nvidia|amd|intel|none",
     "gpu_name": "NVIDIA GeForce RTX 3060",
     "cuda_version": "12.6",
     "torch_wheel": "cu126",
     "vram_mb": 12288,
     "python": ".venv-fishdub/Scripts/python.exe",
     "device_hint": {"whisperx": "cuda", "demucs": "cuda", "onnx": "dml", "chatterbox": "cuda"},
     "updated_at": "2026-09-04T12:00:00"
   }
   ```
   (`vram_mb` via `nvidia-smi --query-gpu=memory.total --format=csv,noheader,nounits`;
   `device_hint` deriva o device final POR componente — ex. perfil `dml`:
   `{"whisperx": "cpu", "demucs": "cpu", "onnx": "dml"}`.)
3. **Venv** (somente com `--install`): `python -m venv .venv-fishdub` na raiz do
   projeto (adicionar ao `.gitignore`). Se já existir, reutilizar.
4. **Instalação** (somente com `--install`), usando o pip da venv:
   - Base: `pip install -r resources/python/requirements-base.txt --upgrade-strategy only-if-needed`
     **exceto** torch/torchaudio/onnxruntime (ver overlays).
   - Overlay por perfil (criar os 3 arquivos em `resources/python/`):
     - `requirements-cuda.txt`: `--extra-index-url https://download.pytorch.org/whl/cu124`
       (ou cu126; linha comentada indicando troca) + `torch==<pin>` + `torchaudio==<pin>` + `onnxruntime-gpu==<pin>`
     - `requirements-dml.txt`: `torch`/`torchaudio` CPU (PyPI) + `onnxruntime-directml==<pin>`
     - `requirements-cpu.txt`: `torch`/`torchaudio` CPU + `onnxruntime==<pin>`
   - Fixar versões compatíveis com o Python em uso (usar as versões do freeze da
     T0A como base; onde houver wheel CUDA, usar a mais recente estável da linha
     cu124/cu126 compatível).
   - Ao final: `pip check` e verificação funcional:
     `python -c "import torch; print(torch.cuda.is_available())"` (perfil cuda deve
     imprimir True; dml/cpu False sem erro), `python -c "import onnxruntime; ..."`
     listando providers (DML deve aparecer em `dml`).
5. **Saída**: relatório legível (GPU, perfil, wheel, o que instalou) ou JSON (com
   `--json`), exit 0; erros de detecção não fatais (perfil `cpu` com aviso).

### 2. `--device auto` lendo o perfil

Em `audio-split.py`: quando `--device auto`, procurar `env-profile.json` — o job
PHP passa o caminho via env `FISHDUB_ENV_PROFILE` (default resolve
`../../storage/app/env-profile.json` relativo ao script); se o arquivo existir e
tiver `device_hint`, usar o hint **por componente** (whisperx/demucs/onnx); se não
existir, manter o comportamento da T0A (`torch.cuda.is_available()`).
Atualizar `SplitClipStems` (e demais jobs que chamam o script) para passar
`FISHDUB_ENV_PROFILE => storage_path('app/env-profile.json')` no env do Process.

### 3. Comando artisan `fish:env`

`app/Console/Commands/FishEnvCommand.php` (signature `fish:env {--install} {--json}`):

- Roda `setup_env.py` com o python de `config('fishdub.python')` ( Symfony Process,
  timeout 3600 com `--install`).
- Sem `--install`: apenas detecção + relatório tabelado no console (GPU, perfil,
  wheel, venv existe?, torch cuda disponível?) — não instala nada.
- Cacheia o perfil em `Cache::store('database')->put('fishdub.env_profile', $perfil, now()->addDay())`
  para a UI consumir depois (T2 usa para avisar CPU).
- Se `--install` e sucesso: **imprimir instrução** para setar no `.env`
  `FISHDUB_PYTHON=<caminho absoluto da venv>/Scripts/python.exe` (Windows) ou
  `bin/python` (Unix) — o comando PODE escrever a linha no `.env` se não existir
  (mantendo comentários), via leitura/escrita simples do arquivo.

### 4. `docs/INSTALACAO.md` (novo)

Passo a passo do ambiente de dev: pré-requisitos (Python 3.10–3.11, ffmpeg no
PATH, driver NVIDIA atualizado se aplicável), `php artisan fish:env --install`,
`php artisan queue:work`, `npm run dev`; matriz de hardware por recurso
(herdar/alinhar com §13 do ROTEIRO — WhisperX sem DirectML, Demucs sem DML, ONNX
com DML, Chatterbox "parcial DML"); troubleshooting (CUDA disponível mas torch
cpu instalado → reinstalar overlay; DLL CUDA no Windows — o script já copia o
truque do `os.add_dll_directory` existente no `audio-split.py` linhas ~20–26).

## Fora de escopo

Micromamba/conda-lock (futuro desktop) · baixar modelos de IA (T2/T4) ·
chatterbox/fish-speech no requirements (entram na T4/T5 nos overlays) ·
detectar/instalar ffmpeg (continua pré-requisito do PATH) · UI web do perfil
(futuro; hoje artisan + JSON).

## Critérios de aceite

- [ ] Em máquina NVIDIA: `fish:env` reporta perfil `cuda` com nome da GPU, versão
      CUDA e wheel; `--install` cria `.venv-fishdub` com torch CUDA
      (`torch.cuda.is_available()` True dentro da venv).
- [ ] Em máquina sem NVIDIA (AMD/Intel): perfil `dml`; venv com
      `onnxruntime-directml` e `DmlExecutionProvider` listado; torch CPU.
- [ ] `--device auto` com perfil presente usa o hint por componente (ex.: perfil
      dml → WhisperX/Demucs em CPU e ONNX em DML, com os avisos já previstos na T0A).
- [ ] Split de stems (fluxo existente) continua funcionando após apontar
      `FISHDUB_PYTHON` para a venv.
- [ ] `storage/app/env-profile.json` gerado e cache `fishdub.env_profile` setado.
- [ ] Rodar `fish:env` duas vezes é idempotente (reutiliza venv, não quebra).
- [ ] `docs/INSTALACAO.md` cobre os três perfis.

## Verificação

```bash
php artisan fish:env                 # detecção + relatório
php artisan fish:env --install       # venv + perfis
.venv-fishdub/Scripts/python -c "import torch; print(torch.cuda.is_available())"
.venv-fishdub/Scripts/python -c "import onnxruntime as o; print(o.get_available_providers())"
php artisan tinker --execute="print(cache('fishdub.env_profile')['profile']);"
# regressão do split (com FISHDUB_PYTHON apontando p/ venv e queue:work ativo):
# no editor: clip → "Separar stems" → acompanhar status até ready
```
