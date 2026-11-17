"""ai-runner do fishDub: sidecar FastAPI com o Model Registry de motores
locais (Chatterbox Multilingual V3 e Qwen3-TTS Base para TTS; ChatterboxVC
para STS; Qwen3-TTS VoiceDesign para a criação de voz por descrição).
Boot via `php artisan fish:runner`.

Endpoints:
  GET  /healthz        → {ok, device, gpus, primary_gpu, profile}
  GET  /models/status  → registry.status() (device de cada engine)
  POST /models/load    {engine, role} → 202 (não bloqueia)
  POST /models/unload  {engine, role} → status
  POST /tts            {engine, text, language, reference_path, out_path, ...} → wav
  POST /voice-design   {text, instruct, language, out_path} → wav (Qwen3)
  POST /sts            {engine, audio_path, reference_path, out_path} → wav
"""

import json
import os
import threading

from fastapi import FastAPI, HTTPException
from pydantic import BaseModel

from registry import ModelRegistry

app = FastAPI(title="fishDub ai-runner")
registry = ModelRegistry()

# Loads serializados: dois modelos carregando juntos estouram RAM/VRAM
LOAD_LOCK = threading.Lock()


def _cpu_hint() -> bool:
    """Hint 'cpu' do env-profile (T1): máquina sem NVIDIA utilizável."""
    profile_path = os.environ.get("FISHDUB_ENV_PROFILE")
    if profile_path and os.path.exists(profile_path):
        try:
            with open(profile_path, "r", encoding="utf-8") as handle:
                if json.load(handle).get("device_hint", {}).get("chatterbox") == "cpu":
                    return True
        except Exception:  # noqa: BLE001
            pass
    return False


# --- Política de GPU (placa principal + placa de apoio) ---
# Fonte de verdade: storage/app/gpu-policy.json, escrito pela aba
# Configurações → Hardware do app. {"primary_gpu": null|"0"|"1"|...};
# null = automático (a de maior VRAM entre as compatíveis). O arquivo é
# RELIDO a cada carga de modelo: trocar a GPU principal na UI não exige
# reiniciar o runner — vale para o próximo carregamento.

ENGINE_VRAM_MB = {
    "chatterbox": 3500,
    "chatterbox_vc": 3500,
    "qwen3": 2500,
    # VoiceDesign 1.7B: o OOM real alocou 7.13 GiB antes de estourar —
    # estimativa 5500 fazia o pick achar que cabia na GPU principal
    "qwen3_design": 8000,
}

_policy_cache = {"mtime": None, "data": None}


def read_policy() -> dict:
    path = os.environ.get("FISHDUB_GPU_POLICY", "")
    if not path or not os.path.exists(path):
        return {}
    try:
        mtime = os.path.getmtime(path)
        if _policy_cache["mtime"] != mtime or _policy_cache["data"] is None:
            with open(path, "r", encoding="utf-8") as handle:
                _policy_cache["data"] = json.load(handle)
            _policy_cache["mtime"] = mtime
        return _policy_cache["data"]
    except Exception:  # noqa: BLE001
        return {}


def _arch_supported(major: int, minor: int, archs: set) -> bool:
    """O build do torch tem kernels que rodem nesta placa? Binários (sm_XY)
    valem dentro do MESMO major com minor igual ou menor (sm_86 roda em
    sm_89 — compatibilidade de binário CUDA); PTX (compute_XY) faz JIT em
    qualquer device de capacidade igual ou superior. O check literal
    sm_XY in archs marcava a 4060 Ti (sm_89) como não suportada em wheels
    que só listam sm_80/86/90 — jogando para CPU uma GPU utilizável."""
    for arch in archs:
        try:
            if arch.startswith("sm_"):
                num = int(arch[3:])
                if num // 10 == major and num % 10 <= minor:
                    return True
            elif arch.startswith("compute_") and int(arch[8:]) <= major * 10 + minor:
                return True
        except ValueError:
            continue
    return False


