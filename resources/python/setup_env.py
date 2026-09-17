"""Detecta o hardware de IA do fishDub e prepara a venv dedicada.

Perfis:
  cuda — GPU NVIDIA com driver CUDA >= 12.4 (torch cu124/cu126, onnxruntime-gpu)
  dml  — GPU AMD/Intel (DirectML) no Windows: torch CPU + onnxruntime-directml
  cpu  — sem GPU utilizável

Uso:
  python resources/python/setup_env.py             # só detecta e grava o perfil
  python resources/python/setup_env.py --install   # cria .venv-fishdub e instala
  python resources/python/setup_env.py --json      # saída JSON

O perfil fica em storage/app/env-profile.json e é consumido pelo --device auto
do audio-split.py (env FISHDUB_ENV_PROFILE) e pelo comando `php artisan fish:env`.
"""

import argparse
import json
import os
import platform
import re
import subprocess
import sys
from datetime import datetime, timezone
from pathlib import Path

PROJECT_ROOT = Path(__file__).resolve().parents[2]
PROFILE_PATH = PROJECT_ROOT / "storage" / "app" / "env-profile.json"
VENV_DIR = PROJECT_ROOT / ".venv-fishdub"
IS_WINDOWS = platform.system() == "Windows"

# Dispositivo final POR componente em cada perfil (roteiro §13:
# WhisperX e Demucs não suportam DirectML; ONNX separator sim).
DEVICE_HINTS = {
    "cuda": {"whisperx": "cuda", "demucs": "cuda", "onnx": "cuda", "chatterbox": "cuda"},
    "dml": {"whisperx": "cpu", "demucs": "cpu", "onnx": "dml", "chatterbox": "cpu"},
    "cpu": {"whisperx": "cpu", "demucs": "cpu", "onnx": "cpu", "chatterbox": "cpu"},
}


def run(cmd, timeout=30):
    """Roda um comando e devolve (ok, stdout)."""
    try:
        result = subprocess.run(
            cmd, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True, timeout=timeout
        )
        return result.returncode == 0, result.stdout or ""
    except (OSError, subprocess.TimeoutExpired):
        return False, ""


def detect_gpu():
    """Detecta GPU/CUDA e devolve um dict de detecção."""
    ok, header = run(["nvidia-smi"])
    if ok:
        _, name_out = run(["nvidia-smi", "--query-gpu=name", "--format=csv,noheader"])
        gpu_name = name_out.strip().splitlines()[0].strip() if name_out.strip() else "NVIDIA GPU"
        _, vram_out = run(["nvidia-smi", "--query-gpu=memory.total", "--format=csv,noheader,nounits"])
        try:
            vram_mb = int(float(vram_out.strip().splitlines()[0]))
        except (ValueError, IndexError):
            vram_mb = None

        # drivers antigos: "CUDA Version: 12.4"; drivers novos (série 6xx):
        # "CUDA UMD Version: 13.3"
        match = re.search(r"CUDA(?:\s+UMD)?\s+Version:\s*(\d+)\.(\d+)", header)
        if match:
            major, minor = int(match.group(1)), int(match.group(2))
            if (major, minor) >= (12, 4):
                wheel = "cu126" if (major, minor) >= (12, 6) else "cu124"
                return {
                    "profile": "cuda",
                    "gpu_vendor": "nvidia",
                    "gpu_name": gpu_name,
                    "cuda_version": f"{major}.{minor}",
                    "torch_wheel": wheel,
                    "vram_mb": vram_mb,
                }
            # driver NVIDIA sem CUDA 12.4+: cai para DirectML (ONNX) com aviso
        adapters = list_windows_adapters()
        if adapters or ok:
            return {
                "profile": "dml",
                "gpu_vendor": "nvidia",
                "gpu_name": gpu_name,
                "cuda_version": match.group(0).split(":")[1].strip() if match else None,
                "torch_wheel": None,
                "vram_mb": vram_mb,
            }

    if IS_WINDOWS:
        adapters = list_windows_adapters()
        if adapters:
            vendor = "amd" if any("amd" in a.lower() or "radeon" in a.lower() for a in adapters) else "intel"
            return {
                "profile": "dml",
                "gpu_vendor": vendor,
                "gpu_name": adapters[0],
                "cuda_version": None,
                "torch_wheel": None,
                "vram_mb": None,
            }

    return {"profile": "cpu", "gpu_vendor": "none", "gpu_name": None, "cuda_version": None, "torch_wheel": None, "vram_mb": None}


