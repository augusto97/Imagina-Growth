"""Voz del agente (0.24.0, docs/diseno/voz.md §3.5): con un sintetizador de prueba, sin descargar voces ni correr Piper."""
import hashlib
import io
import json
import re
import time

import av
import numpy as np
import pytest
from fastapi.testclient import TestClient

import app.main as main
from app import speak
from app.speak import ALLOWED_LICENSES, SpeakError, Speaker, Voice

HEADERS = {"X-IGR-ML-Token": "secreto"}


def tone(seconds=1.0, rate=22050):
    """Un tono de 440 Hz en PCM s16 mono, como lo devuelve Piper."""
    t = np.arange(int(seconds * rate)) / rate
    return (np.sin(2 * np.pi * 440 * t) * 12000).astype(np.int16).tobytes(), rate


class FakeRunner:
    """«Dice» el texto: `LARGO` dura 100 s, `FALLA` hace fallar al programa y `LENTO` se pasa del tiempo."""

    def __init__(self):
        self.calls = []

    def __call__(self, voice, onnx, config, text, length_scale):
        self.calls.append((voice.key, text, length_scale))
        if text == "FALLA":
            raise RuntimeError("piper terminó con 1")
        if text == "LENTO":
            raise SpeakError("timeout", 504)
        return tone(100.0 if text == "LARGO" else 1.0)


def ready(monkeypatch, tmp_path, runner=None, downloader=None):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")
    monkeypatch.setattr(speak, "engine_available", lambda: True)
    speaker = Speaker(runner=runner or FakeRunner(), downloader=downloader or (lambda voice, source: None), root=tmp_path)
    monkeypatch.setattr(speak, "SPEAKER", speaker)
    for key in speaker.catalog.voices:
        speaker.ensure(key)
    for _ in range(200):
        if all(s["state"] != "loading" for s in speaker.status().values()):
            break
        time.sleep(0.01)
    return speaker


def decode(data):
    container = av.open(io.BytesIO(data))
    stream = container.streams.audio[0]
    samples = sum(frame.samples for frame in container.decode(stream))
    return stream.codec_context.name, stream.rate, stream.channels, samples / stream.rate


def test_el_catalogo_solo_trae_voces_con_licencia_comercial():
    data = json.loads(speak.CATALOG_FILE.read_text(encoding="utf-8"))
    keys = [v["key"] for v in data["voices"]]
    assert len(keys) == len(set(keys)) and data["default"] in keys
    assert data["source"].startswith("https://") and re.search(r"/resolve/[0-9a-f]{40}$", data["source"])
    for v in data["voices"]:
        assert set(v["license"]) == {"model", "data", "base"}, v["key"]
        assert set(v["license"].values()) <= ALLOWED_LICENSES, v["key"]
        assert v["attribution"].strip() != ""
        assert v["accent"] in {"MX", "ES", "AR", "CO", "CL", "PE", "VE", "US"} and v["gender"] in {"female", "male"}
        assert all(re.fullmatch(r"[0-9a-f]{64}", h) for h in v["sha256"].values()) and set(v["sha256"]) == {"onnx", "json"}
        assert v["speaker"] is None or isinstance(v["speaker"], int)
    # Al menos una voz femenina y una de Latinoamérica.
    assert any(v["gender"] == "female" for v in data["voices"]) and any(v["accent"] == "MX" for v in data["voices"])


@pytest.mark.parametrize("fmt,codec,rate", [("ogg_opus", "opus", 48000), ("m4a", "aac", 24000)])
def test_devuelve_audio_que_se_puede_volver_a_leer(monkeypatch, tmp_path, fmt, codec, rate):
    runner = FakeRunner()
    ready(monkeypatch, tmp_path, runner)
    res = TestClient(main.app).post("/v1/speak", json={"text": "Hola,\n  ¿en qué te ayudo?", "voice": "aldo", "speed": 1.1,
                                                       "format": fmt}, headers=HEADERS)
    assert res.status_code == 200
    assert res.headers["content-type"] == speak.FORMATS[fmt]
    assert res.headers["x-igr-seconds"] == "1.0" and res.headers["x-igr-voice"] == "aldo"
    assert res.headers["cache-control"] == "no-store"
    name, got_rate, channels, seconds = decode(res.content)
    assert (name, got_rate, channels) == (codec, rate, 1)
    assert abs(seconds - 1.0) < 0.1
    # Una sola línea (Piper dice cada línea aparte) y la velocidad como length_scale.
    assert runner.calls == [("aldo", "Hola, ¿en qué te ayudo?", round(1 / 1.1, 3))]


def test_sin_voz_usa_la_de_por_defecto(monkeypatch, tmp_path):
    runner = FakeRunner()
    speaker = ready(monkeypatch, tmp_path, runner)
    res = TestClient(main.app).post("/v1/speak", json={"text": "Hola"}, headers=HEADERS)
    assert res.status_code == 200 and res.headers["content-type"] == "audio/ogg"
    assert runner.calls[0][0] == speaker.catalog.default


def test_exige_token_y_dice_por_que_no_pudo(monkeypatch, tmp_path):
    ready(monkeypatch, tmp_path)
    client = TestClient(main.app)
    assert client.post("/v1/speak", json={"text": "hola"}).status_code == 401
    assert client.get("/v1/voices").status_code == 401

    def reason(body, status=422):
        res = client.post("/v1/speak", json=body, headers=HEADERS)
        assert res.status_code == status, res.text
        return res.json()["detail"]["reason"]

    assert reason({"text": "hola", "voice": "nadie"}) == "unknown_voice"
    assert reason({"text": "  \n "}) == "empty"
    assert reason({"text": "a" * (speak.MAX_CHARS + 1)}) == "too_long"
    assert reason({"text": "hola", "speed": 2}) == "bad_speed"
    assert reason({"text": "hola", "format": "mp3"}) == "bad_format"
    assert reason({"text": "LARGO"}) == "too_long"
    assert reason({"text": "FALLA"}, 500) == "error"
    assert reason({"text": "LENTO"}, 504) == "timeout"


