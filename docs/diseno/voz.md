# Voz: el agente responde con nota de voz (0.24.0)

> Parte de la hoja de ruta de `docs/estrategia.md` §8. Lee antes `docs/inteligencia.md` §6.13 (notas de voz transcritas,
> 0.16.0), `docs/diseno/chat-web.md` (0.21.0), `docs/diseno/varios-agentes.md` (0.23.0) y `hub/CLAUDE.md` §8 y §12.
> Métrica que mueve: chats resueltos.

---

## 1. Qué es

En LATAM mucha gente escribe por WhatsApp con notas de voz y espera que le respondan igual. Desde la 0.16.0 el agente
**entiende** las notas de voz. En la 0.24.0 también **responde con voz**: a quien le habla con una nota de voz, el
agente le contesta con una nota de voz con la voz que eligió el negocio. En el chat de la web, el visitante puede
escuchar cada respuesta.

Decisiones de producto:

- **Espejo, no imposición.** Por defecto responde con voz solo a quien le mandó una nota de voz. Lo demás sigue en
  texto.
- **Lo que se lee mejor va escrito.** Un enlace, un precio con decimales, una lista, unos botones o un código de cupón se
  mandan **también** por escrito (o solo por escrito si la respuesta es casi todo eso). Una respuesta larga va en texto.
- **Nunca se pierde una respuesta.** Si la voz no se puede generar a tiempo, sale el texto.
- **Voz sintetizada local por defecto**, en el servicio de ML de la plataforma, igual que la transcripción. Así no hay
  costo por mensaje ni datos del cliente hacia terceros. Opcionalmente, un proveedor compatible con `/audio/speech`.
- **Honesta.** Es la voz del asistente virtual (el agente ya lo dice). No hay clonación de voces de personas reales.
- Las llamadas de WhatsApp quedan para después, cuando Meta abra la API en la región **[verificar]**.

## 2. Cómo se ve

- **Estudio del agente → Cómo habla → «Voz»** (por agente desde la 0.23.0; los demás agentes usan la del principal si
  no la cambian):
  - «Responder con voz»: *No* · *Cuando el cliente manda una nota de voz* (recomendado).
  - «Voz»: tarjetas con cada voz disponible (nombre, acento —México, España, Argentina…—, femenina o masculina) y
    «Escuchar» con una frase del negocio («Hola, soy Laura, de Tienda Aurora. ¿En qué te ayudo?»). Velocidad: un poco
    más lenta, normal, un poco más rápida.
  - «Enviar también por escrito»: *Cuando hay enlaces, precios, listas o botones* (recomendado) · *Siempre* · *Nunca*.
  - Aviso si la voz no está disponible en la instalación (motivo en palabras y, para el administrador de la plataforma,
    «Configurar la voz»).
- **Pruébalo**: interruptor «El cliente mandó una nota de voz»; la respuesta aparece con el reproductor, el texto que se
  dijo y, si aplica, el mensaje escrito que la acompaña.
- **Bandeja**: la respuesta con voz se ve como una nota de voz saliente (reproductor con su duración) con «La IA
  respondió con voz» y el texto debajo, plegable. Si salió solo el texto por un fallo de la voz, una línea lo dice («No
  se pudo generar la voz: se envió por escrito»).
- **Chat de la web**: cada respuesta del agente tiene «🔊 Escuchar» si el negocio lo enciende en el editor del chat
  («Leer las respuestas en voz alta»: botón en cada respuesta). No suena solo: lo decide el visitante.
- **Plataforma → Ajustes → IA → «Voz del agente»**: motor (*Local* · *Proveedor externo* · *Apagada*), voces instaladas
  y su estado (descargando, lista, error), voz por defecto y, para el proveedor externo, URL, clave, modelo y voces. La
  revisión de la instalación suma `media.voice`.

## 3. Hub

### 3.1 Ajustes

- `ai_agent_settings.voice` (JSON, migración nueva; en `AgentConfig::DRAFT_FIELDS` y, desde la 0.23.0, en lo que un
  agente puede personalizar) y `AgentSettings::voiceRules()`: `mode` (`off` | `mirror`, `off` por defecto), `voice`
  (clave del catálogo; vacío = la de la plataforma), `speed` (`0.9` | `1.0` | `1.1`), `also_text` (`auto` | `always` |
  `never`, `auto`), `web` (`off` | `button`, `off`).
- Plataforma (`PlatformSettingsRegistry`, sección `ai`): `ai.voice_engine` (`local` | `api` | `off`, `local`),
  `ai.voice_default`, `ai.voice_api_url`, `ai.voice_api_key` (secreto), `ai.voice_api_model`, `ai.voice_max_chars`
  (600), `ai.voice_daily_limit` (300 por espacio de trabajo). `config/igr-ai.php` → `voice`.

### 3.2 Generar la voz