def list_windows_adapters():
    """Adaptadores de vídeo via wmic (fallback PowerShell)."""
    _, out = run(["wmic", "path", "win32_VideoController", "get", "name"])
    if not out.strip():
        _, out = run([
            "powershell", "-NoProfile", "-Command",
            "(Get-CimInstance Win32_VideoController).Name",
        ])
    names = [line.strip() for line in out.splitlines() if line.strip()]
    return [n for n in names if n.lower() != "name"]


def detect_ram_mb():
    if IS_WINDOWS:
        _, out = run(["wmic", "ComputerSystem", "get", "TotalPhysicalMemory"])
        try:
            return int(int(out.strip().splitlines()[-1]) / 1048576)
        except (ValueError, IndexError):
            return None
    try:
        with open("/proc/meminfo", encoding="ascii") as handle:
            for line in handle:
                if line.startswith("MemTotal:"):
                    return int(int(line.split()[1]) / 1024)
    except OSError:
        pass
    return None


def venv_python_rel():
    return ".venv-fishdub/Scripts/python.exe" if IS_WINDOWS else ".venv-fishdub/bin/python"


def build_profile():
    detection = detect_gpu()
    ram_mb = detect_ram_mb()
    profile = {
        "profile": detection["profile"],
        "gpu_vendor": detection["gpu_vendor"],
        "gpu_name": detection["gpu_name"],
        "cuda_version": detection["cuda_version"],
        "torch_wheel": detection["torch_wheel"],
        "vram_mb": detection["vram_mb"],
        "ram_mb": ram_mb,
        "python": venv_python_rel(),
        "device_hint": DEVICE_HINTS[detection["profile"]],
        "updated_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
    }
    return profile


def write_profile(profile):
    PROFILE_PATH.parent.mkdir(parents=True, exist_ok=True)
    PROFILE_PATH.write_text(json.dumps(profile, indent=2, ensure_ascii=False), encoding="utf-8")


def filtered_base_requirements():
    """requirements-base.txt sem torch/torchaudio/onnxruntime (ficam a cargo do overlay)."""
    base = Path(__file__).parent / "requirements-base.txt"
    skip = re.compile(r"^(torch|torchaudio|onnxruntime|onnxruntime-gpu|onnxruntime-directml)==")
    lines = [line for line in base.read_text(encoding="utf-8").splitlines() if not skip.match(line.strip())]
    return lines


