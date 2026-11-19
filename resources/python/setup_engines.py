"""Instalação dos motores locais adicionais do fishDub — Fish Speech (TTS,
pesos CC-BY-NC-SA, uso pessoal), Seed-VC V2 (STS) e OmniVoice (TTS, k2-fsa).
Cada motor ganha pasta própria em engines/ + venv dedicada, para não
conflitar com os pins da venv principal (.venv-fishdub, fixada em torch 2.6
pelo Chatterbox; o OmniVoice ainda exige transformers>=5.3, incompatível
com o qwen-tts da venv principal).

Uso (via artisan, com o python da venv principal):
  php artisan fish:engines --install=fish-speech [--weights=v1|v2|both]
  php artisan fish:engines --install=seed-vc
  php artisan fish:engines --install=omnivoice
"""

import argparse
import json
import os
import shutil
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
ENGINES = ROOT / "engines"

FISH_SPEECH_REPO = "https://github.com/fishaudio/fish-speech"
SEED_VC_REPO = "https://github.com/plachtaa/seed-vc"

# Revisões pinadas: o HEAD upstream muda de estrutura sem aviso (o fish-speech
# perdeu o pyproject.toml da raiz e quebrou o `pip install -e .`). Estas são
# as revisões validadas na máquina de dev (clones em engines/).
FISH_SPEECH_REVISION = "befe4001745417f8c42131739d862b8a6fdbd15a"
SEED_VC_REVISION = "51383efd921027683c89e5348211d93ff12ac2a8"

# repo HF → diretório local (dentro do clone, convenção do api_server).
# v1: o repo foi renomeado upstream (openaudio-s1-mini → s1-mini; o nome
# antigo redireciona). O modelo é GATED "auto": o download exige aceitar a
# licença em huggingface.co/fishaudio/s1-mini com a conta do token.
# O diretório local mantém o nome antigo — convenção do config fishdub.
FISH_SPEECH_WEIGHTS = {
    "v1": ("fishaudio/s1-mini", "checkpoints/openaudio-s1-mini"),
    "v2": ("fishaudio/s2-pro", "checkpoints/s2-pro"),
}


def log(message: str) -> None:
    print(f"[setup_engines] {message}", flush=True)


def run(cmd, cwd=None, env=None) -> int:
    log("$ " + " ".join(str(part) for part in cmd))
    return subprocess.run([str(part) for part in cmd], cwd=str(cwd) if cwd else None, env=env).returncode


def venv_python(home: Path) -> Path:
    return home / ".venv" / ("Scripts/python.exe" if os.name == "nt" else "bin/python")


def pip_install(python: Path, *args, cwd: Path = None) -> int:
    return run([python, "-m", "pip", "install", *args], cwd=cwd)


def load_profile() -> dict:
    path = os.environ.get("FISHDUB_ENV_PROFILE") or ROOT / "storage/app/env-profile.json"
    try:
        with open(path, "r", encoding="utf-8") as handle:
            return json.load(handle)
    except Exception:  # noqa: BLE001
        return {}


def torch_index() -> str:
    """Índice do wheel CUDA do perfil detectado (fallback: PyPI CPU/CUDA padrão)."""
    wheel = load_profile().get("torch_wheel")
    if wheel in ("cu124", "cu126", "cu128"):
        return f"https://download.pytorch.org/whl/{wheel}"
    return None


def ensure_venv(home: Path, python_exe: str = sys.executable) -> Path:
    target = venv_python(home)
    if target.is_file():
        return target

    log(f"Criando venv em {home / '.venv'}")
    if run([python_exe, "-m", "venv", ".venv"], cwd=home) != 0:
        raise SystemExit("ERRO: falha ao criar a venv.")
    pip_install(target, "--upgrade", "pip")
    return target


