"""Texto a voz (0.24.0, docs/diseno/voz.md §3.5) con Piper en CPU.

El hub manda el texto ya preparado para decirse (`POST /v1/speak`) y recibe el audio: OGG/Opus mono a 48 kHz para las
notas de voz de WhatsApp o M4A (AAC) para la web y los canales que no muestran Opus. Las voces son las del catálogo
`voices.json` (solo con licencias que permiten uso comercial, tests/test_speak.py lo revisa): se descargan una vez a
`IGR_ML_MODELS_DIR/piper`, en segundo plano, y se verifican con su sha256; mientras tanto `/v1/speak` responde 503 y
el hub manda el texto.

Piper (`piper-tts`, de la rama piper1-gpl con licencia GPL-3.0) corre como **programa aparte** (`python -m piper`), uno
por síntesis (~1 s con una voz `medium`, carga incluida): este servicio nunca lo importa, solo le pasa el texto por la
entrada estándar y lee el WAV de la salida. Se sintetiza de a una respuesta a la vez (un semáforo), para no competir
por la CPU con el panel, y el audio nunca se guarda en disco.
"""
from __future__ import annotations

import hashlib
import importlib.util
import io
import json
import os
import re
import subprocess
import sys
import threading
import time
import urllib.request
import wave
from dataclasses import dataclass
from pathlib import Path
from typing import Callable

import av
import numpy as np

from .embed import models_dir

CATALOG_FILE = Path(__file__).with_name("voices.json")
# Licencias que permiten uso comercial (las CC BY piden atribución: va en la ficha de cada voz y en docs/diseno/voz.md).
ALLOWED_LICENSES = frozenset({"MIT", "Apache-2.0", "CC0-1.0", "Unlicense", "CC-BY-3.0", "CC-BY-4.0", "public-domain"})
FORMATS = {"ogg_opus": "audio/ogg", "m4a": "audio/mp4"}
MAX_CHARS = 1500
MAX_SECONDS = 90
TIMEOUT_SECONDS = 20
MIN_SPEED, MAX_SPEED = 0.8, 1.25
# Si la descarga falla (sin red, sin disco, sha256 distinto), se vuelve a intentar pasado este tiempo, no en cada pedido.
RETRY_SECONDS = 300


class SpeakError(Exception):
    """Un motivo que el hub entiende (`empty`, `too_long`, `bad_speed`, `bad_format`, `timeout`, `error`)."""

    def __init__(self, reason: str, status: int = 422) -> None:
        super().__init__(reason)
        self.reason = reason
        self.status = status


@dataclass(frozen=True)
class Voice:
    key: str
    name: str
    accent: str
    gender: str
    model: str
    path: str
    speaker: int | None
    size: int
    sha256: dict[str, str]
    license: dict[str, str]
    attribution: str

    def public(self) -> dict:
        return {"key": self.key, "name": self.name, "accent": self.accent, "gender": self.gender,
                "license": self.license, "attribution": self.attribution, "size": self.size}


@dataclass(frozen=True)
class Catalog:
    source: str
    default: str
    voices: dict[str, Voice]


def load_catalog(path: Path = CATALOG_FILE) -> Catalog:
    data = json.loads(path.read_text(encoding="utf-8"))
    voices = {v["key"]: Voice(key=v["key"], name=v["name"], accent=v["accent"], gender=v["gender"], model=v["model"],
                              path=v["path"], speaker=v.get("speaker"), size=int(v["size"]), sha256=dict(v["sha256"]),
                              license=dict(v["license"]), attribution=v["attribution"])
              for v in data["voices"]}
    source = os.environ.get("IGR_ML_PIPER_SOURCE", "") or data["source"]
    return Catalog(source=source.rstrip("/"), default=data["default"], voices=voices)


def piper_dir() -> Path:
    return models_dir() / "piper"


def engine_available() -> bool:
    """¿Está instalado el programa de Piper? (sin importarlo)."""
    return importlib.util.find_spec("piper") is not None


def files_of(voice: Voice, root: Path | None = None) -> dict[str, Path]:
    base = root or piper_dir()
    return {"onnx": base / f"{voice.model}.onnx", "json": base / f"{voice.model}.onnx.json"}


