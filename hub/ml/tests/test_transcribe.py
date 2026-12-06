"""Notas de voz (0.16.0): con un modelo de prueba, sin descargar Whisper."""
import time

from fastapi.testclient import TestClient

import app.main as main
from app import transcribe as voice
from app.transcribe import Transcriber

HEADERS = {"X-IGR-ML-Token": "secreto"}


class FakeSpeech:
    """«Lee» el audio: los bytes son el texto; `LARGO` dura 10 minutos y `ROTO` no se puede decodificar."""

    def __init__(self, name):
        self.name = name

    def transcribe(self, audio, language):
        data = audio.read().decode()
        if data == "ROTO":
            raise ValueError("Invalid data found when processing input")
        duration = 600.0 if data == "LARGO" else 4.2
        return (piece for piece in data.split("|")), duration, language


def ready(monkeypatch, model="base", loader=FakeSpeech):
    transcriber = Transcriber(loader=loader)
    monkeypatch.setattr(voice, "TRANSCRIBER", transcriber)
    transcriber.ensure(model)
    for _ in range(100):
        if transcriber.status()[model]["state"] != "loading":
            break
        time.sleep(0.01)
    return transcriber


def test_transcribe_el_audio_crudo(monkeypatch):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")
    ready(monkeypatch)
    res = TestClient(main.app).post("/v1/transcribe?language=es&model=base&max_seconds=300", content="Hola, | ¿tienen el galón azul?",
                                    headers=HEADERS | {"Content-Type": "audio/ogg"})
    assert res.status_code == 200
    assert res.json() == {"text": "Hola, ¿tienen el galón azul?", "language": "es", "duration": 4.2, "model": "base"}


def test_exige_token_y_un_modelo_conocido(monkeypatch):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")
    ready(monkeypatch)
    client = TestClient(main.app)
    assert client.post("/v1/transcribe", content="hola").status_code == 401
    res = client.post("/v1/transcribe?model=large-v3", content="hola", headers=HEADERS)
    assert res.status_code == 422 and res.json()["detail"]["reason"] == "unsupported"
    res = client.post("/v1/transcribe", content=b"", headers=HEADERS)
    assert res.status_code == 422 and res.json()["detail"]["reason"] == "empty"


def test_dice_por_que_no_pudo(monkeypatch):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")
    ready(monkeypatch)
    client = TestClient(main.app)
    res = client.post("/v1/transcribe?max_seconds=300", content="LARGO", headers=HEADERS)
    assert res.status_code == 422 and res.json()["detail"]["reason"] == "too_long"
    res = client.post("/v1/transcribe", content="ROTO", headers=HEADERS)
    assert res.status_code == 422 and res.json()["detail"]["reason"] == "unsupported"
    res = client.post("/v1/transcribe", content=" | ", headers=HEADERS)
    assert res.status_code == 422 and res.json()["detail"]["reason"] == "empty"
    monkeypatch.setattr(voice, "MAX_BYTES", 4)
    res = client.post("/v1/transcribe", content="hola mundo", headers=HEADERS)
    assert res.status_code == 413 and res.json()["detail"]["reason"] == "too_large"


def test_503_mientras_carga_y_el_estado_de_cada_modelo(monkeypatch):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")

    def slow(name):
        time.sleep(0.3)
        return FakeSpeech(name)

    transcriber = Transcriber(loader=slow)
    monkeypatch.setattr(voice, "TRANSCRIBER", transcriber)
    client = TestClient(main.app)
    res = client.post("/v1/transcribe?model=small", content="hola", headers=HEADERS)
    assert res.status_code == 503 and res.json()["detail"]["status"] == "loading"
    status = client.get("/v1/transcribe/status", headers=HEADERS).json()
    assert status["models"]["small"]["state"] == "loading" and status["models"]["base"]["state"] == "idle"
    for _ in range(100):
        if transcriber.status()["small"]["state"] == "ready":
            break
        time.sleep(0.01)
    assert client.post("/v1/transcribe?model=small", content="ya", headers=HEADERS).json()["text"] == "ya"


def test_un_modelo_que_no_carga_queda_fallido_con_el_motivo(monkeypatch):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")

    def broken(name):
        raise OSError("sin red")

    ready(monkeypatch, loader=broken)
    status = TestClient(main.app).get("/v1/transcribe/status", headers=HEADERS).json()
    assert status["models"]["base"]["state"] == "failed" and "sin red" in status["models"]["base"]["error"]


def _opus_note(seconds: float = 1.0) -> bytes:
    """Una nota de voz como las de WhatsApp (OGG con Opus, mono, 16 kHz): un tono, hecho aquí mismo con PyAV."""
    import io
    import math

    import av
    import numpy as np

    out = io.BytesIO()
    with av.open(out, mode="w", format="ogg") as container:
        stream = container.add_stream("libopus", rate=16000)
        stream.layout = "mono"
        rate = 16000
        samples = np.array([0.2 * math.sin(2 * math.pi * 440 * i / rate) for i in range(int(rate * seconds))], dtype=np.float32)
        frame = av.AudioFrame.from_ndarray(samples.reshape(1, -1), format="flt", layout="mono")
        frame.sample_rate = rate
        for packet in stream.encode(frame):
            container.mux(packet)
        for packet in stream.encode(None):
            container.mux(packet)
    return out.getvalue()


def test_faster_whisper_lee_una_nota_ogg_opus_con_la_pyav_instalada():
    """Regresión (0.20.0): con PyAV 19, `decode_audio` de faster-whisper fallaba antes de leer el audio y toda nota
    de voz salía como «unsupported». Decodifica una nota real con las versiones del uv.lock (sin descargar el modelo)."""
    import io

    from faster_whisper import decode_audio

    audio = decode_audio(io.BytesIO(_opus_note(1.0)), sampling_rate=16000)
    assert 15000 < len(audio) < 17500


def test_un_error_del_programa_no_se_esconde_como_formato_no_compatible(monkeypatch):
    class Broken(FakeSpeech):
        def transcribe(self, audio, language):
            raise TypeError("open() got an unexpected keyword argument 'metadata_errors'")

    transcriber = ready(monkeypatch, loader=Broken)
    try:
        transcriber.transcribe("base", b"hola", "es", 300)
    except TypeError:
        pass
    else:
        raise AssertionError("el TypeError se escondió como «unsupported»")
