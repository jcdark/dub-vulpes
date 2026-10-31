"""Model Registry do ai-runner: modelos locais residentes com ref-count por
papel (tts|sts). Um modelo só é descarregado quando NENHUM papel o referencia
mais — é a regra que permite o Chatterbox ser compartilhado entre TTS e STS.
"""

import threading
import time


class ModelRegistry:
    def __init__(self):
        self._engines: dict = {}
        self._lock = threading.Lock()

    def _entry(self, engine: str) -> dict:
        return self._engines.setdefault(engine, {
            "status": "idle",   # idle|loading|ready|error
            "model": None,
            "refs": set(),     # {"tts", "sts"}
            "error": None,
            "loaded_at": None,
            "device": None,    # cuda:N onde o modelo está residente
            "device_name": None,  # nome da placa ("NVIDIA GeForce RTX…")
            "weights_bytes": None,  # tamanho dos pesos (o card de hardware exibe)
            "vram_bytes": None,  # VRAM alocada de fato (delta medido no load)
        })

    def set_device(self, engine: str, device: str, name=None) -> None:
        """Registrado pelo loader logo após a carga (device escolhido pela
        política de GPU) para aparecer em /models/status. `name` = nome
        amigável da placa, resolvido pelo runner (tem o torch)."""
        with self._lock:
            entry = self._entry(engine)
            entry["device"] = device
            entry["device_name"] = name

    def set_weights_bytes(self, engine: str, weights_bytes) -> None:
        """Tamanho aproximado dos pesos do modelo carregado (bytes) — medido
        pelo loader logo após a carga; None quando não dá para medir."""
        with self._lock:
            self._entry(engine)["weights_bytes"] = weights_bytes

    def set_vram_bytes(self, engine: str, vram_bytes) -> None:
        """VRAM alocada DE FATO pelo modelo (delta de torch.cuda
        .memory_allocated no load) — é o número que a GPU acusa; None em
        carga CPU ou quando não dá para medir."""
        with self._lock:
            self._entry(engine)["vram_bytes"] = vram_bytes

    def status(self) -> dict:
        with self._lock:
            return {
                engine: {
                    "status": entry["status"],
                    "roles": sorted(entry["refs"]),
                    "error": entry["error"],
                    "loaded_at": entry["loaded_at"],
                    "device": entry["device"],
                    "device_name": entry["device_name"],
                    "weights_bytes": entry["weights_bytes"],
                    "vram_bytes": entry["vram_bytes"],
                }
                for engine, entry in self._engines.items()
            }

    def acquire(self, engine: str, role: str, loader):
        """Garante o modelo carregado (loader() -> model) e referencia o papel.
        O load em si acontece fora do lock (chamador serializa com um lock
        global de loads)."""
        needs_load = False
        with self._lock:
            entry = self._entry(engine)
            if entry["status"] == "ready":
                entry["refs"].add(role)
            elif entry["status"] in ("idle", "error"):
                entry["status"] = "loading"
                entry["error"] = None
                entry["refs"] = {role}
                needs_load = True
            else:  # loading
                entry["refs"].add(role)

        if needs_load:
            try:
                model = loader()
            except Exception as exc:  # noqa: BLE001
                with self._lock:
                    entry = self._entry(engine)
                    entry["status"] = "error"
                    entry["error"] = str(exc)[:500]
                    entry["refs"] = set()
                raise

            with self._lock:
                entry = self._entry(engine)
                entry["model"] = model
                entry["status"] = "ready"
                entry["loaded_at"] = time.time()

        with self._lock:
            return self._engines[engine]["model"]

    def release(self, engine: str, role: str) -> dict:
        """Remove o papel; descarrega automaticamente quando refs fica vazio."""
        with self._lock:
            entry = self._entry(engine)
            entry["refs"].discard(role)

            if not entry["refs"] and entry["status"] in ("ready", "error"):
                entry["model"] = None
                entry["status"] = "idle"
                entry["loaded_at"] = None
                entry["device"] = None
                entry["device_name"] = None
                entry["weights_bytes"] = None
                entry["vram_bytes"] = None

            return {"status": entry["status"], "roles": sorted(entry["refs"])}

    def wait_ready(self, engine: str, timeout: float = 600.0) -> bool:
        deadline = time.time() + timeout
        while time.time() < deadline:
            with self._lock:
                entry = self._engines.get(engine)
                if entry and entry["status"] == "ready":
                    return True
                if entry and entry["status"] == "error":
                    return False
            time.sleep(0.5)
        return False