def install(profile, log):
    venv_python = VENV_DIR / ("Scripts/python.exe" if IS_WINDOWS else "bin/python")

    if not venv_python.exists():
        log(f"Criando venv em {VENV_DIR} ...")
        ok, out = run([sys.executable, "-m", "venv", str(VENV_DIR)], timeout=600)
        if not ok:
            print("ERRO: falha ao criar a venv.", file=sys.stderr)
            sys.exit(2)
    else:
        log("Venv existente reutilizada.")

    log("Atualizando pip da venv ...")
    subprocess.run([str(venv_python), "-m", "pip", "install", "--upgrade", "pip"])

    # Overlay do perfil — no cuda, o sufixo E o índice +cu124 do arquivo são
    # trocados pelo wheel detectado (cu124/cu126): cada build torch vive no
    # seu próprio índice em download.pytorch.org.
    overlay = Path(__file__).parent / f"requirements-{profile['profile']}.txt"
    overlay_content = overlay.read_text(encoding="utf-8")
    if profile["profile"] == "cuda" and profile.get("torch_wheel"):
        wheel = profile["torch_wheel"]
        overlay_content = overlay_content.replace("/whl/cu124", f"/whl/{wheel}")
        overlay_content = overlay_content.replace("+cu124", f"+{wheel}")

    tmp_overlay = VENV_DIR / ".requirements-overlay.txt"
    tmp_overlay.write_text(overlay_content, encoding="utf-8")

    # 1) base sem torch/onnxruntime  2) overlay do perfil
    # 3) ai-runner (o resolver do chatterbox pode rebaixar o torch) —
    #    4) overlay de novo no final restaura o wheel do perfil
    tmp = VENV_DIR / ".requirements-base-filtered.txt"
    tmp.write_text("\n".join(filtered_base_requirements()) + "\n", encoding="utf-8")

    ai_runner = Path(__file__).parent / "ai_runner" / "requirements.txt"
    steps = [(tmp, "base"), (tmp_overlay, "overlay")]
    if ai_runner.exists():
        steps.append((ai_runner, "ai-runner"))
        steps.append((tmp_overlay, "overlay (restaura torch do perfil)"))

    for requirements, label in steps:
        log(f"Instalando {label} ({requirements.name}) ...")
        result = subprocess.run(
            [str(venv_python), "-m", "pip", "install", "-r", str(requirements)],
            cwd=str(PROJECT_ROOT),
        )
        if result.returncode != 0:
            print(f"ERRO: pip falhou em {requirements.name}.", file=sys.stderr)
            sys.exit(2)

    log("pip check ...")
    subprocess.run([str(venv_python), "-m", "pip", "check"])

    # Verificação funcional
    check_cuda = subprocess.run(
        [str(venv_python), "-c", "import torch; print(torch.cuda.is_available())"],
        stdout=subprocess.PIPE, text=True,
    )
    log(f"torch.cuda.is_available() = {check_cuda.stdout.strip()}")

    check_providers = subprocess.run(
        [str(venv_python), "-c", "import onnxruntime as o; print(','.join(o.get_available_providers()))"],
        stdout=subprocess.PIPE, text=True,
    )
    log(f"onnxruntime providers = {check_providers.stdout.strip()}")

    if profile["profile"] == "cuda" and check_cuda.stdout.strip() != "True":
        print("AVISO: perfil cuda mas torch sem CUDA disponível — reinstale o overlay requirements-cuda.txt.", file=sys.stderr)


def report(profile):
    lines = [
        "=" * 60,
        "fishDub — ambiente de IA",
        "=" * 60,
        f"Perfil:       {profile['profile'].upper()}",
        f"GPU:          {profile['gpu_name'] or '(nenhuma detectada)'} (vendor: {profile['gpu_vendor']})",
        f"CUDA:         {profile['cuda_version'] or '—'}",
        f"Wheel torch:  {profile['torch_wheel'] or '—'}",
        f"VRAM:         {profile['vram_mb']} MB" if profile["vram_mb"] else "VRAM:         —",
        f"RAM:          {profile['ram_mb']} MB" if profile["ram_mb"] else "RAM:          —",
        f"Device hints: {json.dumps(profile['device_hint'])}",
        f"Venv:         {VENV_DIR} ({'existe' if VENV_DIR.exists() else 'não criada — use --install'})",
        f"Perfil salvo: {PROFILE_PATH}",
        "=" * 60,
    ]
    print("\n".join(lines))


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--install", action="store_true", help="cria a venv e instala o perfil detectado")
    parser.add_argument("--json", action="store_true", help="saída em JSON")
    args = parser.parse_args()

    profile = build_profile()
    write_profile(profile)

    if args.install:
        install(profile, lambda msg: print(msg))

    if args.json:
        print(json.dumps(profile, ensure_ascii=False))
    else:
        report(profile)
        if args.install:
            print(f"\nPróximo passo: aponte FISHDUB_PYTHON no .env para:")
            print(f"  {(PROJECT_ROOT / venv_python_rel())}")


if __name__ == "__main__":
    main()