- Contrato `Voice\VoiceSynthesizer` (`Inbox\Understanding\Voice`, junto a `Transcription`): `synthesize(string $text,
  string $voice, float $speed, string $format): SynthesizedAudio` (`bytes`, `mime`, `seconds`, `voice`, `engine`) y
  `catalog(): VoiceCatalog` (motor, estado de la voz por defecto —`ready`, `loading`, `idle`, `failed`— o del motor
  —`off`, `missing`, `down`, `incomplete`—, la voz por defecto y cada voz con su estado; `resolve()` cae a la de por
  defecto si la elegida ya no está). Las fallas son `SynthesisFailed` con `unavailable`, `timeout` o `error` (el cupo
  agrega `limit`). `VoiceSynthesis` es **la** regla común: motor, voz de la plataforma, velocidades (0,9 / 1 / 1,1; el
  servicio admite de 0,8 a 1,25), formatos y el cupo diario. Implementaciones:
  - `LocalSynthesizer`: `POST {IGR_ML_URL}/v1/speak` (JSON `{text, voice, speed, format}`, con `IGR_ML_TOKEN`) y
    `GET /v1/voices`; si el servicio ya no tiene la voz guardada (`unknown_voice`), repite una vez con la suya.
    `install($voz)` empieza la descarga (`POST /v1/voices/{voz}/install`). Tiempo máximo `igr-ai.voice.timeout` (20 s).
  - `ApiSynthesizer`: compatible con `POST /audio/speech` (`model`, `input`, `voice`, `response_format` `opus` o `aac`,
    `speed`) con `SafeHttp`; las voces son las de `ai.voice_api_voices` (separadas por comas) y la duración se lee del
    OGG o del AAC (ADTS) con `AudioDuration`.
  - `ConfiguredSynthesizer` elige por `ai.voice_engine`. `Testing\FakeVoiceSynthesizer::install()` en las pruebas.
- Plataforma → Ajustes → IA: `info.voice` con el catálogo, `POST /api/platform/settings/ai/voice/test {voice?}` (una frase
  de prueba en `m4a`, o 422 con el motivo en palabras) y `POST /api/platform/settings/ai/voices/{voz}/install`, con
  auditoría (`platform.voice_tested`, `platform.voice_installed`). La revisión de la instalación es `media.voice`.
- Formatos: `ogg_opus` (mono, 48 kHz, ~24 kbps) para WhatsApp; `m4a` (AAC, mono, ~32 kbps) para la web y los canales
  que no muestran Opus.
- `Inbox\Understanding\Voice\SpeechText::for(string $reply, Workspace $ws, alsoText, maxChars, hasButtons): SpeechPlan`
  (`spoken`, `writtenToo`, `textOnly`, `reasons`; `plan()` sin el espacio de trabajo, para las pruebas) es **la** regla de
  qué se dice y qué se escribe:
  - quita el formato de WhatsApp (`*negrita*`, `_cursiva_`, viñetas), los emojis y las opciones numeradas;
  - cambia los enlaces por «te dejo el enlace por escrito»;
  - dice las cifras de dinero en palabras en la moneda del espacio de trabajo (`NumberFormatter` con `SPELLOUT` de
    `intl`: «$85.000» → «ochenta y cinco mil pesos»; MXN «pesos», USD «dólares»), las horas («3:30 p. m.» → «tres y
    treinta de la tarde») y los porcentajes;
  - un teléfono, una guía o un código de cupón no se dicen: «te lo dejo por escrito»;
  - `writtenToo`: `true` con `also_text = always`, o con `auto` si hay enlaces, botones, listas, códigos, más de dos
    cifras de dinero o una cifra con decimales; `voiceOnly` si nada de eso;
  - `textOnly`: la respuesta pasa de `ai.voice_max_chars`, lleva botones que hay que tocar, es más de la mitad enlaces o
    códigos, es una lista de más de seis renglones o queda vacía al quitarlos; con `also_text = never`, también si trae
    algo que solo se puede leer (un enlace o un código no se dicen ni se escriben: mejor solo el texto).
  - lo escrito se dice según lo que viene antes: «Tu cupón es X» → «Tu cupón te lo dejo por escrito»; «el cupón X» →
    «el cupón que te dejo por escrito»; «Entra a X» → «Entra al enlace que te dejo por escrito»; «aquí: X» → «aquí: te
    dejo el enlace por escrito». Un separador seguido de exactamente tres dígitos es de miles en cualquier moneda.
  Las cifras dichas salen de la misma respuesta que ya pasó por `ReplyGuard` (no se validan de nuevo: la voz no agrega
  hechos).
- Cupo: `ai.voice_daily_limit` por espacio de trabajo y día (Redis `ws:{id}:voice:{día}`); al pasarse, texto.

### 3.3 Responder con voz