def list_gpus() -> list:
    """GPUs visíveis: índice, nome, VRAM total/livre e se o build do torch
    tem kernels que rodem na arquitetura delas (get_arch_list, com
    compatibilidade de minor dentro do mesmo major)."""
    try:
        import torch
        if not torch.cuda.is_available():
            return []
        archs = set(torch.cuda.get_arch_list())
        gpus = []
        for index in range(torch.cuda.device_count()):
            major, _minor = torch.cuda.get_device_capability(index)
            free, total = torch.cuda.mem_get_info(index)
            gpus.append({
                "index": index,
                "name": torch.cuda.get_device_name(index),
                "total_mb": round(total / (1024 * 1024)),
                "free_mb": round(free / (1024 * 1024)),
                "supported": _arch_supported(major, _minor, archs),
            })
        return gpus
    except Exception:  # noqa: BLE001
        return []


def primary_index() -> int | None:
    """Índice da GPU principal. Uma ÚNICA GPU é a principal incondicionalmente
    (centro da aplicação — sem overflow). Com 2+: a escolha salva na policy —
    casada pelo NOME da placa primeiro, porque a ordem do nvidia-smi (UI)
    pode divergir da ordem de enumeração do torch (CUDA_DEVICE_ORDER default
    = FASTEST_FIRST); o índice salvo fica como fallback. Sem escolha: a de
    maior VRAM entre as compatíveis — um 'cuda' genérico cai na GPU 0 mesmo
    quando o wheel não tem kernels para ela (ex.: Blackwell sm_120 cu126)."""
    gpus = list_gpus()
    if not gpus:
        return None
    if len(gpus) == 1:
        return gpus[0]["index"] if gpus[0]["supported"] else None
    supported = [g for g in gpus if g["supported"]]
    if not supported:
        return None
    policy = read_policy()
    wanted_name = str(policy.get("primary_gpu_name") or "").strip().lower()
    if wanted_name:
        for gpu in supported:
            if gpu["name"].strip().lower() == wanted_name:
                return gpu["index"]
    wanted = policy.get("primary_gpu")
    if wanted is not None:
        try:
            index = int(wanted)
        except (TypeError, ValueError):
            index = None
        if index is not None and any(g["index"] == index and g["supported"] for g in gpus):
            return index
    return max(supported, key=lambda g: g["total_mb"])["index"]


def pick_device(engine: str) -> str:
    """Device para carregar o modelo da engine. GPU única → sempre ela. Com
    2+: a principal quando comporta a estimativa de VRAM do modelo; senão a
    de apoio (primeira compatível que comportar); senão a principal assim
    mesmo — nunca cair para CPU silenciosamente (melhor o erro estourar)."""
    if _cpu_hint():
        return "cpu"
    primary = primary_index()
    if primary is None:
        return "cpu"
    supported = [g for g in list_gpus() if g["supported"]]
    if len(supported) <= 1:
        return f"cuda:{primary}"
    need = ENGINE_VRAM_MB.get(engine, 3500) * (1024 * 1024)
    by_index = {g["index"]: g for g in supported}
    if by_index[primary]["free_mb"] * (1024 * 1024) >= need:
        return f"cuda:{primary}"
    for gpu in supported:
        if gpu["index"] != primary and gpu["free_mb"] * (1024 * 1024) >= need:
            print(f"[gpu-policy] {engine}: principal cuda:{primary} sem VRAM livre "
                  f"({by_index[primary]['free_mb']} MB); usando apoio cuda:{gpu['index']}")
            return f"cuda:{gpu['index']}"
    print(f"[gpu-policy] {engine}: nenhuma GPU comporta a estimativa "
          f"({ENGINE_VRAM_MB.get(engine, 3500)} MB); usando a com mais espaço "
          f"livre (rede de segurança — a estimativa pode ser conservadora)")
    best = max(supported, key=lambda g: g["free_mb"])
    return f"cuda:{best['index']}"


def resolve_device() -> str:
    """Device padrão (GPU principal). Mantido por compatibilidade — os
    loaders usam pick_device(), que também decide o overflow de VRAM."""
    if _cpu_hint():
        return "cpu"
    primary = primary_index()
    return "cpu" if primary is None else f"cuda:{primary}"


