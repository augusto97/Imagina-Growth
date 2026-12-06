# hub/ml — servicio de predicciones y de vectores de texto

FastAPI con BG/NBD (P(activo), compras esperadas a 90 y 365 días) y Gamma-Gamma
(valor por compra → CLV a 12 meses), implementados con numpy y scipy
(`app/models.py`, con las referencias; el ajuste en `app/clv.py`). El hub lo llama desde
`igr:predictions:train` (hub/CLAUDE.md §12, inteligencia.md §4).

Desde la 0.7.0 también da los vectores de texto de la búsqueda por significado de la
biblioteca del agente (`app/embed.py`, inteligencia.md §6.8): el modelo local multilingüe
`paraphrase-multilingual-MiniLM-L12-v2` (ONNX cuantizado con fastembed, 384 dimensiones),
que se descarga la primera vez a `IGR_ML_MODELS_DIR` (en el servidor, `/opt/growth/shared/models`,
~240 MB) y se carga en segundo plano (~600 MB de memoria). Por eso corre en **un solo proceso**
de uvicorn: los ajustes de predicciones van en procesos hijos (`IGR_ML_FIT_PROCESSES`, 2 por
defecto) que se cierran al terminar cada uno.

- `GET /health`
- `POST /v1/clv/fit` con `X-IGR-ML-Token` (= `IGR_ML_TOKEN`): ajusta con la historia
  hasta el corte, valida contra el periodo de reserva y vuelve a ajustar con todo.
- `POST /v1/embed {texts: [...], kind: "query"|"passage"}` (hasta 64 textos, recortados a
  2.000 caracteres): vectores de norma 1. Mientras el modelo carga responde 503 sin esperar.
- `GET /v1/embed/status`: `idle`, `loading`, `ready` o `failed` (con el error), sin cargarlo.

Las dependencias están en `pyproject.toml`, fijadas en `uv.lock` (se instalan con
[uv](https://docs.astral.sh/uv/)):

```bash
uv sync --frozen                 # entorno .venv con las dependencias de desarrollo
uv run --frozen pytest -q
IGR_ML_TOKEN=dev uv run --frozen uvicorn app.main:app --port 8095
```

Para cambiar una versión, edita `pyproject.toml` y corre `uv lock`; el `uv.lock` va en el repositorio.

En producción (docs/despliegue.md) el paquete de versión trae `pyproject.toml` y `uv.lock`; el
actualizador crea el entorno en el servidor con `uv sync --frozen --no-dev` y el servicio
`growth-ml` corre uvicorn en `127.0.0.1:8095` con un proceso (`infra/bin/growth-ml`).