def clone(repo: str, home: Path, revision: str = None) -> None:
    """Clona `repo` fixado em `revision` (SHA). O HEAD upstream muda de
    estrutura sem aviso e quebra os passos seguintes; pasta SEM .git (resto
    de tentativa interrompida) é limpa e reclonada — o .venv é preservado
    para não rebaixar o torch."""
    git_dir = home / ".git"
    if git_dir.is_dir():
        log(f"{home.name} já clonado (revisão pinada) — ignorando")
        return

    if home.is_dir():
        log(f"{home.name} sem clone válido — limpando (o .venv é preservado)")
        for child in home.iterdir():
            if child.name == ".venv":
                continue
            if child.is_dir():
                shutil.rmtree(child, ignore_errors=True)
            else:
                child.unlink(missing_ok=True)
    home.mkdir(parents=True, exist_ok=True)

    if revision:
        if run(["git", "init"], cwd=home) != 0:
            raise SystemExit("ERRO: falha ao iniciar o repositório (git está no PATH?)")
        if run(["git", "remote", "add", "origin", repo], cwd=home) != 0:
            raise SystemExit("ERRO: falha ao configurar o remoto do clone.")
        if run(["git", "fetch", "--depth", "1", "origin", revision], cwd=home) != 0:
            raise SystemExit(f"ERRO: falha ao baixar a revisão {revision[:8]} de {repo} (git está no PATH?)")
        if run(["git", "checkout", "FETCH_HEAD"], cwd=home) != 0:
            raise SystemExit("ERRO: falha ao aplicar a revisão do clone.")
    else:
        if run(["git", "clone", "--depth", "1", repo, "."], cwd=home) != 0:
            raise SystemExit(f"ERRO: falha ao clonar {repo} (git está no PATH?)")


def download_weights(python: Path, repo_id: str, local_dir: str, cwd: Path) -> None:
    env = os.environ.copy()
    token = env.get("FISHDUB_HF_TOKEN") or load_profile().get("hf_token")
    if token:
        env.setdefault("HF_TOKEN", token)

    script = (
        "from huggingface_hub import snapshot_download;"
        f"snapshot_download('{repo_id}', local_dir=r'{local_dir}')"
    )
    if run([python, "-c", script], cwd=cwd, env=env) != 0:
        # 401 em modelo gated: o token é válido, mas os termos da licença
        # ainda não foram aceitos com a conta dele — erro mais comum e que
        # o próprio usuário resolve no site, sem tocar no app.
        log(
            f"ERRO: falha ao baixar os pesos {repo_id}. Se o log acima mostra "
            f"401/Unauthorized, o modelo exige aceitar a licença: acesse "
            f"https://huggingface.co/{repo_id} logado com a conta que gerou o "
            "token, clique em concordar com os termos e rode a instalação "
            "novamente."
        )
        raise SystemExit(f"ERRO: falha ao baixar os pesos {repo_id}.")


def patch_fish_speech_tokenizer(home: Path) -> None:
    """O main do fish-speech não carrega checkpoints com layout de tokenizer
    tiktoken (s1-mini: AutoTokenizer falha no config `dual_ar` — issue #1266
    upstream, fechada sem correção). Injeta o fallback tiktoken no pós-clone;
    idempotente pelo marcador interno."""
    target = home / "fish_speech" / "tokenizer.py"
    if not target.is_file():
        log("AVISO: fish_speech/tokenizer.py não encontrado — patch ignorado.")
        return

    content = target.read_text(encoding="utf-8")
    if "FISHDUB_TIKTOKEN_FALLBACK" in content:
        return

    fallback_file = Path(__file__).resolve().parent / "fish-speech-fallback-tokenizer.py"
    marker = "class FishTokenizer:"
    hook = "        self._tokenizer = AutoTokenizer.from_pretrained(model_path)"
    if marker not in content or hook not in content:
        log("AVISO: tokenizer.py do upstream mudou — patch de fallback NÃO aplicado.")
        return

    content = content.replace(marker, fallback_file.read_text(encoding="utf-8") + "\n\n" + marker, 1)
    content = content.replace(
        hook,
        "        try:\n"
        "            self._tokenizer = AutoTokenizer.from_pretrained(model_path)\n"
        "        except Exception:\n"
        "            # FISHDUB PATCH: s1-mini não tem layout de tokenizer HF\n"
        "            self._tokenizer = _FishTiktokenFallback(model_path)",
        1,
    )
    target.write_text(content, encoding="utf-8")
    log("Patch de tokenizer aplicado (fallback tiktoken para s1-mini).")