def load_chatterbox(device: str):
    # Multilingual V3 (t3_mtl23ls_v3, 23 idiomas — inclui pt; mesmo tamanho
    # 0.5B). Baixa do HF na primeira carga.
    from chatterbox.mtl_tts import ChatterboxMultilingualTTS

    return ChatterboxMultilingualTTS.from_pretrained(device=device, t3_model="v3")


def load_chatterbox_vc(device: str):
    # ChatterboxVC vive em chatterbox.vc (somente no build do GitHub; a
    # versão 0.1.7 da PyPI não inclui)
    from chatterbox.vc import ChatterboxVC

    return ChatterboxVC.from_pretrained(device=device)


# Qwen3-TTS (Apache 2.0): Base clona a voz a partir do clipe de referência;
# VoiceDesign cria a voz a partir da descrição em texto (aba "Criar Voz").
# Pesos baixam do HF na primeira carga. fp16 + attention padrão (sdpa):
# flash-attn não tem build tranquilo no Windows.
QWEN3_TTS_MODEL = os.environ.get("FISHDUB_QWEN3_TTS_MODEL", "Qwen/Qwen3-TTS-12Hz-0.6B-Base")
QWEN3_DESIGN_MODEL = os.environ.get("FISHDUB_QWEN3_DESIGN_MODEL", "Qwen/Qwen3-TTS-12Hz-1.7B-VoiceDesign")

QWEN_LANGUAGES = {
    "pt": "Portuguese", "pt-br": "Portuguese", "pt-pt": "Portuguese",
    "en": "English", "es": "Spanish", "ja": "Japanese", "zh": "Chinese",
    "ko": "Korean", "de": "German", "fr": "French", "ru": "Russian",
    "it": "Italian",
}


def _bf16_on(index: int) -> bool:
    # bf16 tem a faixa dinâmica do fp32 e hardware desde Ampere (sm_80).
    # Checado POR GPU: is_bf16_supported() olha só o device corrente, o que
    # erraria numa máquina híbrida (ex.: Ampere + Blackwell).
    try:
        import torch
        major, _minor = torch.cuda.get_device_capability(index)
        return major >= 8
    except Exception:  # noqa: BLE001
        return False


def _load_qwen3(model_id: str, device: str):
    import torch
    from qwen_tts import Qwen3TTSModel

    kwargs = {}
    if device.startswith("cuda"):
        # fp16 ESTOURA os logits (NaN → device-side assert no argmax da
        # geração, TensorCompare.cu). bf16 tem a faixa do fp32 (Ampere+);
        # sem suporte a bf16 cai no fp32 — o 0.6B cabe tranquilo.
        index = int(device.split(":", 1)[1]) if ":" in device else torch.cuda.current_device()
        override = os.environ.get("FISHDUB_QWEN3_DTYPE", "").strip().lower()
        if override in ("float16", "fp16", "bfloat16", "bf16", "float32", "fp32"):
            dtype = {"float16": torch.float16, "fp16": torch.float16,
                     "bfloat16": torch.bfloat16, "bf16": torch.bfloat16,
                     "float32": torch.float32, "fp32": torch.float32}[override]
        elif _bf16_on(index):
            dtype = torch.bfloat16
        else:
            dtype = torch.float32
        kwargs = {"dtype": dtype}
    return Qwen3TTSModel.from_pretrained(model_id, device_map=device, **kwargs)


def load_qwen3_tts(device: str):
    return _load_qwen3(QWEN3_TTS_MODEL, device)


def load_qwen3_design(device: str):
    return _load_qwen3(QWEN3_DESIGN_MODEL, device)


LOADERS = {
    "chatterbox": load_chatterbox,
    "chatterbox_vc": load_chatterbox_vc,
    "qwen3": load_qwen3_tts,
    "qwen3_design": load_qwen3_design,
}


