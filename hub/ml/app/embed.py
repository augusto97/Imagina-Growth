"""Vectores de texto para la búsqueda por significado de la biblioteca del agente (0.7.0, inteligencia.md §6.8).

Modelo local multilingüe (`paraphrase-multilingual-MiniLM-L12-v2` en ONNX cuantizado, 384 dimensiones, ~240 MB en
disco y ~600 MB en memoria): sin costo por consulta y sin mandar los textos del negocio a nadie. Se descarga una vez a
`IGR_ML_MODELS_DIR` (por defecto `/opt/growth/shared/models`, que el servicio puede escribir) y se carga en segundo
plano: mientras carga, `/v1/embed` responde 503 y el hub sigue buscando por palabras.

El servicio corre en un solo proceso de uvicorn (bin/growth-ml), así el modelo vive una sola vez en memoria.
"""
from __future__ import annotations

import os
import threading
import time
from pathlib import Path
from typing import Callable, Protocol

import numpy as np

MODEL = os.environ.get("IGR_ML_EMBED_MODEL", "sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2")
# Si la carga falla (sin red, sin disco), se vuelve a intentar pasado este tiempo, no en cada pedido.
RETRY_SECONDS = 300


def models_dir() -> Path:
    configured = os.environ.get("IGR_ML_MODELS_DIR", "")
    if configured:
        return Path(configured)
    shared = Path("/opt/growth/shared")
    if shared.is_dir() and os.access(shared, os.W_OK):
        return shared / "models"
    return Path(__file__).resolve().parent.parent / ".models"


class Model(Protocol):
    def embed(self, texts: list[str]) -> np.ndarray: ...


class _FastEmbedModel:
    def __init__(self, cache_dir: Path) -> None:
        cache_dir.mkdir(parents=True, exist_ok=True)
        # La caché de Hugging Face y sus candados dentro de la carpeta de modelos (el HOME del servicio es de solo lectura).
        os.environ.setdefault("HF_HOME", str(cache_dir))
        os.environ.setdefault("HF_HUB_DISABLE_TELEMETRY", "1")
        from fastembed import TextEmbedding  # importación tardía: solo cuando hace falta el modelo

        self._model = TextEmbedding(MODEL, cache_dir=str(cache_dir), threads=int(os.environ.get("IGR_ML_EMBED_THREADS", "1")))

    def embed(self, texts: list[str]) -> np.ndarray:
        return np.array(list(self._model.embed(texts, batch_size=32)), dtype=np.float32)


def is_cached(cache_dir: Path) -> bool:
    """¿Ya está descargado? (fastembed lo guarda como caché de Hugging Face, `models--<org>--<nombre>`)."""
    return cache_dir.is_dir() and any(p.name.startswith("models--") and "MiniLM" in p.name for p in cache_dir.iterdir())


class Embedder:
    """El modelo, cargado una vez y en segundo plano. Estados: idle, loading, ready, failed."""

    def __init__(self, loader: Callable[[], Model] | None = None) -> None:
        self._loader = loader or (lambda: _FastEmbedModel(models_dir()))
        self._model: Model | None = None
        self._lock = threading.Lock()
        self.state = "idle"
        self.error: str | None = None
        self._failed_at = 0.0

    def ensure(self) -> str:
        """Empieza a cargar si hace falta y dice en qué estado está (no espera)."""
        with self._lock:
            if self.state == "failed" and time.time() - self._failed_at >= RETRY_SECONDS:
                self.state = "idle"
            if self.state == "idle":
                self.state = "loading"
                threading.Thread(target=self._load, name="igr-embed-load", daemon=True).start()
            return self.state

    def _load(self) -> None:
        try:
            model = self._loader()
            with self._lock:
                self._model, self.state, self.error = model, "ready", None
        except Exception as e:  # noqa: BLE001 — se reporta en /v1/embed/status y se reintenta luego
            with self._lock:
                self.state, self.error, self._failed_at = "failed", f"{type(e).__name__}: {str(e)[:300]}", time.time()

    def embed(self, texts: list[str]) -> np.ndarray:
        """Vectores de norma 1 (el coseno es el producto punto)."""
        if self._model is None:
            raise RuntimeError("el modelo no está listo")
        vectors = np.asarray(self._model.embed(texts), dtype=np.float32)
        norms = np.linalg.norm(vectors, axis=1, keepdims=True)
        return vectors / np.where(norms == 0, 1, norms)


EMBEDDER = Embedder()
