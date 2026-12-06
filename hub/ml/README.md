# hub/ml — servicio de predicciones, vectores de texto y voz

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

Desde la 0.16.0 pasa las notas de voz a texto (`app/transcribe.py`, `POST /v1/transcribe`) y desde la
0.24.0 le pone voz al agente (`app/speak.py`, docs/diseno/voz.md §3.5):

- `POST /v1/speak {text, voice, speed, format}` (`format`: `ogg_opus` para las notas de voz de WhatsApp o
  `m4a` para la web; `speed` de 0,8 a 1,25; texto de hasta 1.500 caracteres y audio de hasta 90 s): el
  audio, con la duración en `X-Igr-Seconds`. Mientras la voz se descarga responde 503 y el hub manda el texto.
- `GET /v1/voices`: el catálogo con el estado de cada voz (`idle`, `loading`, `ready`, `failed`) y
  `POST /v1/voices/{voz}/install` para descargarla antes de usarla.

Las voces son de [Piper](https://github.com/OHF-Voice/piper1-gpl) (`app/voices.json`: nombre, acento,
género, sha256 y licencias del modelo, de los datos y del modelo base; solo entran las que permiten uso
comercial y `tests/test_speak.py` lo revisa). Se bajan una vez de `rhasspy/piper-voices` en la revisión
fijada (o de `IGR_ML_PIPER_SOURCE`) a `IGR_ML_MODELS_DIR/piper` (~60–75 MB cada una) y se verifican con
su sha256. Piper es GPL-3.0: corre como programa aparte (`python -m piper`, ~1 s por respuesta con la
carga incluida), sin el token del servicio en su entorno, y el código del servicio nunca lo importa.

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