def _weights_bytes(model):
    """Tamanho aproximado dos pesos do modelo (bytes): soma numel ×
    element_size de TODOS os nn.Module alcançáveis. O modelo pode vir como
    nn.Module direto, dict/tuple, ou WRAPPER com módulos em atributos
    (ChatterboxVC/ChatterboxMultilingualTTS não são nn.Module). O que não
    der para medir volta None e o card de hardware omite o número."""
    try:
        import torch.nn as nn

        seen: set = set()

        def measure(obj, depth=0):
            if isinstance(obj, nn.Module):
                if id(obj) in seen:  # mesmo módulo em vários atributos
                    return 0
                seen.add(id(obj))

                return sum(p.numel() * p.element_size() for p in obj.parameters())
            if depth >= 6:
                return None
            if isinstance(obj, dict):
                parts = [measure(v, depth + 1) for v in obj.values()]
            elif isinstance(obj, (list, tuple, set)):
                parts = [measure(v, depth + 1) for v in obj]
            elif hasattr(obj, "__dict__"):
                parts = [measure(v, depth + 1) for v in vars(obj).values()]
            else:
                return None
            known = [v for v in parts if v is not None]
            # ramo sem nada mensurável = None (não zero)
            return sum(known) if known else None

        total = measure(model)

        return total or None
    except Exception:  # noqa: BLE001
        return None


def _device_name(device: str):
    """Nome amigável do device ('NVIDIA GeForce RTX 4060 Ti' / 'CPU') —
    resolvido AQUI porque o índice CUDA do torch NÃO corresponde à ordem do
    nvidia-smi; o PHP não tem como mapear sozinho."""
    try:
        import torch

        if device.startswith("cuda"):
            idx = int(device.split(":")[1]) if ":" in device else 0
            return torch.cuda.get_device_name(idx)
        if device == "cpu":
            return "CPU"
    except Exception:  # noqa: BLE001
        pass

    return None


def loader_for(engine: str):
    """Envolve o loader: decide a GPU na hora da carga (policy relida a cada
    load) e registra o device no registry para /models/status."""
    base = LOADERS[engine]

    def load():
        device = pick_device(engine)
        before = None
        if device.startswith("cuda"):
            import torch

            idx = int(device.split(":")[1]) if ":" in device else 0
            before = torch.cuda.memory_allocated(idx)

        model = base(device)
        registry.set_device(engine, device, _device_name(device))
        registry.set_weights_bytes(engine, _weights_bytes(model))
        if before is not None:
            import torch

            idx = int(device.split(":")[1]) if ":" in device else 0
            registry.set_vram_bytes(engine, torch.cuda.memory_allocated(idx) - before)

        return model

    return load


def _cuda_context_corrupted(exc: BaseException) -> bool:
    """Device-side assert envenena o contexto CUDA do processo INTEIRO:
    nenhuma operação posterior volta a funcionar (nem unload/empty_cache).
    Só um processo novo limpa o estado."""
    return "device-side assert" in str(exc)


def _schedule_runner_restart():
    """Encerra o runner para o início automático (LocalServerSupervisor do
    PHP) subir um processo limpo. Apaga o marcador de boot ANTES de sair:
    com o marker fresco o debounce de 10 min do supervisor ignoraria o novo
    spawn e o serviço ficaria fora do ar até o marker expirar."""
    from pathlib import Path

    try:
        marker = Path(__file__).resolve().parents[3] / "storage" / "app" / "local-engines" / "runner.boot"
        marker.unlink(missing_ok=True)
    except Exception:  # noqa: BLE001
        pass
    # 1 s de folga para a resposta 500 desta requisição ser entregue
    threading.Timer(1.0, os._exit, (1,)).start()


class LoadRequest(BaseModel):
    engine: str
    role: str = "tts"


class UnloadRequest(BaseModel):
    engine: str
    role: str


class TtsRequest(BaseModel):
    engine: str = "chatterbox"
    text: str
    language: str = "pt"
    reference_path: str
    out_path: str
    # Qwen3 (clonagem): transcrição do clipe de referência. Com ref_text o
    # modelo usa ICL (melhor fidelidade); sem ela cai no x_vector_only_mode
    # (clona só o timbre pelo embedding do falante)
    ref_text: str | None = None
    exaggeration: float | None = None
    cfg_weight: float | None = None


