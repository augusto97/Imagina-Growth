"""Vectores de texto (0.7.0): con un modelo de prueba, sin descargar nada."""
import time

import numpy as np
from fastapi.testclient import TestClient

import app.main as main
from app.embed import Embedder


class FakeModel:
    """Un vector por palabra conocida: «envío» y «domicilio» comparten dimensión (sinónimos)."""

    WORDS = {"envio": 0, "domicilio": 0, "pago": 1, "nequi": 1, "garantia": 2}

    def embed(self, texts):
        out = []
        for t in texts:
            v = np.zeros(4, dtype=np.float32)
            for w in t.lower().replace("í", "i").split():
                v[self.WORDS.get(w.strip("¿?.,"), 3)] += 1
            out.append(v * 3)  # sin normalizar: el servicio normaliza
        return np.array(out)


def ready(monkeypatch, loader=FakeModel):
    embedder = Embedder(loader=loader)
    monkeypatch.setattr(main, "EMBEDDER", embedder)
    embedder.ensure()
    for _ in range(100):
        if embedder.state != "loading":
            break
        time.sleep(0.01)
    return embedder


def test_vectores_de_norma_uno_y_sinonimos_cerca(monkeypatch):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")
    ready(monkeypatch)
    res = TestClient(main.app).post("/v1/embed", json={"texts": ["¿hacen domicilio?", "envio gratis", "pago con nequi"], "kind": "query"},
                                    headers={"X-IGR-ML-Token": "secreto"})
    assert res.status_code == 200
    data = res.json()
    v = np.array(data["vectors"])
    assert data["dims"] == 4 and v.shape == (3, 4) and "MiniLM" in data["model"]
    assert np.allclose(np.linalg.norm(v, axis=1), 1, atol=1e-5)
    assert v[0] @ v[1] > v[0] @ v[2]


def test_exige_token_y_limita_el_pedido(monkeypatch):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")
    ready(monkeypatch)
    client = TestClient(main.app)
    assert client.post("/v1/embed", json={"texts": ["hola"]}, headers={"X-IGR-ML-Token": "otro"}).status_code == 401
    assert client.post("/v1/embed", json={"texts": []}, headers={"X-IGR-ML-Token": "secreto"}).status_code == 422
    assert client.post("/v1/embed", json={"texts": ["a"] * 65}, headers={"X-IGR-ML-Token": "secreto"}).status_code == 422


def test_mientras_carga_responde_503_sin_esperar_y_luego_responde(monkeypatch):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")

    def slow():
        time.sleep(0.3)
        return FakeModel()

    embedder = Embedder(loader=slow)
    monkeypatch.setattr(main, "EMBEDDER", embedder)
    client = TestClient(main.app)
    started = time.time()
    res = client.post("/v1/embed", json={"texts": ["hola"]}, headers={"X-IGR-ML-Token": "secreto"})
    assert res.status_code == 503 and res.json()["detail"]["status"] == "loading" and time.time() - started < 0.25
    assert client.get("/v1/embed/status", headers={"X-IGR-ML-Token": "secreto"}).json()["status"] == "loading"
    time.sleep(0.5)
    assert client.post("/v1/embed", json={"texts": ["hola"]}, headers={"X-IGR-ML-Token": "secreto"}).status_code == 200


def test_si_la_carga_falla_lo_dice_y_no_reintenta_en_cada_pedido(monkeypatch):
    monkeypatch.setenv("IGR_ML_TOKEN", "secreto")
    calls = []

    def broken():
        calls.append(1)
        raise OSError("sin red")

    ready(monkeypatch, loader=broken)
    client = TestClient(main.app)
    res = client.post("/v1/embed", json={"texts": ["hola"]}, headers={"X-IGR-ML-Token": "secreto"})
    assert res.status_code == 503 and res.json()["detail"]["status"] == "failed" and "sin red" in res.json()["detail"]["error"]
    client.post("/v1/embed", json={"texts": ["hola"]}, headers={"X-IGR-ML-Token": "secreto"})
    assert len(calls) == 1
