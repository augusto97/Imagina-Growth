"""Servicio de predicciones, vectores de texto y notas de voz (FastAPI). El hub lo llama por cola (hub/CLAUDE.md §3).

Un solo proceso de uvicorn (bin/growth-ml): el modelo de vectores (embed.py) y el de voz (transcribe.py) se cargan una vez. Los ajustes de
predicciones, que son pesados y corren de noche, van en procesos hijos (`IGR_ML_FIT_PROCESSES`, 2 por defecto) que se
cierran al terminar cada uno.
"""
from __future__ import annotations

import asyncio
import multiprocessing
import os
from concurrent.futures import ProcessPoolExecutor
from contextlib import asynccontextmanager
from typing import Literal

from fastapi import FastAPI, Header, HTTPException, Request
from fastapi.concurrency import run_in_threadpool
from pydantic import BaseModel, Field

from .clv import FitRequest, run_fit
from .embed import EMBEDDER, MODEL, is_cached, models_dir
from . import transcribe as voice

_pool: ProcessPoolExecutor | None = None


def _fit_pool() -> ProcessPoolExecutor:
    global _pool
    if _pool is None:
        _pool = ProcessPoolExecutor(max_workers=max(1, int(os.environ.get("IGR_ML_FIT_PROCESSES", "2"))),
                                    mp_context=multiprocessing.get_context("spawn"), max_tasks_per_child=1)
    return _pool


@asynccontextmanager
async def lifespan(_: FastAPI):
    # Si el modelo de vectores ya está descargado, se carga al arrancar (en segundo plano); si no, con el primer pedido.
    if is_cached(models_dir()):
        EMBEDDER.ensure()
    # Lo mismo con el modelo de voz por defecto (0.16.0): solo si ya se descargó.
    if voice.is_cached(voice.DEFAULT_MODEL):
        voice.TRANSCRIBER.ensure(voice.DEFAULT_MODEL)
    yield
    if _pool is not None:
        _pool.shutdown(wait=False, cancel_futures=True)


app = FastAPI(title="Imagina Growth ML", version="1.2.0", lifespan=lifespan)


def _check_token(token: str | None) -> None:
    expected = os.environ.get("IGR_ML_TOKEN", "")
    if expected == "":
        raise HTTPException(503, "IGR_ML_TOKEN no está configurado")
    if token != expected:
        raise HTTPException(401, "token inválido")


@app.get("/health")
def health() -> dict[str, str]:
    return {"status": "ok"}


@app.post("/v1/clv/fit")
async def fit(req: FitRequest, x_igr_ml_token: str | None = Header(default=None)) -> dict:
    _check_token(x_igr_ml_token)
    if len(req.full.customers) < 20:
        raise HTTPException(422, "Se necesitan al menos 20 clientes")
    loop = asyncio.get_running_loop()
    return await loop.run_in_executor(_fit_pool(), run_fit, req.model_dump())


class EmbedRequest(BaseModel):
    texts: list[str] = Field(min_length=1, max_length=64)
    kind: Literal["query", "passage"] = "passage"


@app.post("/v1/embed")
def embed(req: EmbedRequest, x_igr_ml_token: str | None = Header(default=None)) -> dict:
    """Vectores de norma 1 de cada texto (hasta 64, recortados a 2.000 caracteres). 503 mientras el modelo carga."""
    _check_token(x_igr_ml_token)
    state = EMBEDDER.ensure()
    if state != "ready":
        raise HTTPException(503, {"status": state, "model": MODEL, "error": EMBEDDER.error})
    vectors = EMBEDDER.embed([t[:2000] for t in req.texts])
    return {"model": MODEL, "dims": int(vectors.shape[1]), "vectors": [[round(float(x), 6) for x in v] for v in vectors]}


@app.get("/v1/embed/status")
def embed_status(x_igr_ml_token: str | None = Header(default=None)) -> dict:
    """En qué está el modelo de vectores (sin cargarlo): para la revisión de la instalación."""
    _check_token(x_igr_ml_token)
    return {"status": EMBEDDER.state, "model": MODEL, "error": EMBEDDER.error, "cached": is_cached(models_dir())}


@app.post("/v1/transcribe")
async def transcribe(request: Request, language: str = "es", model: str = voice.DEFAULT_MODEL, max_seconds: int = 300,
                     x_igr_ml_token: str | None = Header(default=None)) -> dict:
    """Una nota de voz a texto (0.16.0): el cuerpo son los bytes del audio (OGG/Opus, MP3, M4A, WAV). 503 mientras el
    modelo carga; 422 con `detail.reason` (`too_long`, `unsupported`, `empty`) y 413 (`too_large`) si no se puede."""
    _check_token(x_igr_ml_token)
    if model not in voice.MODELS:
        raise HTTPException(422, {"reason": "unsupported", "message": f"modelo {model!r} no disponible"})
    audio = await request.body()
    if len(audio) > voice.MAX_BYTES:
        raise HTTPException(413, {"reason": "too_large"})
    if len(audio) == 0:
        raise HTTPException(422, {"reason": "empty"})
    state = voice.TRANSCRIBER.ensure(model)
    if state != "ready":
        raise HTTPException(503, {"status": state, "model": model, "error": voice.TRANSCRIBER.status()[model]["error"]})
    try:
        return await run_in_threadpool(voice.TRANSCRIBER.transcribe, model, audio, language[:5] or "es", max(1, min(max_seconds, 1800)))
    except voice.TranscribeError as e:
        raise HTTPException(e.status, {"reason": e.reason}) from e


@app.get("/v1/transcribe/status")
def transcribe_status(x_igr_ml_token: str | None = Header(default=None)) -> dict:
    """En qué está cada modelo de voz (sin cargarlo): para la revisión de la instalación."""
    _check_token(x_igr_ml_token)
    return {"default": voice.DEFAULT_MODEL, "models": voice.TRANSCRIBER.status()}
