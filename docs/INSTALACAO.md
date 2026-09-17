# Instalação do ambiente de desenvolvimento — fishDub

## Pré-requisitos

- **PHP ≥ 8.3** (extensões: `curl`, `pdo_pgsql`, `openssl`, `mbstring`,
  `fileinfo`, `dom`, `xml`, `zip`, `gd`; `pdo_sqlite` para os testes)
- **Composer 2**, **Node 20+ / npm**
- **Python 3.10–3.11** no PATH (usado apenas para criar a venv dedicada)
- **`ffmpeg` e `ffprobe` no PATH** (upload, mixdown, split e geração de áudio)
- Driver de vídeo atualizado (NVIDIA com CUDA 12.4+ para o perfil CUDA)
- Banco **PostgreSQL** no dev (`DB_CONNECTION=pgsql`) — migrations são
  agnósticas (SQLite roda nos testes e no desktop futuro)
- `cacert.pem` no `php.ini` (`curl.cainfo`) **ou** `FISH_CA_BUNDLE` no `.env`
  (sem isso as chamadas ao Fish Audio falham com erro SSL)

## Passo a passo

```bash
composer install
npm install
cp .env.example .env          # ajustar banco e chaves (FISH_API_KEY etc.)
php artisan key:generate
php artisan migrate

php artisan fish:env          # detecta GPU e mostra o perfil (não instala nada)
php artisan fish:env --install  # cria .venv-fishdub e instala o perfil certo
                             # → grava FISHDUB_PYTHON no .env apontando p/ venv

php artisan queue:work &      # fila (database driver) — obrigatória p/ jobs
npm run dev                   # ou: php artisan dev
```

Dica de dialeização: coloque o token do Hugging Face em `FISHDUB_HF_TOKEN`
(necessário apenas para `--split true`).

## Perfis de hardware e o que muda

O `fish:env` detecta o hardware e grava `storage/app/env-profile.json`; o
`--device auto` do pipeline Python usa o `device_hint` **por componente**.

| Recurso | CUDA (NVIDIA ≥ 12.4) | DirectML (AMD/Intel) | CPU |
|---|---|---|---|
| WhisperX (transcrição/diarização) | CUDA (`float16`) | CPU (`int8`) | CPU (`int8`) |
| Demucs (stems `--effects`) | CUDA | CPU (aviso) | CPU |
| ONNX audio-separator (stems MDX) | CUDA | **DirectML** | CPU |
| Chatterbox local (T4/T5) | CUDA | CPU (parcial) | CPU |
| Overlay instalado | `requirements-cuda.txt` (torch cu124/cu126 + onnxruntime-gpu) | `requirements-dml.txt` (torch CPU + onnxruntime-directml) | `requirements-cpu.txt` |

- Perfil CUDA usa wheels do índice do PyTorch
  (`--extra-index-url https://download.pytorch.org/whl/cu124`); com driver
  CUDA ≥ 12.6 troque os sufixos `+cu124` por `+cu126` em
  `resources/python/requirements-cuda.txt`.
- Versões pinadas partem do `requirements-base.txt`; após um install bem
  sucedido, fixe as versões do overlay se quiser reprodutibilidade total.

## Verificação do ambiente

```bash
php artisan fish:env                       # relatório do perfil
.venv-fishdub/Scripts/python -c "import torch; print(torch.cuda.is_available())"
.venv-fishdub/Scripts/python -c "import onnxruntime as o; print(o.get_available_providers())"
php artisan tinker --execute="print(cache('fishdub.env_profile')['profile']);"
php artisan test
```

## Troubleshooting

- **CUDA disponível mas `torch.cuda.is_available()` False**: foi instalado
  torch CPU — reinstale com `pip install -r resources/python/requirements-cuda.txt`
  dentro da venv.
- **DLL CUDA não encontrada no Windows**: o `audio-split.py` já adiciona as
  DLLs do torch ao PATH (`os.add_dll_directory`); garanta que o driver NVIDIA
  está atualizado.
- **`DmlExecutionProvider` não listado no perfil DML**: o overlay
  `onnxruntime-directml` não foi instalado (pip pode ter mantido o pacote
  base). Rode `pip uninstall onnxruntime onnxruntime-directml -y && pip install
  -r resources/python/requirements-dml.txt`.
- **Split de stems falha após apontar a venv**: confirme `FISHDUB_PYTHON` no
  `.env` com caminho absoluto e rode `.venv-fishdub/Scripts/python -m pip check`.
- **Testes**: a suite usa SQLite em memória (`phpunit.xml`); `pdo_sqlite`
  precisa estar habilitado no CLI.