def _marker(path: Path) -> Path:
    return path.with_name(path.name + ".sha256")


def is_cached(voice: Voice, root: Path | None = None) -> bool:
    """Descargada y verificada: cada archivo con su marca del sha256 esperado (no se vuelve a leer el modelo entero)."""
    for kind, path in files_of(voice, root).items():
        mark = _marker(path)
        if not path.is_file() or not mark.is_file() or mark.read_text().strip() != voice.sha256[kind]:
            return False
    return True


def download(voice: Voice, source: str, root: Path | None = None) -> None:
    """Baja el modelo y su configuración a un archivo temporal, revisa el sha256 y solo entonces lo deja en su lugar."""
    for kind, dest in files_of(voice, root).items():
        if _marker(dest).is_file() and dest.is_file() and _marker(dest).read_text().strip() == voice.sha256[kind]:
            continue
        dest.parent.mkdir(parents=True, exist_ok=True)
        url = f"{source}/{voice.path}/{dest.name}"
        tmp = dest.with_name(dest.name + ".part")
        digest = hashlib.sha256()
        with urllib.request.urlopen(url, timeout=60) as res, tmp.open("wb") as out:  # noqa: S310 — URL del catálogo
            while chunk := res.read(1 << 20):
                digest.update(chunk)
                out.write(chunk)
        if digest.hexdigest() != voice.sha256[kind]:
            tmp.unlink(missing_ok=True)
            raise ValueError(f"el sha256 de {dest.name} no coincide con el del catálogo")
        os.replace(tmp, dest)
        _marker(dest).write_text(voice.sha256[kind])


# (voz, modelo, configuración, texto, length_scale) → (PCM s16 mono, frecuencia)
Runner = Callable[[Voice, Path, Path, str, float], tuple[bytes, int]]


def piper_command(voice: Voice, onnx: Path, config: Path, length_scale: float) -> list[str]:
    cmd = [sys.executable, "-m", "piper", "-m", str(onnx), "-c", str(config), "-f", "-",
           "--length-scale", f"{length_scale:.3f}", "--sentence-silence", "0.15"]
    if voice.speaker is not None:
        cmd += ["-s", str(voice.speaker)]
    return cmd


