"""Sidecar Seed-VC V2 do fishDub: conversão de timbre (STS) em servidor
dedicado com venv própria (engines/seed-vc/.venv, instalado por
`php artisan fish:engines --install=seed-vc`).

Contrato idêntico ao ai-runner — /healthz, /models/status|load|unload e /sts
— para o PHP reaproveitar o LocalModelManager apontando a baseUrl para a
porta 8766. O modelo V2 (AR + CFM + ASTRAL-quantization) é carregado uma
única vez e fica residente; na primeira carga os checkpoints são baixados
automaticamente do Hugging Face (Plachta/Seed-VC).

Boot: `php artisan fish:seedvc` (composer seedvc).
"""

import json
import os
import sys
import threading
import time
from pathlib import Path

from fastapi import FastAPI, HTTPException
from pydantic import BaseModel

# Raiz do clone do seed-vc: env (artisan) → convenção engines/seed-vc ao lado
# do projeto. A config hydra (configs/v2/vc_wrapper.yaml) e os imports de
# modules/ são relativos à raiz do clone.
SEED_VC_HOME = os.environ.get(
    "FISHDUB_SEED_VC_HOME",
    str(Path(__file__).resolve().parents[2] / "engines" / "seed-vc"),
)

if not os.path.isdir(SEED_VC_HOME):
    raise SystemExit(
        "Seed-VC não instalado em "
        f"{SEED_VC_HOME} — rode: php artisan fish:engines --install=seed-vc"
    )

os.chdir(SEED_VC_HOME)
sys.path.insert(0, SEED_VC_HOME)

# Checkpoints dentro do clone (mesma convenção do inference.py do upstream)
os.environ.setdefault(
    "HF_HUB_CACHE", os.path.join(SEED_VC_HOME, "checkpoints", "hf_cache")
)
if os.environ.get("FISHDUB_HF_TOKEN"):
    os.environ.setdefault("HF_TOKEN", os.environ["FISHDUB_HF_TOKEN"])

ENGINE = "seed_vc"

app = FastAPI(title="fishDub seed-vc sidecar")

# Estado do modelo residente (registry de engine única, mesma semântica de
# status/refs do ai-runner)
STATE = {"status": "idle", "model": None, "roles": set(), "error": None}
STATE_LOCK = threading.Lock()
LOAD_LOCK = threading.Lock()


def resolve_device() -> str:
    if os.environ.get("FISHDUB_SEEDVC_DEVICE") in ("cuda", "cpu"):
        return os.environ["FISHDUB_SEEDVC_DEVICE"]
    from gpu_policy import primary_device

    return primary_device()


def resolve_dtype():
    import torch

    return torch.float16 if resolve_device() == "cuda" else torch.float32


def load_model():
    """Carrega o wrapper V2 (hydra instantiate + checkpoints da HF)."""
    import torch
    import yaml
    from hydra.utils import instantiate
    from omegaconf import DictConfig

    with open(
        os.path.join(SEED_VC_HOME, "configs", "v2", "vc_wrapper.yaml"),
        "r",
        encoding="utf-8",
    ) as handle:
        cfg = DictConfig(yaml.safe_load(handle))

    device = torch.device(resolve_device())
    dtype = resolve_dtype()

    wrapper = instantiate(cfg)
    wrapper.load_checkpoints()  # None/None → auto-download do Hugging Face
    wrapper.to(device)
    wrapper.eval()
    wrapper.setup_ar_caches(max_batch_size=1, max_seq_len=4096, dtype=dtype, device=device)

    return wrapper


def acquire(role: str):
    """Garante o modelo carregado e referenciado pelo papel (tts|sts)."""
    needs_load = False
    with STATE_LOCK:
        if STATE["status"] == "ready":
            STATE["roles"].add(role)
            return STATE["model"]
        if STATE["status"] == "loading":
            STATE["roles"].add(role)
        else:  # idle | error
            STATE["status"] = "loading"
            STATE["error"] = None
            STATE["roles"] = {role}
            needs_load = True

    if needs_load:
        try:
            with LOAD_LOCK:
                model = load_model()
        except Exception as exc:  # noqa: BLE001
            with STATE_LOCK:
                STATE["status"] = "error"
                STATE["error"] = str(exc)[:500]
                STATE["roles"] = set()
            raise

        with STATE_LOCK:
            STATE["model"] = model
            STATE["status"] = "ready"

    # loading: espera quem está carregando terminar (≤15 min p/ 1º download)
    deadline = time.time() + 900
    while time.time() < deadline:
        with STATE_LOCK:
            if STATE["status"] == "ready":
                return STATE["model"]
            if STATE["status"] == "error":
                raise RuntimeError(STATE["error"] or "modelo em estado de erro")
        time.sleep(0.5)

    raise RuntimeError("timeout esperando o load do Seed-VC")


class LoadRequest(BaseModel):
    engine: str = ENGINE
    role: str = "sts"


