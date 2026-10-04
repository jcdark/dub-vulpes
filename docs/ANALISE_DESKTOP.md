# fishDub — Análise: transformar em aplicativo desktop "instala e usa"

> Versão: 1.0 · Setembro/2026
> Objetivo: o usuário final instala um único instalador e usa o fishDub **sem instalar PHP, Python, bibliotecas de IA, FFmpeg ou modelos manualmente** — seja com ambiente embarcado no instalador, seja com um ambiente (conda) que o próprio app cria e gerencia sozinho na primeira execução.

---

## 1. O que precisa ser embarcado (inventário)

O fishDub é **multi-runtime**. Para virar desktop, o instalador precisa entregar:

| Componente | Origem | Tamanho aproximado | Observação |
|---|---|---|---|
| Frontend compilado | `public/build` | < 1 MB | estático, não precisa de Node em runtime |
| Backend Laravel | `app/`, `vendor/` (88 MB) | ~90 MB | exige **runtime PHP 8.3 NTS** (~60–80 MB com extensões) |
| Banco/sessão/fila/cache | SQLite | 0 (já no padrão do app) | decisão atual favorece desktop ✔ |
| FFmpeg + FFprobe | builds estáticos (gyan.dev/BtbN) | ~80–120 MB | usados por PHP e pelo Python |
| Pipeline Python | `audio-split.py` (~17 KB) | irrelevante | o peso está nas libs ↓ |
| `audio-separator` + onnxruntime | pip | ~300–400 MB (c/ DirectML) | separação 2-stem/ensemble |
| `torch` + CUDA | pip/conda | **~2,5 GB download / ~5 GB instalado** (cu12x) ou ~1 GB CPU-only | Demucs + WhisperX |
| `demucs` + `whisperx` + pyannote | pip | ~200 MB (deps extras) | |
| Modelos UVR-MDX (ONNX) | já no repo (`resources/python/models`) | **298 MB** (5 modelos, 51–64 MB cada) | embutir |
| `htdemucs` (Demucs) | download | ~80 MB | sob demanda ou embutido |
| Whisper `medium` + align + pyannote | download | ~1,5 GB (medium) | **baixar sob demanda** |
| Chaves/APIs | Fish Audio (obrigatória), HF token (diarização) | 0 | pedir na primeira execução, guardar com credencial do SO |

**Orçamento de tamanho realista:**

| Variante do instalador | Download | Instalado |
|---|---|---|
| Lite (CPU/DirectML, sem Whisper medium embutido) | ~700 MB – 1 GB | ~2–3 GB |
| Completa (CUDA, Whisper medium baixado no 1º uso) | ~3,5–4 GB | ~7–8 GB |
| Completa + tudo embutido | ~5,5 GB | ~9 GB |

Conclusão óbvia: **não dá para "tudo dentro do instalador" sem custo** — a estratégia vencedora é instalador enxuto + **componentes grandes baixados/criados no primeiro run com barra de progresso** (padrão usado por DaVinci Resolve, Blender, games e apps de IA).

---

## 2. Estratégias candidatas

### Estratégia A — NativePHP v2 (recomendada como base)

O projeto **já é Laravel**, e o NativePHP (pacote oficial do ecossistema) existe exatamente para isso: empacota o **runtime PHP junto do app**, sobe o Laravel internamente e abre uma janela desktop.

- **Estado (2026):** NativePHP **desktop v2 estável** (releases ativos até maio/2026; o pacote antigo `nativephp/laravel` v1 foi descontinuado). Drivers de janela: **Electron** ou **Tauri 2**.
- O que resolve de graça: distribuição do PHP, bootstrap do Laravel, janela, ícone, auto-update, menus, notificações, acesso a APIs do SO.
- O que **não** resolve: o ambiente Python de IA e o queue worker — mas o v2 tem `ChildProcess` para subir processos auxiliares (é o gancho para o `queue:work` e para o gestor do ambiente Python).
- Custo de adoção: baixo (composer require + refactor leve de paths).

**Por que Tauri como driver:** binário final menor (usa WebView do SO em vez de embutir Chromium). **Por que Electron:** tooling mais maduro para spawn de processos e debugging; se o time não liga para ~100 MB extras, também é escolha válida.