class StsRequest(BaseModel):
    engine: str = "chatterbox_vc"
    audio_path: str
    reference_path: str
    out_path: str
    # Knobs do ChatterboxVC (o generate() do upstream não expõe nada; ambos
    # vivem no CFM do S3Gen). None = upstream decide. O app PHP envia quando
    # o usuário calibra no modal de voz:
    # - n_cfm_timesteps: passadas do fluxo (default upstream = 10 — mais
    #   passadas = qualidade maior, conversão mais lenta)
    # - inference_cfg_rate: quanto a reconstrução é PUXADA para o timbre da
    #   referência (CFG; default upstream = 0.7 — o "similarity" do Chatterbox)
    n_cfm_timesteps: int | None = None
    inference_cfg_rate: float | None = None


@app.get("/healthz")
def healthz():
    return {
        "ok": True,
        "device": resolve_device(),
        "gpus": list_gpus(),
        "primary_gpu": primary_index(),
        "profile": os.environ.get("FISHDUB_ENV_PROFILE"),
    }


@app.get("/models/status")
def models_status():
    return registry.status()


@app.post("/models/load", status_code=202)
def models_load(request: LoadRequest):
    if request.engine not in LOADERS:
        raise HTTPException(status_code=404, detail=f"engine desconhecida: {request.engine}")

    def run():
        try:
            with LOAD_LOCK:
                registry.acquire(request.engine, request.role, loader_for(request.engine))
        except Exception as exc:  # noqa: BLE001
            if _cuda_context_corrupted(exc):
                _schedule_runner_restart()
            # o erro fica no status da engine (entry.error)

    threading.Thread(target=run, daemon=True).start()
    return {"status": "loading", "engine": request.engine, "role": request.role}


@app.post("/models/unload")
def models_unload(request: UnloadRequest):
    if request.engine not in LOADERS:
        raise HTTPException(status_code=404, detail=f"engine desconhecida: {request.engine}")

    result = registry.release(request.engine, request.role)
    if not result["roles"]:
        try:
            import torch
            if torch.cuda.is_available():
                torch.cuda.empty_cache()
        except Exception:  # noqa: BLE001
            pass
    return result


@app.post("/tts")
def tts(request: TtsRequest):
    if request.engine not in LOADERS:
        raise HTTPException(status_code=404, detail=f"engine desconhecida: {request.engine}")

    entry = registry.status().get(request.engine, {})
    if entry.get("status") == "error":
        error = entry.get("error") or "modelo em estado de erro"
        if _cuda_context_corrupted(RuntimeError(error)):
            _schedule_runner_restart()
        raise HTTPException(status_code=500, detail=error)

    try:
        with LOAD_LOCK:
            model = registry.acquire(request.engine, "tts", loader_for(request.engine))

        if request.engine == "qwen3":
            # Qwen3 Base: clonagem a partir do clipe de referência da voz.
            # Retorna (wavs, sr) — wav como numpy; salva via soundfile.
            import soundfile as sf

            language = QWEN_LANGUAGES.get((request.language or "auto").lower(), "Auto")
            ref_text = (request.ref_text or "").strip() or None
            wavs, sample_rate = model.generate_voice_clone(
                text=request.text,
                language=language,
                ref_audio=request.reference_path,
                ref_text=ref_text,
                # Sem transcrição da referência não existe ICL: clona apenas
                # pelo embedding do falante (x_vector_only_mode)
                x_vector_only_mode=ref_text is None,
            )
            wav = wavs[0]
            os.makedirs(os.path.dirname(request.out_path) or ".", exist_ok=True)
            sf.write(request.out_path, wav, sample_rate)

            duration = round(len(wav) / int(sample_rate), 3)
            return {"out_path": request.out_path, "sample_rate": int(sample_rate), "duration": duration}

        kwargs = {}
        if request.exaggeration is not None:
            kwargs["exaggeration"] = request.exaggeration
        if request.cfg_weight is not None:
            kwargs["cfg_weight"] = request.cfg_weight

        wav = model.generate(
            request.text,
            language_id=(request.language or "pt").lower(),
            audio_prompt_path=request.reference_path,
            **kwargs,
        )

        import torchaudio

        sample_rate = int(getattr(model, "sr", 24000))
        tensor = wav.unsqueeze(0) if wav.dim() == 1 else wav
        os.makedirs(os.path.dirname(request.out_path) or ".", exist_ok=True)
        torchaudio.save(request.out_path, tensor, sample_rate)

        duration = round(wav.shape[-1] / sample_rate, 3)
        return {"out_path": request.out_path, "sample_rate": sample_rate, "duration": duration}
    except HTTPException:
        raise
    except Exception as exc:  # noqa: BLE001
        if _cuda_context_corrupted(exc):
            _schedule_runner_restart()
        raise HTTPException(status_code=500, detail=str(exc)[:500]) from exc