def install_fish_speech(weights: str) -> None:
    home = ENGINES / "fish-speech"
    clone(FISH_SPEECH_REPO, home, revision=FISH_SPEECH_REVISION)
    patch_fish_speech_tokenizer(home)

    python = ensure_venv(home)

    # O fish-speech fixa torch==2.8.0 (pyproject) — CUDA do perfil quando
    # disponível para o wheel, senão o build padrão do PyPI.
    torch_cmd = ["torch==2.8.0", "torchaudio==2.8.0"]
    index = torch_index()
    attempts = [
        [*torch_cmd, "--index-url", index] if index else torch_cmd,
        torch_cmd,
    ]
    for attempt in attempts:
        if pip_install(python, *attempt) == 0:
            break
    else:
        raise SystemExit("ERRO: falha ao instalar torch na venv do fish-speech.")

    if pip_install(python, "-e", ".", cwd=home) != 0:
        raise SystemExit("ERRO: falha ao instalar as dependências do fish-speech.")

    targets = ["v1", "v2"] if weights == "both" else [weights]
    for version in targets:
        repo_id, local_dir = FISH_SPEECH_WEIGHTS[version]
        log(f"Baixando pesos {repo_id} ({local_dir})")
        download_weights(python, repo_id, local_dir, cwd=home)

    log("Fish Speech pronto. Suba com: php artisan fish:fishspeech --weights=v1")


def install_seed_vc() -> None:
    home = ENGINES / "seed-vc"
    clone(SEED_VC_REPO, home, revision=SEED_VC_REVISION)

    python = ensure_venv(home)

    # Mesmo trio CUDA validado na venv principal (torch 2.6 + cu126)
    wheel = load_profile().get("torch_wheel")
    trio = ["torch==2.6.0", "torchaudio==2.6.0", "torchvision==0.21.0"]
    attempts = [[*trio, "--index-url", f"https://download.pytorch.org/whl/{wheel}"]] if wheel in ("cu124", "cu126", "cu128") else []
    attempts.append(trio)
    for attempt in attempts:
        if pip_install(python, *attempt) == 0:
            break
    else:
        raise SystemExit("ERRO: falha ao instalar torch na venv do seed-vc.")

    deps = [
        "numpy==1.26.4",
        "transformers==4.46.3",
        "librosa==0.10.2",
        "soundfile==0.12.1",
        "pydub==0.25.1",
        "munch==4.0.0",
        "einops==0.8.0",
        "hydra-core==1.3.2",
        "omegaconf",
        "pyyaml",
        "scipy==1.13.1",
        "huggingface-hub>=0.28.1",
        "fastapi>=0.115",
        "uvicorn[standard]>=0.30",
        # Medidor de semelhança do Voice Lab (voice_similarity.py — CPU)
        "speechbrain>=1.0,<2.0",
    ]
    if pip_install(python, *deps) != 0:
        raise SystemExit("ERRO: falha ao instalar as dependências do seed-vc.")

    # descript-audio-codec (import dac) — se a resolução travar, sem deps
    if pip_install(python, "descript-audio-codec==1.0.0") != 0:
        log("descript-audio-codec falhou com deps — tentando --no-deps")
        if pip_install(python, "descript-audio-codec==1.0.0", "--no-deps") != 0:
            raise SystemExit("ERRO: falha ao instalar descript-audio-codec.")

    log("Seed-VC pronto (checkpoints baixam do HF na primeira carga).")
    log("Suba com: php artisan fish:seedvc")


def install_omnivoice() -> None:
    home = ENGINES / "omnivoice"
    home.mkdir(parents=True, exist_ok=True)

    python = ensure_venv(home)

    # Mesmo trio CUDA validado na venv principal (torch 2.6 + cu126)
    wheel = load_profile().get("torch_wheel")
    trio = ["torch==2.6.0", "torchaudio==2.6.0", "torchvision==0.21.0"]
    attempts = [[*trio, "--index-url", f"https://download.pytorch.org/whl/{wheel}"]] if wheel in ("cu124", "cu126", "cu128") else []
    attempts.append(trio)
    for attempt in attempts:
        if pip_install(python, *attempt) == 0:
            break
    else:
        raise SystemExit("ERRO: falha ao instalar torch na venv do omnivoice.")

    deps = [
        "omnivoice",
        "fastapi>=0.115",
        "uvicorn[standard]>=0.30",
    ]
    if pip_install(python, *deps) != 0:
        raise SystemExit("ERRO: falha ao instalar as dependências do omnivoice.")

    log("OmniVoice pronto (pesos baixam do HF na primeira carga).")
    log("Suba com: php artisan fish:omnivoice")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--install", choices=["fish-speech", "seed-vc", "omnivoice"])
    parser.add_argument("--weights", default="v1", choices=["v1", "v2", "both"])
    args = parser.parse_args()

    ENGINES.mkdir(parents=True, exist_ok=True)

    if args.install == "fish-speech":
        install_fish_speech(args.weights)
    elif args.install == "seed-vc":
        install_seed_vc()
    elif args.install == "omnivoice":
        install_omnivoice()
    else:
        parser.print_help()

    return 0


if __name__ == "__main__":
    sys.exit(main())