### Estratégia B — Electron/Tauri manual (sem NativePHP)

Você controla tudo: o Electron/Tauri inicializa (1) `php -S` (ou `php artisan serve`) com o app Laravel embutido, (2) `php artisan queue:work`, (3) o ambiente Python.

- ✔ Controle total, sem "mágica" do pacote.
- ✖ Você monta na mão o que o NativePHP já dá pronto (empacotar PHP por SO, esconder console, single-instance, update). Só vale a pena se houver restrição técnica ao NativePHP.

### Estratégia C — Compilar o pipeline Python (PyInstaller/Nuitka)

Transformar `audio-split.py` num executável standalone com todas as libs dentro (one-folder).

- ✔ Elimina Python e conda da equação; o PHP chama um `.exe` com caminho absoluto.
- ✖ **torch CUDA + onnxruntime via PyInstaller são chatos e frágeis** (DLLs CUDA, providers DirectML), o bundle fica com vários GB, a troca de versão de torch exige rebuild, e antivírus dão falso positivo com frequência. Modelos continuam precisando de download. Viável para o modo **Lite CPU/DirectML**; ruim para a variante CUDA completa.

### Estratégia D — Reescrever o backend (Node/Python/Rust)

Descartado no curto/médio prazo: o Laravel carrega auth, Eloquent, filas, storage, Inertia — reescrever é meses de trabalho para chegar onde já se está.

### Estratégia E — Distribuir via Pinokio (atalhe pragmático)

O Pinokio é um "gerenciador de apps de IA" que o usuário instala, e cada app vem com script que **cria o ambiente (conda/venv), baixa pesos e sobe o servidor automaticamente** — exatamente a experiência "instala e usa" desejada, com custo de engenharia mínimo (um script de install/start).

- ✔ Rápido de publicar; ótimo para beta/comunidade; você mantém o app como está (Laravel + Python).
- ✖ O usuário precisa antes instalar o Pinokio; não é um produto "seu" com marca própria, instalador próprio e updater próprio.

**Recomendação de uso:** publique no Pinokio **agora** (beta) enquanto constrói a estratégia A para o produto final.

> **Decisão do dono (04/10/2026):** esta estratégia foi **recusada/adiada** — o
> Pinokio só recebe o Dub Vulpes **após a migração full-TS** (`MIGRACAO_FULL_TS.md`,
> pós-F6), com launcher 100% Node/TS, **sem PHP em nenhum momento** (nem PHP
> portable embutido no script).

---

## 3. O ambiente Python que se auto-gerencia (o coração do pedido)

Duas abordagens igualmente válidas para "o software ter seu próprio ambiente que ele mesmo configura":

### Opção 1 — Micromamba/conda embutido (a mais alinhada ao pedido)

- **Micromamba**: executável único estático (~5–10 MB) incluído no app. Na primeira execução, o app roda algo como:
  ```bash
  micromamba create -y -p %APPDATA%/fishDub/python-env -f environment.lock.yml
  ```
- O `environment.lock.yml` (gerado com **conda-lock**) trava versões exatas de `torch`, `audio-separator`, `demucs`, `whisperx` etc.
- **Dois modos de aquisição dos pacotes:**
  - *Online*: resolve da rede no primeiro run (mais simples; exige internet ~3 GB);
  - *Offline/instalador completo*: vendorizar os pacotes `.conda/.whl` num **canal local** (`file:///.../channel/`) dentro do instalador — o micromamba instala sem internet.
- Alternativa mais "instalador clássico": **conda constructor** gera um instalador self-extracting do ambiente; seu bootstrapper o executa em modo silencioso na pasta de dados.
- Atualização de deps = app update que traz novo lockfile; o app re-roda o `create` (rápido, é incremental).

### Opção 2 — Python standalone + uv (mais leve e moderna)