class VoiceDesignRequest(BaseModel):
    text: str
    instruct: str
    language: str = "Auto"
    out_path: str
    # Lote de candidatas: n gerações com UMA carga do modelo — carregar o
    # 1.7B por candidata dominava o tempo total do "Criar Voz"
    n: int = 1
    out_paths: list[str] | None = None


@app.post("/voice-design")
def voice_design(request: VoiceDesignRequest):
    """Voice design (Qwen3-TTS VoiceDesign): descrição da voz em texto → wav.

    Carga sob demanda e liberação LOGO APÓS gerar: o modelo é grande (1.7B)
    e só serve esta tela — não pode ficar residente na VRAM. Aceita um lote
    (n + out_paths): o modelo carrega UMA vez e as candidatas geram em
    sequência (a variação entre elas vem da semente de cada geração).
    """
    acquired = False
    try:
        # Regra de residência (1 TTS + 1 STS): o VoiceDesign 1.7B é um TTS
        # grande e efêmero — descarrega os demais TTS residentes no runner
        # (o STS chatterbox_vc permanece). Servidores dedicados (Drama-3,
        # Fish Speech) ficam por conta do enforceSingle no PHP
        for other in ("chatterbox", "qwen3"):
            try:
                registry.release(other, "tts")
            except Exception:  # noqa: BLE001
                pass

        with LOAD_LOCK:
            model = registry.acquire("qwen3_design", "tts", loader_for("qwen3_design"))
        acquired = True

        import soundfile as sf

        language = QWEN_LANGUAGES.get((request.language or "auto").lower(), "Auto")
        n = max(1, int(request.n or 1))
        paths = list(request.out_paths) if request.out_paths else [request.out_path]
        if len(paths) != n:
            raise HTTPException(status_code=422, detail="out_paths deve ter exatamente n caminhos")

        candidates = []
        for index, path in enumerate(paths):
            wavs, sample_rate = model.generate_voice_design(
                text=request.text,
                language=language,
                instruct=request.instruct,
            )

            os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
            sf.write(path, wavs[0], sample_rate)

            duration = round(len(wavs[0]) / int(sample_rate), 3)
            candidates.append({"out_path": path, "sample_rate": int(sample_rate), "duration": duration})

        return {
            "candidates": candidates,
            # Compat com a chamada de candidata única (o PHP pode mandar só
            # out_path e ler as chaves de topo)
            "out_path": candidates[0]["out_path"],
            "sample_rate": candidates[0]["sample_rate"],
            "duration": candidates[0]["duration"],
        }
    except HTTPException:
        raise
    except Exception as exc:  # noqa: BLE001
        if _cuda_context_corrupted(exc):
            _schedule_runner_restart()
        raise HTTPException(status_code=500, detail=str(exc)[:500]) from exc
    finally:
        if acquired:
            try:
                registry.release("qwen3_design", "tts")
                import torch
                if torch.cuda.is_available():
                    torch.cuda.empty_cache()
            except Exception:  # noqa: BLE001
                pass