- En `SalesAgent::send`, si `voiceRules().mode = mirror`, el mensaje que se atiende es una nota de voz (`type = audio`
  con `payload.transcript`), el canal manda audio (`ChannelCapabilities::sends('audio')`) y no hay respuesta interactiva
  con botones obligatorios:
  1. `SpeechText::for`; si `textOnly`, sale el texto como siempre.
  2. Muestra «grabando audio…» si el driver lo permite (`ShowsTyping` con `recording`; Meta Cloud **[verificar]**).
  3. Genera la voz (dentro del turno, con el tiempo máximo; si falla o tarda, sale el texto y el mensaje guarda
     `payload.voice_failed` con el motivo: `unavailable`, `timeout`, `limit`, `error`).
  4. Guarda el audio con `InboxMedia::putOutbound` (`out/`, nunca un archivo público sin firma) y lo envía
     con `media` de tipo `audio` y `payload.voice = {text, voice, seconds, spoken}` (texto de lo dicho, cifrado como el
     resto del payload). En Meta Cloud: `type: audio` con `voice: true` (OGG/Opus mono; otro formato llega como audio
     común). En Imagina Whats: `sendMedia` con el audio **[verificar que lo muestre como nota de voz]**. Messenger,
     Instagram y Zender todavía no mandan archivos (`ChannelCapabilities::media` vacío): ahí la respuesta va por escrito
     (`no_audio`, sin aviso); cuando manden audio, `VoiceReply::formatFor` les pide `m4a`.
     Los pasos 1, 3 y 4 (sin enviar) los hace `Inbox\Understanding\Voice\VoiceReply::prepare`, que nunca lanza y
     devuelve `VoiceReplyResult` (`voice`, `text` o `failed`, con `media()` para el despachador y `payload()` para el
     mensaje). El despachador, `SendMessageJob` y `MetaCloudDriver` pasan `voice` del archivo hasta Meta.
  5. Si `writtenToo`, después del audio sale el texto completo (con sus enlaces y botones) como un segundo mensaje.
- El agente nunca responde con voz en un seguimiento automático, una plantilla, una campaña ni una confirmación de
  acción (0.22.0): eso es texto.
- Todo cuenta como respuesta de la IA (evento `message` con actor `ai`); la memoria, la calidad y el aprendizaje leen
  `payload.voice.text`.
- Retención: el audio generado vive como los adjuntos salientes (`message_attachments`, `InboxMedia::purge`), con
  `igr:retention:purge` y `DeleteContactData`.

### 3.4 Chat de la web

- Con `voice.web = button`, `GET /p/{clave}/chat/messages` marca las respuestas del agente con `audio: true`. Al tocar
  «🔊 Escuchar», `GET /p/{clave}/chat/messages/{id}/audio?t=<ChatToken>` genera (o reutiliza de la caché, 24 h) el `m4a`
  de ese mensaje y lo sirve con `Cache-Control: private`. Solo para mensajes salientes de la IA de esa conversación;
  límite por IP con hash y por conversación (20 por hora).
- El paquete del navegador (`tracker/widgets/chat.ts`) suma el botón (`type="button"`, en cada respuesta con `audio:
  true`) y un solo `Audio` que se reutiliza y se crea al primer toque (nada suena solo), dentro del tope de tamaño del
  chat (`igr-w-chat.js` ≤ 6 KB gzip; quedó en unos 6,0 KB). El paquete va dentro del plugin (`connector/assets`): el
  botón llega con el plugin **0.1.7**; con la 0.1.6 el chat sigue igual y solo no muestra «Escuchar».

### 3.5 Servicio de ML

- `hub/ml/app/speak.py`: `POST /v1/speak` y `GET /v1/voices`, con el mismo token, semáforo y carga en segundo plano que
  `transcribe.py` (mientras carga una voz, 503 y el hub manda texto).
- Motor: **Piper** (`piper-tts` 1.9.0, ONNX en CPU, ~1 s por respuesta con la carga del modelo incluida). Esa versión
  sale de la rama `piper1-gpl` (GPL-3.0): corre como **programa aparte** (`python -m piper`, texto por la entrada
  estándar y WAV por la salida, sin el token del servicio en su entorno) y el código del servicio nunca lo importa; se
  instala con `uv` en el servidor y no va dentro del paquete de versión.
- Catálogo `hub/ml/app/voices.json` (clave, nombre para mostrar, acento, género, modelo, hablante, tamaño, sha256 de los
  dos archivos y licencias del modelo, de los datos y del modelo base, con su atribución). Solo entran voces cuyas tres
  licencias permiten uso comercial (MIT, Apache-2.0, CC0, Unlicense, dominio público, CC BY 3.0 o 4.0);
  `tests/test_speak.py` lo revisa. Se bajan de `rhasspy/piper-voices` en una revisión fijada (o de
  `IGR_ML_PIPER_SOURCE`, para un espejo) a `IGR_ML_MODELS_DIR/piper`, se verifican con su sha256 antes de quedar en su
  lugar y una marca evita volver a leer el modelo entero. Voces de la 0.24.0:

| Clave | Nombre | Acento | Género | Modelo | Licencias (modelo · datos · base) |
|---|---|---|---|---|---|
| `aldo` (por defecto) | Aldo | México | masculina | `es_MX-ald-medium` | MIT · Unlicense · CC0 |
| `david` | David | España | masculina | `es_ES-davefx-medium` | MIT · CC0 · CC0 |
| `elena` | Elena | España | femenina | `es_ES-sharvard-medium` (hablante F) | MIT · CC BY 3.0 · CC BY 4.0 |
| `hugo` | Hugo | España | masculina | `es_ES-sharvard-medium` (hablante M) | MIT · CC BY 3.0 · CC BY 4.0 |

  Quedaron fuera `es_AR-daniela-high` (afinada sobre la voz `lessac`, cuyos datos no permiten uso comercial) y
  `es_MX-claude-high` (no dice sobre qué modelo base se entrenó) **[verificar]**: hoy no hay una voz femenina
  latinoamericana con licencias claras. Si aparece una, entra al catálogo con su ficha; si la calidad no alcanza, la
  alternativa detrás del mismo contrato es Kokoro-82M (pesos Apache-2.0, [modelo](https://huggingface.co/hexgrad/Kokoro-82M))
  o el proveedor externo.
- Codificación con PyAV (ya instalado para la transcripción): `libopus` para `ogg_opus` y el codificador `aac` para
  `m4a`. El audio nunca se guarda en disco.
- Límites: texto ≤ 1.500 caracteres (en una línea: Piper dice cada línea aparte), velocidad de 0,8 a 1,25, audio ≤ 90 s,
  una síntesis a la vez por proceso y 20 s como máximo. `POST /v1/speak` responde el audio con la duración en
  `X-Igr-Seconds`; 503 sin Piper (`missing`) o mientras baja la voz; 422 (`unknown_voice`, `empty`, `too_long`,
  `bad_speed`, `bad_format`), 504 (`timeout`) y 500 (`error`). `GET /v1/voices` da el catálogo con su estado y
  `POST /v1/voices/{voz}/install` empieza la descarga.
- Pruebas: `hub/ml/tests/test_speak.py` (formatos válidos que se pueden volver a leer con PyAV, voces del catálogo con
  licencia, 503 mientras carga, límites).

### 3.6 API de la SPA

- `PUT agent/settings {voice, draft: true}` (como el resto de «Cómo habla»; por agente desde la 0.23.0).
- `GET agent/voices` → `{engine, status, voices: [{key, name, accent, gender, installed}], default}`.
- `POST agent/voices/preview {voice, speed, text?}` → audio `m4a` (texto de ejemplo con el nombre del agente y del
  negocio si no se manda; ≤ 200 caracteres; 30 por hora por persona).
- `POST agent/sandbox` acepta `situation.voice_note: true` y responde `voice {url, seconds, spoken, written_too}` (la
  URL firmada de una hora).
- `GET inbox/conversations/{id}` da en cada saliente `voice {spoken, voice, seconds}` (lo que dijo la nota de voz de
  la IA, nunca el texto que no se dijo) o `voice_failed` (el motivo de que saliera por escrito). La SPA lo pinta con
  `VoiceReplyNote` (`features/inbox/Understanding.tsx`) y `voiceReplyView` (`understanding.ts`) debajo del reproductor,
  que es el adjunto de audio de la burbuja.

## 4. Pruebas (criterios de «listo»)

- Con `mirror`, una nota de voz recibe una nota de voz (Meta: `type: audio`, `voice: true`, OGG/Opus) y un texto no
  recibe voz; con `off`, nunca hay voz.
- `SpeechText`: enlaces, precios en COP, MXN y USD en palabras, horas, porcentajes, emojis y formato fuera; teléfonos,
  guías y cupones «por escrito»; `writtenToo` y `textOnly` según `also_text` y los topes.
- Sin el servicio, con tiempo vencido o con el cupo lleno, sale el texto y el mensaje dice el motivo; nunca se pierde la
  respuesta.
- Un seguimiento, una plantilla, una campaña o una confirmación de acción nunca salen con voz.
- Web: el audio solo se sirve con el token de esa conversación y solo de mensajes de la IA; límites por IP.
- Tenancy: el audio y los ajustes de voz no se ven entre espacios de trabajo.
- SPA: la sección «Voz» con «Escuchar», el reproductor en la bandeja con el texto plegable, el aviso de «se envió por
  escrito» y el interruptor de «Pruébalo» (Vitest); el botón «Escuchar» del chat de la web (Vitest del paquete y su
  tamaño).