def test_503_mientras_descarga_y_el_estado_de_cada_voz(monkeypatch, tmp_path):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")
    monkeypatch.setattr(speak, "engine_available", lambda: True)

    def slow(voice, source):
        time.sleep(0.3)

    speaker = Speaker(runner=FakeRunner(), downloader=slow, root=tmp_path)
    monkeypatch.setattr(speak, "SPEAKER", speaker)
    client = TestClient(main.app)
    res = client.post("/v1/speak", json={"text": "hola", "voice": "elena"}, headers=HEADERS)
    assert res.status_code == 503 and res.json()["detail"]["status"] == "loading"
    body = client.get("/v1/voices", headers=HEADERS).json()
    assert body["engine"] == "piper" and body["available"] is True and body["default"] == "aldo"
    states = {v["key"]: v["state"] for v in body["voices"]}
    # Elena y Hugo son dos hablantes del mismo modelo: se descargan juntos.
    assert states["elena"] == "loading" and states["aldo"] == "idle"
    for _ in range(100):
        if speaker.status()["elena"]["state"] == "ready":
            break
        time.sleep(0.02)
    assert speaker.status()["elena"]["state"] == "ready" and speaker.status()["hugo"]["state"] == "ready"
    assert client.post("/v1/speak", json={"text": "hola", "voice": "hugo"}, headers=HEADERS).status_code == 200
    res = client.post("/v1/voices/david/install", headers=HEADERS)
    assert res.status_code == 200 and res.json()["voice"] == "david"
    assert client.post("/v1/voices/nadie/install", headers=HEADERS).status_code == 404


def test_sin_piper_instalado_responde_503(monkeypatch, tmp_path):
    ready(monkeypatch, tmp_path)
    monkeypatch.setattr(speak, "engine_available", lambda: False)
    res = TestClient(main.app).post("/v1/speak", json={"text": "hola"}, headers=HEADERS)
    assert res.status_code == 503 and res.json()["detail"]["status"] == "missing"


def test_la_descarga_revisa_el_sha256(tmp_path):
    source = tmp_path / "fuente"
    (source / "es" / "x").mkdir(parents=True)
    (source / "es" / "x" / "voz.onnx").write_bytes(b"modelo")
    (source / "es" / "x" / "voz.onnx.json").write_bytes(b"{}")
    good = Voice(key="v", name="V", accent="MX", gender="female", model="voz", path="es/x", speaker=None, size=6,
                 sha256={"onnx": hashlib.sha256(b"modelo").hexdigest(), "json": hashlib.sha256(b"{}").hexdigest()},
                 license={"model": "MIT", "data": "CC0-1.0", "base": "CC0-1.0"}, attribution="prueba")
    root = tmp_path / "piper"
    assert not speak.is_cached(good, root)
    speak.download(good, source.as_uri(), root)
    assert speak.is_cached(good, root)
    assert (root / "voz.onnx").read_bytes() == b"modelo"

    bad = Voice(**{**good.__dict__, "model": "voz", "sha256": {"onnx": "0" * 64, "json": good.sha256["json"]}})
    other = tmp_path / "otra"
    with pytest.raises(ValueError, match="sha256"):
        speak.download(bad, source.as_uri(), other)
    assert not (other / "voz.onnx").exists() and not (other / "voz.onnx.part").exists()
    assert not speak.is_cached(bad, other)


def test_falla_la_descarga_y_lo_reporta(monkeypatch, tmp_path):
    def broken(voice, source):
        raise OSError("sin red")

    speaker = ready(monkeypatch, tmp_path, downloader=broken)
    status = speaker.status()["aldo"]
    assert status["state"] == "failed" and "sin red" in status["error"] and status["cached"] is False
    res = TestClient(main.app).post("/v1/speak", json={"text": "hola"}, headers=HEADERS)
    assert res.status_code == 503 and res.json()["detail"]["status"] == "failed"


def test_el_programa_aparte_no_recibe_el_token(monkeypatch, tmp_path):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")
    monkeypatch.setenv("IGR_ML_MODELS_DIR", str(tmp_path))
    env = speak.piper_env()
    assert "IGR_ML_TOKEN" not in env and "secreto" not in env.values()
    catalog = speak.load_catalog()
    cmd = speak.piper_command(catalog.voices["elena"], tmp_path / "m.onnx", tmp_path / "m.onnx.json", 0.909)
    assert cmd[1:3] == ["-m", "piper"] and cmd[-2:] == ["-s", "1"] and "0.909" in cmd
    assert "-s" not in speak.piper_command(catalog.voices["aldo"], tmp_path / "m.onnx", tmp_path / "m.onnx.json", 1.0)


@pytest.mark.skipif(not speak.engine_available(), reason="sin piper-tts instalado")
def test_con_piper_de_verdad_si_la_voz_ya_esta(tmp_path):
    """Solo corre donde la voz por defecto ya se descargó (IGR_ML_MODELS_DIR): no baja 60 MB en cada prueba."""
    catalog = speak.load_catalog()
    voice = catalog.voices[catalog.default]
    if not speak.is_cached(voice):
        pytest.skip("la voz por defecto no está descargada")
    audio, mime, seconds = Speaker(catalog=catalog).speak(voice.key, "Hola, ¿en qué te ayudo?", 1.0, "ogg_opus")
    assert mime == "audio/ogg" and 0.5 < seconds < 5
    assert decode(audio)[0] == "opus"
