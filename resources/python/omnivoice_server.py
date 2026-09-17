"""Sidecar OmniVoice (k2-fsa) do fishDub: TTS zero-shot multilíngue (600+
idiomas) com clonagem por clipe de referência e voice design por atributos,
em servidor dedicado com venv própria (engines/omnivoice/.venv, instalado
por `php artisan fish:engines --install=omnivoice`).

Por que sidecar próprio (e não o ai-runner): o omnivoice exige
transformers>=5.3, enquanto o qwen-tts pinna transformers==4.57.3 — versões
incompatíveis na mesma venv. Mesmo padrão do Seed-VC: contrato idêntico ao
ai-runner (/healthz, /models/status|load|unload, /tts, /voice-design) para
o PHP reaproveitar o LocalModelManager apontando a baseUrl para a porta
8767. Os pesos baixam do Hugging Face na primeira carga.

Boot: `php artisan fish:omnivoice` (composer omnivoice).
"""

import os
import threading
import time
from pathlib import Path

from fastapi import FastAPI, HTTPException
from pydantic import BaseModel

# Venv dedicada em engines/omnivoice (ao lado do projeto). O HF cache fica
# dentro dela para não misturar com o cache da venv principal.
OMNIVOICE_HOME = os.environ.get(
    "FISHDUB_OMNIVOICE_HOME",
    str(Path(__file__).resolve().parents[2] / "engines" / "omnivoice"),
)

if not os.path.isdir(OMNIVOICE_HOME):
    raise SystemExit(
        "OmniVoice não instalado em "
        f"{OMNIVOICE_HOME} — rode: php artisan fish:engines --install=omnivoice"
    )

os.environ.setdefault(
    "HF_HUB_CACHE", os.path.join(OMNIVOICE_HOME, "checkpoints", "hf_cache")
)
if os.environ.get("FISHDUB_HF_TOKEN"):
    os.environ.setdefault("HF_TOKEN", os.environ["FISHDUB_HF_TOKEN"])

OMNIVOICE_MODEL = os.environ.get("FISHDUB_OMNIVOICE_MODEL", "k2-fsa/OmniVoice")
ENGINE = "omnivoice"

app = FastAPI(title="fishDub omnivoice sidecar")

# Estado do modelo residente (registry de engine única, mesma semântica de
# status/refs do ai-runner)
STATE = {"status": "idle", "model": None, "roles": set(), "error": None}
STATE_LOCK = threading.Lock()
LOAD_LOCK = threading.Lock()


def resolve_device() -> str:
    if os.environ.get("FISHDUB_OMNIVOICE_DEVICE") in ("cuda", "cpu"):
        return os.environ["FISHDUB_OMNIVOICE_DEVICE"]
    from gpu_policy import primary_device

    return primary_device()


def _cuda_context_corrupted(exc: BaseException) -> bool:
    """Device-side assert envenena o contexto CUDA do processo INTEIRO —
    só um processo novo limpa o estado (mesma política do ai-runner)."""
    return "device-side assert" in str(exc)


def _schedule_restart():
    """Encerra o sidecar para o início automático (LocalServerSupervisor do
    PHP) subir um processo limpo — apaga o marcador de boot antes de sair."""
    from pathlib import Path

    try:
        marker = Path(__file__).resolve().parents[2] / "storage" / "app" / "local-engines" / "omnivoice.boot"
        marker.unlink(missing_ok=True)
    except Exception:  # noqa: BLE001
        pass
    threading.Timer(1.0, os._exit, (1,)).start()


def load_model():
    import torch
    from gpu_policy import bf16_on
    from omnivoice import OmniVoice

    device = resolve_device()
    # accelerate aceita "cuda:N"/"cpu"; normaliza 'cuda' genérico → cuda:0
    if device.startswith("cuda") and ":" not in device:
        device = f"{device}:0"
    kwargs = {}
    if device.startswith("cuda"):
        # fp16 ESTOURA os logits de modelos diffusion (lição do qwen3, NaN →
        # device-side assert). bf16 tem a faixa do fp32 (Ampere+); sem
        # suporte a bf16 cai no fp32. Override: FISHDUB_OMNIVOICE_DTYPE.
        index = int(device.split(":", 1)[1])
        override = os.environ.get("FISHDUB_OMNIVOICE_DTYPE", "").strip().lower()
        if override in ("float16", "fp16", "bfloat16", "bf16", "float32", "fp32"):
            dtype = {"float16": torch.float16, "fp16": torch.float16,
                     "bfloat16": torch.bfloat16, "bf16": torch.bfloat16,
                     "float32": torch.float32, "fp32": torch.float32}[override]
        elif bf16_on(index):
            dtype = torch.bfloat16
        else:
            dtype = torch.float32
        kwargs = {"dtype": dtype}

    return OmniVoice.from_pretrained(OMNIVOICE_MODEL, device_map=device, **kwargs)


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
            if _cuda_context_corrupted(exc):
                _schedule_restart()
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

    raise RuntimeError("timeout esperando o load do OmniVoice")