- Embarcar uma distribuição **python-build-standalone** (~30–60 MB compactada) + o `uv` (bin único em Rust).
- `uv sync` a partir de um lockfile com wheels vendorizadas localmente (`--find-links file:///.../wheels`) — resolução offline, velocidade de instalação muito alta.
- PyTorch CUDA também é instalável por wheel (`--index-url download.pytorch.org/whl/cu124`), então não há obrigatoriedade de conda.
- ✔ Menor overhead de conceitos que micromamba/conda. ✖ Ecossistema conda é mais testado para pacotes científicos binários exóticos (não é o seu caso — seu stack existe 100% em wheels).

**Veredito:** as duas funcionam; escolha **micromamba se você quer ficar no mundo conda que já conhece** (e o pedido menciona conda explicitamente), ou **python-build-standalone+uv se preferir algo menor e mais rápido**. Evite PyInstaller para a variante CUDA.

### Detecção de GPU

No primeiro run: `nvidia-smi` presente + versão do driver → variante **CUDA** (torch cu12x, demucs `-d cuda`, whisper fp16); caso contrário → variante **DirectML/CPU** (torch CPU, ONNX `DmlExecutionProvider`, whisper int8). Exige o refactor `--device` no `audio-split.py` (§5).

---

## 4. Comparativo

| Critério | A: NativePHP + micromamba | B: Electron/Tauri manual | C: PyInstaller do pipeline | E: Pinokio |
|---|---|---|---|---|
| Esforço inicial | **Baixo–médio** | Médio–alto | Médio (frágil p/ CUDA) | **Baixíssimo** |
| Experiência "instala e usa" | Excelente | Excelente | Boa | Boa (mas exige instalar Pinokio) |
| Tamanho do instalador | ~600 MB–1 GB + downloads 1º run | idem | 1–4 GB | n/a (script baixa tudo) |
| Atualização de deps de IA | lockfile + re-create | idem | rebuild completo | script |
| Manutenção multi-SO | tratada pelo NativePHP | você trata | você trata | Pinokio trata |
| Marca própria / updater próprio | ✔ | ✔ | ✔ | ✖ |
| Risco técnico | baixo (v2 estável) | baixo | **alto (torch+CUDA)** | baixo |

**Recomendação final: Estratégia A** — NativePHP v2 (driver Tauri; Electron como fallback), ambiente Python auto-gerenciado por **micromamba + conda-lock** (ou uv), FFmpeg estático embarcado, modelos pesados baixados sob demanda, e publicação interim no Pinokio para validar com usuários reais enquanto o instalador nativo é construído.

---

## 5. Arquitetura-alvo (estratégia A)

```text
fishDub.exe (instalador NSIS/MSI, ~700 MB)
 └─ Program Files/fishDub/                 ← somente leitura
     ├─ tauri/electron shell + runtime PHP embutido (NativePHP)
     ├─ app/ vendor/ public/build ...      ← o Laravel atual
     ├─ bin/ ffmpeg.exe ffprobe.exe micromamba.exe
     └─ wheels/ ou channel/                ← pacotes vendorizados (opcional)

%APPDATA%/fishDub/                          ← dados graváveis
 ├─ database.sqlite · storage/ · logs/
 ├─ python-env/                             ← criado pelo micromamba no 1º run
 └─ models-cache/                           ← htdemucs/whisper baixados sob demanda

Primeira execução (bootstrapper):
 1. APP_KEY gerada, .env gravado, migrate
 2. Detecta GPU → escolhe lockfile CUDA ou CPU/DirectML
 3. micromamba create (barra de progresso na janela splash)
 4. Baixa modelos grandes sob demanda (htdemucs ~80 MB, whisper medium ~1,5 GB)
 5. Tela de configuração: FISH_API_KEY (+ HF token opcional)
 6. Sobre ChildProcess: php artisan queue:work  ← fila do split/export/mixdown
Runtime: shell abre janela → http://127.0.0.1:<porta-aleatória> (Laravel/Inertia)
```

Detalhes que fecham a solução:

