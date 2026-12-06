"""Notas de voz a texto (0.16.0, inteligencia.md §6.13) con faster-whisper en CPU (int8).

El hub manda los bytes del audio (`POST /v1/transcribe`, cuerpo crudo) y recibe el texto. Modelos `base` (~150 MB en
disco, ~400 MB en memoria; rápido) o `small` (~480 MB en disco, ~900 MB en memoria; entiende mejor el español con
ruido). Se descargan una vez a `IGR_ML_MODELS_DIR/whisper` y se cargan en segundo plano, cada uno por su cuenta:
mientras carga, `/v1/transcribe` responde 503 y el hub vuelve a intentar. Se transcribe de a una nota a la vez
(un semáforo), para no competir por la CPU con el panel. El audio nunca se guarda en disco.
"""
from __future__ import annotations

import io
import os
import threading
import time
from pathlib import Path
from typing import BinaryIO, Callable, Iterable, Protocol

from .embed import models_dir

MODELS = ("base", "small")
_ENV_MODEL = os.environ.get("IGR_ML_WHISPER_MODEL", "base")
DEFAULT_MODEL = _ENV_MODEL if _ENV_MODEL in MODELS else "base"
MAX_BYTES = 16 * 1024 * 1024
# Si la carga falla (sin red, sin disco), se vuelve a intentar pasado este tiempo, no en cada pedido.
RETRY_SECONDS = 300


class TranscribeError(Exception):
    """Un motivo que el hub entiende (`too_long`, `too_large`, `unsupported`, `empty`) con su código HTTP."""

    def __init__(self, reason: str, status: int = 422) -> None:
        super().__init__(reason)
        self.reason = reason
        self.status = status


class SpeechModel(Protocol):
    def transcribe(self, audio: BinaryIO, language: str) -> tuple[Iterable[str], float, str]:
        """(trozos de texto perezosos, duración en segundos, idioma); la duración se sabe antes de transcribir."""
        ...


def whisper_dir() -> Path:
    return models_dir() / "whisper"


def is_cached(model: str) -> bool:
    """¿Ya está descargado? (faster-whisper lo guarda como caché de Hugging Face, `models--Systran--faster-whisper-<m>`)."""
    root = whisper_dir()
    return root.is_dir() and any(p.name.endswith(f"faster-whisper-{model}") for p in root.iterdir())


class _WhisperModel:
    def __init__(self, name: str, cache_dir: Path) -> None:
        cache_dir.mkdir(parents=True, exist_ok=True)
        os.environ.setdefault("HF_HUB_DISABLE_TELEMETRY", "1")
        from faster_whisper import WhisperModel  # importación tardía: solo cuando hace falta el modelo

        self._model = WhisperModel(name, device="cpu", compute_type="int8", download_root=str(cache_dir),
                                   cpu_threads=int(os.environ.get("IGR_ML_WHISPER_THREADS", "2")))

    def transcribe(self, audio: BinaryIO, language: str) -> tuple[Iterable[str], float, str]:
        segments, info = self._model.transcribe(audio, language=language or None, beam_size=1, vad_filter=True,
                                                condition_on_previous_text=False)
        return (s.text for s in segments), float(info.duration), str(info.language or language)


class Transcriber:
    """Los modelos, cada uno cargado una vez y en segundo plano. Estados: idle, loading, ready, failed."""

    def __init__(self, loader: Callable[[str], SpeechModel] | None = None) -> None:
        self._loader = loader or (lambda name: _WhisperModel(name, whisper_dir()))
        self._models: dict[str, SpeechModel] = {}
        self._state: dict[str, dict] = {m: {"state": "idle", "error": None, "failed_at": 0.0} for m in MODELS}
        self._lock = threading.Lock()
        self._busy = threading.Semaphore(1)

    def ensure(self, model: str) -> str:
        """Empieza a cargar si hace falta y dice en qué estado está (no espera)."""
        with self._lock:
            st = self._state[model]
            if st["state"] == "failed" and time.time() - st["failed_at"] >= RETRY_SECONDS:
                st["state"] = "idle"
            if st["state"] == "idle":
                st["state"] = "loading"
                threading.Thread(target=self._load, args=(model,), name=f"igr-whisper-{model}", daemon=True).start()
            return st["state"]

    def status(self) -> dict[str, dict]:
        with self._lock:
            return {m: {"state": s["state"], "error": s["error"], "cached": is_cached(m)} for m, s in self._state.items()}

    def _load(self, model: str) -> None:
        try:
            loaded = self._loader(model)
            with self._lock:
                self._models[model] = loaded
                self._state[model].update(state="ready", error=None)
        except Exception as e:  # noqa: BLE001 — se reporta en /v1/transcribe/status y se reintenta luego
            with self._lock:
                self._state[model].update(state="failed", error=f"{type(e).__name__}: {str(e)[:300]}", failed_at=time.time())

    def transcribe(self, model: str, audio: bytes, language: str, max_seconds: int) -> dict:
        speech = self._models.get(model)
        if speech is None:
            raise RuntimeError("el modelo no está listo")
        with self._busy:
            try:
                pieces, duration, lang = speech.transcribe(io.BytesIO(audio), language)
            except (TranscribeError, TypeError, AttributeError, ImportError):
                # Un error del programa (p. ej. una versión de PyAV que no casa con faster-whisper) no es culpa del
                # audio: sale como error del servicio y queda en el log, en lugar de esconderse como «unsupported».
                raise
            except Exception as e:  # noqa: BLE001 — un audio que no se puede leer (formato, archivo roto)
                raise TranscribeError("unsupported") from e
            if duration > max_seconds:
                raise TranscribeError("too_long")
            text = " ".join(p.strip() for p in pieces if p and p.strip()).strip()
        if text == "":
            raise TranscribeError("empty")
        return {"text": text[:4000], "language": lang, "duration": round(duration, 1), "model": model}


TRANSCRIBER = Transcriber()