def piper_env() -> dict[str, str]:
    """El entorno del programa aparte: sin el token del servicio ni otras variables del proceso."""
    env = {"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "LANG": "C.UTF-8", "HOME": str(piper_dir())}
    threads = os.environ.get("IGR_ML_SPEAK_THREADS", "")
    if threads.isdigit():
        env["OMP_NUM_THREADS"] = threads
    return env


def _piper_run(voice: Voice, onnx: Path, config: Path, text: str, length_scale: float) -> tuple[bytes, int]:
    try:
        proc = subprocess.run(piper_command(voice, onnx, config, length_scale), input=text.encode("utf-8"),
                              capture_output=True, timeout=TIMEOUT_SECONDS, env=piper_env(), check=False)
    except subprocess.TimeoutExpired as e:
        raise SpeakError("timeout", 504) from e
    if proc.returncode != 0:
        raise RuntimeError(f"piper terminó con {proc.returncode}: {proc.stderr.decode('utf-8', 'replace')[-300:]}")
    with wave.open(io.BytesIO(proc.stdout)) as w:
        if w.getnchannels() != 1 or w.getsampwidth() != 2:
            raise RuntimeError("piper devolvió un WAV que no es mono de 16 bits")
        return w.readframes(w.getnframes()), w.getframerate()


def encode(pcm: bytes, rate: int, fmt: str) -> bytes:
    """PCM s16 mono → OGG/Opus (48 kHz, ~24 kbps) o M4A (AAC, 24 kHz, ~32 kbps). PyAV remuestrea y arma los cuadros."""
    container, codec, out_rate, bit_rate = (("ogg", "libopus", 48000, 24000) if fmt == "ogg_opus"
                                            else ("mp4", "aac", 24000, 32000))
    samples = np.frombuffer(pcm, dtype=np.int16).reshape(1, -1)
    frame = av.AudioFrame.from_ndarray(samples, format="s16", layout="mono")
    frame.sample_rate = rate
    out = io.BytesIO()
    with av.open(out, mode="w", format=container) as c:
        stream = c.add_stream(codec, rate=out_rate, layout="mono")
        stream.bit_rate = bit_rate
        for packet in stream.encode(frame):
            c.mux(packet)
        for packet in stream.encode(None):
            c.mux(packet)
    return out.getvalue()


def clean_text(text: str) -> str:
    """Una sola línea sin espacios de más: Piper dice cada línea por separado y el hub ya quitó lo que no se dice."""
    return re.sub(r"\s+", " ", text).strip()


class Speaker:
    """Las voces, cada una descargada una vez y en segundo plano. Estados: idle, loading, ready, failed."""

    def __init__(self, catalog: Catalog | None = None, runner: Runner | None = None,
                 downloader: Callable[[Voice, str], None] | None = None, root: Path | None = None) -> None:
        self.catalog = catalog or load_catalog()
        self._root = root
        self._runner = runner or _piper_run
        self._download = downloader or (lambda voice, source: download(voice, source, self._root))
        self._state = {k: {"state": "idle", "error": None, "failed_at": 0.0} for k in self.catalog.voices}
        self._lock = threading.Lock()
        self._busy = threading.Semaphore(1)

    def voice(self, key: str) -> Voice | None:
        return self.catalog.voices.get(key or self.catalog.default)

    def ensure(self, key: str) -> str:
        """Empieza a descargar si hace falta y dice en qué estado está (no espera)."""
        voice = self.catalog.voices[key]
        with self._lock:
            st = self._state[key]
            if st["state"] in ("idle", "failed") and is_cached(voice, self._root):
                st.update(state="ready", error=None)
            if st["state"] == "failed" and time.time() - st["failed_at"] >= RETRY_SECONDS:
                st["state"] = "idle"
            if st["state"] == "idle":
                st["state"] = "loading"
                threading.Thread(target=self._load, args=(voice,), name=f"igr-voice-{key}", daemon=True).start()
            return st["state"]

    def _load(self, voice: Voice) -> None:
        try:
            self._download(voice, self.catalog.source)
            state = {"state": "ready", "error": None}
        except Exception as e:  # noqa: BLE001 — se reporta en /v1/voices y se reintenta luego
            state = {"state": "failed", "error": f"{type(e).__name__}: {str(e)[:300]}", "failed_at": time.time()}
        with self._lock:
            # Las voces que comparten modelo (dos hablantes del mismo) quedan listas juntas.
            for key, other in self.catalog.voices.items():
                if other.model == voice.model:
                    self._state[key].update(state)

    def status(self) -> dict[str, dict]:
        with self._lock:
            return {k: {"state": s["state"], "error": s["error"], "cached": is_cached(self.catalog.voices[k], self._root)}
                    for k, s in self._state.items()}

    def speak(self, key: str, text: str, speed: float, fmt: str) -> tuple[bytes, str, float]:
        voice = self.catalog.voices[key]
        if fmt not in FORMATS:
            raise SpeakError("bad_format")
        if not MIN_SPEED <= speed <= MAX_SPEED:
            raise SpeakError("bad_speed")
        text = clean_text(text)
        if text == "":
            raise SpeakError("empty")
        if len(text) > MAX_CHARS:
            raise SpeakError("too_long")
        if not self._busy.acquire(timeout=TIMEOUT_SECONDS):
            raise SpeakError("timeout", 504)
        try:
            paths = files_of(voice, self._root)
            try:
                pcm, rate = self._runner(voice, paths["onnx"], paths["json"], text, round(1.0 / speed, 3))
            except SpeakError:
                raise
            except Exception as e:  # noqa: BLE001 — el programa aparte falló: el hub manda el texto
                raise SpeakError("error", 500) from e
        finally:
            self._busy.release()
        seconds = len(pcm) / 2 / rate if rate > 0 else 0.0
        if seconds <= 0:
            raise SpeakError("empty")
        if seconds > MAX_SECONDS:
            raise SpeakError("too_long")
        return encode(pcm, rate, fmt), FORMATS[fmt], round(seconds, 1)


SPEAKER = Speaker()