def _vc_generate(model, audio_path: str, reference_path: str | None, n_cfm_timesteps: int | None, inference_cfg_rate: float | None):
    """Espelho do ChatterboxVC.generate com os knobs reais do CFM do S3Gen
    (o generate do upstream não expõe nenhum parâmetro — a lógica aqui é
    idêntica, inclusive a marca d'água do perth)."""
    import librosa
    import torch
    from chatterbox.models.s3tokenizer import S3_SR

    if reference_path:
        model.set_target_voice(reference_path)
    else:
        assert model.ref_dict is not None, "prepare_conditionals ou target_voice_path exigido"

    # inference_cfg_rate é atributo do CFM (CausalConditionalCFM): aplica o
    # override do usuário e RESTAURA o default em seguida (o modelo é um
    # singleton — o /sts segura o LOAD_LOCK durante a conversão, então não
    # há corrida com outra conversão simultânea)
    cfm = model.s3gen.flow.decoder
    default_cfg_rate = cfm.inference_cfg_rate
    try:
        if inference_cfg_rate is not None:
            cfm.inference_cfg_rate = float(inference_cfg_rate)

        with torch.inference_mode():
            audio_16, _ = librosa.load(audio_path, sr=S3_SR)
            audio_16 = torch.from_numpy(audio_16).float().to(model.device)[None, ]

            s3_tokens, _ = model.s3gen.tokenizer(audio_16)
            wav, _ = model.s3gen.inference(
                speech_tokens=s3_tokens,
                ref_dict=model.ref_dict,
                n_cfm_timesteps=n_cfm_timesteps,
            )
            wav = wav.squeeze(0).detach().cpu().numpy()
            watermarked = model.watermarker.apply_watermark(wav, sample_rate=model.sr)

        return torch.from_numpy(watermarked).unsqueeze(0)
    finally:
        cfm.inference_cfg_rate = default_cfg_rate


@app.post("/sts")
def sts(request: StsRequest):
    """Converte o timbre do áudio para a voz de referência (ChatterboxVC)."""
    if request.engine not in LOADERS:
        raise HTTPException(status_code=404, detail=f"engine desconhecida: {request.engine}")

    entry = registry.status().get(request.engine, {})
    if entry.get("status") == "error":
        error = entry.get("error") or "modelo em estado de erro"
        if _cuda_context_corrupted(RuntimeError(error)):
            _schedule_runner_restart()
        raise HTTPException(status_code=500, detail=error)

    try:
        with LOAD_LOCK:
            model = registry.acquire(request.engine, "sts", loader_for(request.engine))

        import torchaudio

        # chatterbox_vc com knob calibrado → espelho do generate com o CFM;
        # sem knob (ou qualquer outra engine) segue o generate do upstream
        if request.engine == "chatterbox_vc" and (request.n_cfm_timesteps is not None or request.inference_cfg_rate is not None):
            wav = _vc_generate(
                model, request.audio_path, request.reference_path,
                request.n_cfm_timesteps, request.inference_cfg_rate,
            )
        else:
            wav = model.generate(audio=request.audio_path, target_voice_path=request.reference_path)

        sample_rate = int(getattr(model, "sr", 24000))
        tensor = wav.unsqueeze(0) if wav.dim() == 1 else wav
        os.makedirs(os.path.dirname(request.out_path) or ".", exist_ok=True)
        torchaudio.save(request.out_path, tensor, sample_rate)

        duration = round(wav.shape[-1] / sample_rate, 3)
        return {"out_path": request.out_path, "sample_rate": sample_rate, "duration": duration}
    except HTTPException:
        raise
    except Exception as exc:  # noqa: BLE001
        if _cuda_context_corrupted(exc):
            _schedule_runner_restart()
        raise HTTPException(status_code=500, detail=str(exc)[:500]) from exc


if __name__ == "__main__":
    import uvicorn

    uvicorn.run(
        app,
        host=os.environ.get("FISHDUB_RUNNER_HOST", "127.0.0.1"),
        port=int(os.environ.get("FISHDUB_RUNNER_PORT", "8765")),
    )