- **Queue worker é processo filho** do app (sobe junto, morre junto) — sem ele nada de split/export/mixdown roda.
- **Paths de binários**: substituir chamadas `python`/`ffmpeg`/`demucs` por caminhos absolutos de `%APPDATA%/fishDub/python-env` e `bin/` (passar via variáveis de ambiente para o `audio-split.py` e para os jobs).
- **Autenticação**: em desktop, simplificar — desligar registro, criar usuário local automático (ou login local), Sanctum só se quiser API externa.
- **Segredos**: FISH_API_KEY e HF token pedidos em UI e salvos no credential store do SO (Windows Credential Manager / Keychain), não em `.env` texto puro.
- **Auto-update**: updater do NativePHP/Tauri para o app; lockfile versionado para o env Python.

---

## 6. Refactors necessários no código atual (pré-requisitos)

1. **`audio-split.py`**: remover `HF_TOKEN` hardcoded → `os.environ["FISHDUB_HF_TOKEN"]`; adicionar `--device {auto,cpu,cuda,dml}` (hoje Demucs força `-d cuda`, quebrando em máquinas sem NVIDIA); aceitar caminho do ffmpeg via env.
2. **Jobs PHP** (`SplitClipStems`, `SplitAudioStems`, `ExportTrackAudio`, `MixdownChapterAudio`): binários por caminho absoluto vindos de config (`fish.binaries.python|ffmpeg|ffprobe`) em vez de confiar no PATH.
3. **`SplitAudioStems`**: unificar com o padrão de status do `SplitClipStems` (hoje é placeholder sem feedback).
4. **Caminhos graváveis**: garantir `storage/`, `database.sqlite` e cache sob o diretório de dados (o NativePHP já aponta para o local certo — validar `storage_path()`).
5. **Lockfile Python**: congelar `environment.yml` + `conda-lock.yml` (ou `pyproject+uv.lock`) com as versões testadas — hoje não existe arquivo de dependências Python no repo.
6. **TTS síncrono** (opcional, mas recomendado antes do desktop): mover para fila para não congelar a janela em textos longos.

---

## 7. Distribuição e cuidados por SO

| SO | Instalador | Cuidados |
|---|---|---|
| Windows (principal) | NSIS/Inno Setup (ou bundler do Tauri/electron-builder) | Assinatura de código (SmartScreen); falso positivo de AV com executáveis Python empacotados; PATH higiênico (caminhos absolutos) |
| macOS | .dmg assinado + **notarização** obrigatória | Todos os binários embutidos (ffmpeg, python) precisam estar assinados com hardened runtime; sem isso o Gatekeeper bloqueia |
| Linux | AppImage (mais simples) / .deb | Menos crítico; DirectML não existe → CUDA ou CPU |

Atualizações: manter o instalador "delta-friendly" (o env Python e os modelos ficam em `%APPDATA%` e não são rebaixados a cada update).

---

## 8. Plano de implantação sugerido (fases)

| Fase | Entrega | Esforço |
|---|---|---|
| 0 | Refactors do §6 (token, --device, binários por config, lockfile) | 2–4 dias |
| 1 | Script Pinokio do fishDub (beta público rápido) | 1–2 dias |
| 2 | POC NativePHP v2: janela + PHP embutido + queue worker via ChildProcess + SQLite em %APPDATA% | ~1 semana |
| 3 | Bootstrapper micromamba/uv + UI de primeira execução (GPU detect, progresso, chaves) | 1–2 semanas |
| 4 | Downloads sob demanda de modelos + empacotamento FFmpeg + instaladores (NSIS primeiro) | ~1 semana |
| 5 | Auto-update, assinatura/notarização, build CI (GitHub Actions multi-SO) | contínuo |

---

## 9. Referências

- NativePHP (docs, status v2 e release notes): https://nativephp.com/docs/desktop/2/getting-started/status · https://nativephp.com/docs/desktop/2/getting-started/releasenotes
- Micromamba: https://mamba.readthedocs.io · conda-lock: https://conda-incubator.github.io/conda-lock · constructor: https://conda.github.io/constructor
- python-build-standalone + uv: https://gregoryszerer.com/python-build-standalone (projeto indygreg) · https://docs.astral.sh/uv
- FFmpeg builds estáticos: https://www.gyan.dev/ffmpeg/builds/ · https://github.com/BtbN/FFmpeg-Builds-win64
- PyInstaller: https://pyinstaller.org · Pinokio: https://pinokio.computer