class LoadRequest(BaseModel):
    engine: str = ENGINE
    role: str = "tts"


class UnloadRequest(BaseModel):
    engine: str
    role: str


class TtsRequest(BaseModel):
    engine: str = ENGINE
    text: str
    language: str = "pt"
    reference_path: str
    out_path: str
    # Transcrição do clipe de referência (ICL). Sem ela o Whisper embutido
    # do próprio modelo transcreve a referência (baixa na 1ª utilização).
    ref_text: str | None = None


class VoiceDesignRequest(BaseModel):
    text: str
    instruct: str
    language: str = "Auto"
    out_path: str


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


@app.post("/tts")
def tts(request: TtsRequest):
    """Clonagem zero-shot: gera o texto com o timbre do clipe de referência."""
    if request.engine != ENGINE:
        raise HTTPException(status_code=404, detail=f"engine desconhecida: {request.engine}")

    with STATE_LOCK:
        if STATE["status"] == "error":
            error = STATE["error"] or "modelo em estado de erro"
            if _cuda_context_corrupted(RuntimeError(error)):
                _schedule_restart()
            raise HTTPException(status_code=500, detail=error)

    try:
        import soundfile as sf

        model = acquire("tts")

        ref_text = (request.ref_text or "").strip() or None
        audio = model.generate(
            text=request.text,
            ref_audio=request.reference_path,
            ref_text=ref_text,
            num_step=32,
        )
        wav = audio[0]  # np.ndarray (T,) — 24 kHz fixo do modelo
        os.makedirs(os.path.dirname(request.out_path) or ".", exist_ok=True)
        sf.write(request.out_path, wav, 24000)

        duration = round(len(wav) / 24000, 3)
        return {"out_path": request.out_path, "sample_rate": 24000, "duration": duration}
    except HTTPException:
        raise
    except Exception as exc:  # noqa: BLE001
        if _cuda_context_corrupted(exc):
            _schedule_restart()
        raise HTTPException(status_code=500, detail=str(exc)[:500]) from exc


@app.post("/voice-design")
def voice_design(request: VoiceDesignRequest):
    """Voice design por atributos: instrução textual (gênero, idade, pitch,
    sotaque...) no lugar do clipe de referência. Usa o MESMO modelo residente
    do /tts (contrário do ai-runner, que tem um modelo dedicado p/ design)."""
    with STATE_LOCK:
        if STATE["status"] == "error":
            error = STATE["error"] or "modelo em estado de erro"
            if _cuda_context_corrupted(RuntimeError(error)):
                _schedule_restart()
            raise HTTPException(status_code=500, detail=error)

    try:
        import soundfile as sf

        model = acquire("tts")

        audio = model.generate(
            text=request.text,
            instruct=request.instruct,
            num_step=32,
        )
        wav = audio[0]
        os.makedirs(os.path.dirname(request.out_path) or ".", exist_ok=True)
        sf.write(request.out_path, wav, 24000)

        duration = round(len(wav) / 24000, 3)
        return {"out_path": request.out_path, "sample_rate": 24000, "duration": duration}
    except HTTPException:
        raise
    except Exception as exc:  # noqa: BLE001
        if _cuda_context_corrupted(exc):
            _schedule_restart()
        raise HTTPException(status_code=500, detail=str(exc)[:500]) from exc


if __name__ == "__main__":
    import uvicorn

    uvicorn.run(
        app,
        host=os.environ.get("FISHDUB_OMNIVOICE_HOST", "127.0.0.1"),
        port=int(os.environ.get("FISHDUB_OMNIVOICE_PORT", "8767")),
    )