class UnloadRequest(BaseModel):
    engine: str
    role: str


class StsRequest(BaseModel):
    audio_path: str
    reference_path: str
    out_path: str
    # Qualidade (distorção do original — pedido do dono, 16/11/2026):
    # - mais passadas de difusão (25 → 40) reconstrói o mel com menos
    #   artefato "aquoso";
    # - amostragem do AR nos defaults do upstream (top_p 0.9/temp 1.0 do
    #   app antigo eram mais aleatórios que o oficial 0.7/0.7/1.5);
    # - stream_output DEVE ficar True: o wrapper do upstream SÓ entrega
    #   áudio via yield quando True (o docstring dele diz que False
    #   "retorna o array completo", mas é falso — sem yield o generator
    #   termina vazio e o /sts devolve 'não devolveu áudio')
    diffusion_steps: int = 40
    length_adjust: float = 1.0
    similarity_cfg_rate: float = 0.7
    intelligibility_cfg_rate: float = 0.7  # upstream assina com typo; enviado por clareza
    top_p: float = 0.7
    temperature: float = 0.7
    repetition_penalty: float = 1.5
    stream_output: bool = True


@app.get("/healthz")
def healthz():
    return {"ok": True, "device": resolve_device(), "engine": ENGINE}


@app.get("/models/status")
def models_status():
    with STATE_LOCK:
        return {
            ENGINE: {
                "status": STATE["status"],
                "roles": sorted(STATE["roles"]),
                "error": STATE["error"],
            }
        }


@app.post("/models/load", status_code=202)
def models_load(request: LoadRequest):
    if request.engine != ENGINE:
        raise HTTPException(status_code=404, detail=f"engine desconhecida: {request.engine}")

    def run():
        try:
            # acquire() já serializa cargas com LOAD_LOCK — envolver aqui
            # com o mesmo Lock daria deadlock (threading.Lock não é reentrante)
            acquire(request.role)
        except Exception:  # noqa: BLE001
            pass  # o erro fica no status da engine (STATE.error)

    threading.Thread(target=run, daemon=True).start()
    return {"status": "loading", "engine": ENGINE, "role": request.role}


@app.post("/models/unload")
def models_unload(request: UnloadRequest):
    if request.engine != ENGINE:
        raise HTTPException(status_code=404, detail=f"engine desconhecida: {request.engine}")

    with STATE_LOCK:
        STATE["roles"].discard(request.role)
        if not STATE["roles"] and STATE["status"] in ("ready", "error"):
            STATE["model"] = None
            STATE["status"] = "idle"
            try:
                import torch

                if torch.cuda.is_available():
                    torch.cuda.empty_cache()
            except Exception:  # noqa: BLE001
                pass

        return {
            ENGINE: {
                "status": STATE["status"],
                "roles": sorted(STATE["roles"]),
                "error": STATE["error"],
            }
        }


@app.post("/sts")
def sts(request: StsRequest):
    """Converte o timbre do áudio para a voz de referência (Seed-VC V2)."""
    with STATE_LOCK:
        if STATE["status"] == "error":
            raise HTTPException(
                status_code=500, detail=STATE["error"] or "modelo em estado de erro"
            )

    try:
        import soundfile as sf
        import torch

        device = torch.device(resolve_device())
        model = acquire("sts")

        generator = model.convert_voice_with_streaming(
            source_audio_path=request.audio_path,
            target_audio_path=request.reference_path,
            diffusion_steps=request.diffusion_steps,
            length_adjust=request.length_adjust,
            # kwarg com o typo do upstream — assinatura oficial do V2
            intelligebility_cfg_rate=request.intelligibility_cfg_rate,
            similarity_cfg_rate=request.similarity_cfg_rate,
            top_p=request.top_p,
            temperature=request.temperature,
            repetition_penalty=request.repetition_penalty,
            convert_style=False,
            anonymization_only=False,
            device=device,
            dtype=resolve_dtype(),
            stream_output=request.stream_output,
        )

        full_audio = None
        for _, chunk_full in generator:
            full_audio = chunk_full

        if full_audio is None:
            raise RuntimeError("Seed-VC não devolveu áudio.")

        sample_rate, audio = full_audio
        os.makedirs(os.path.dirname(request.out_path) or ".", exist_ok=True)
        sf.write(request.out_path, audio, sample_rate)

        duration = round(len(audio) / sample_rate, 3)
        return {
            "out_path": request.out_path,
            "sample_rate": int(sample_rate),
            "duration": duration,
        }
    except HTTPException:
        raise
    except Exception as exc:  # noqa: BLE001
        raise HTTPException(status_code=500, detail=str(exc)[:500]) from exc


if __name__ == "__main__":
    import uvicorn

    uvicorn.run(
        app,
        host=os.environ.get("FISHDUB_SEEDVC_HOST", "127.0.0.1"),
        port=int(os.environ.get("FISHDUB_SEEDVC_PORT", "8766")),
    )
