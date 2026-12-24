# Acciones propias y revisor en temas delicados (0.22.0)

> Parte de la hoja de ruta de `docs/estrategia.md` §8. Lee antes `docs/inteligencia.md` §6.7 (agente), §6.14
> (procedimientos y borrador que se publica) y `hub/CLAUDE.md` §12. Métricas que mueve: chats resueltos y confianza.

---

## 1. Qué es

Dos cosas que hacen que el agente resuelva más sin que el dueño pierda el control:

1. **Acciones propias.** El dueño conecta el agente con **sus** sistemas (su transportadora, su software de reservas,
   su ERP o su hoja de cálculo con un servicio web) sin programar: define una llamada HTTPS, los datos que necesita, cuándo
   usarla y la prueba. Hay dos clases:
   - **Consultar** (`read`): trae algo (dónde va un envío, el saldo de un cliente, si hay cupo). El agente la usa sola.
   - **Cambiar algo** (`write`): crea o modifica (una reserva, una solicitud de garantía, un pedido especial). El agente
     no la ejecuta sin que el cliente confirme en el chat con un botón o un «sí»; queda registrada. Desde la 0.90.0 el dueño
     elige otra cosa para cada una, si quiere: que la autorice alguien del equipo o que la haga sola (§3.6).
2. **Revisor en temas delicados.** Cuando el chat toca un tema delicado (reclamos, devoluciones y reembolsos, amenazas
   legales, salud o los temas que marque el negocio), la respuesta del agente no sale: queda como **borrador** para que
   una persona la apruebe, la edite o la descarte, con un tiempo máximo y aviso. Al cliente le llega, si el dueño quiere,
   un «déjame revisarlo con el equipo» para que no quede esperando sin respuesta.

Lo que no es: no hay código del cliente ni scripts; no se reciben webhooks de sus sistemas (eso ya lo hace la API pública);
las acciones no se encadenan solas (una acción por paso del modelo, con el tope de pasos de siempre).

## 2. Cómo se ve

- **Estudio del agente → «Lo que hace» → «Acciones»** (nueva parte de la sección de habilidades, `ATTEND_PARTS` o la
  que corresponda en `STUDIO_SECTIONS`): lista de acciones con su clase (Consultar / Cambia algo), estado (Borrador,
  Activa, Pausada), última prueba (✓ hace 2 días · 240 ms, o ✕ con el motivo en palabras) y usos de los 30 días. Botón
  «Nueva acción».
- **Editor de una acción** (hoja lateral, pasos cortos):
  1. *Qué hace y cuándo usarla*: nombre («Consultar mi envío»), clase, «Úsala cuando…» (lo lee el agente) y, para las que
     cambian algo, «Lo que el cliente confirma» (plantilla corta con los campos: «Crear la garantía del pedido
     {{pedido}} por {{motivo}}»).
  2. *Datos que necesita*: hasta 8 campos con nombre, tipo (texto, número, fecha, sí/no, lista), si es obligatorio, una
     ayuda para el agente y «Debe decirlo el cliente» (encendido por defecto para el texto: el valor tiene que aparecer en
     lo que escribió el cliente, como la guía o el número de pedido).
  3. *La llamada*: método, URL HTTPS (con `{{campo}}` en la ruta o la consulta), encabezados que no son secretos,
     autenticación (ninguna, token «Bearer», un encabezado con clave o usuario y contraseña; el secreto se guarda
     cifrado y nunca se vuelve a mostrar: solo «configurado ··· 4f2a») y el cuerpo JSON con `{{campo}}`. Variables del
     chat que el dueño puede usar: `{{contacto.nombre}}`, `{{contacto.telefono}}`, `{{contacto.correo}}` (del contacto
     verificado del chat, nunca lo que escriba el cliente) y `{{conversacion.id}}`. La hoja dice en palabras qué datos del
     cliente salen hacia su sistema.
  4. *La respuesta*: qué partes de la respuesta lee el agente (hasta 20 rutas tipo `data.estado` con su nombre: «estado
     del envío»). Sin rutas, el agente lee la respuesta aplanada y recortada. Para las que cambian algo, el mensaje de
     «hecho» con `{{respuesta.<nombre>}}` (por defecto «Listo, quedó hecho ✅»).
  5. *Probar*: valores de ejemplo y «Probar ahora». Una de consulta se llama de verdad; una que cambia algo avisa antes
     («esto se ejecuta de verdad en tu sistema») y deja usar una URL de prueba aparte. Muestra el código, el tiempo, lo que
     leyó el agente y el error en palabras. **Activar** exige una prueba correcta de la versión actual.
- **Historial de una acción**: las últimas 100 ejecuciones (fecha, chat, resultado, tiempo; sin datos del cliente en la
  lista; el detalle con la entrada y la salida, para quien gestiona la bandeja).
- **En el chat (bandeja)**: cada ejecución es un evento en la línea de tiempo («La IA consultó *Consultar mi envío*:
  correcto», «El cliente confirmó *Crear garantía*», «*Crear garantía* falló: el sistema no respondió»). La confirmación
  se ve como un mensaje con dos botones.
- **Procedimientos**: el selector de herramientas de un procedimiento lista también las acciones activas
  (`action_<clave>`), así «Garantías» puede decir «usa *Crear garantía*».
- **Revisor**: «Avisos y traspasos» suma «Revisión de una persona»: encendido, temas (los cuatro de fábrica con su
  descripción y hasta 10 propios con título y descripción), tiempo máximo (5, 10, 15, 30 o 60 min), qué pasa al vencer
  («pasar el chat al equipo» por defecto, o «enviar la respuesta tal cual») y «avisar al cliente que lo estamos
  revisando» (encendido, con el texto editable).
- **En la bandeja**, un chat con una respuesta esperando aprobación: arriba del editor, la tarjeta «La IA preparó esta
  respuesta · Reembolso · vence en 12 min» con «Aprobar y enviar», «Editar» (la pasa al editor; al enviar cuenta como
  aprobada con cambios) y «Descartar»; la lista lo marca y lo ordena primero en «Por atender», con el filtro «Esperan tu
  aprobación». Si el cliente escribió después, la tarjeta lo dice y ofrece «Preparar otra respuesta».
- **Desempeño**: cuántas respuestas pidieron revisión, cuántas se aprobaron sin cambios y el tiempo de aprobación (mediana).

## 3. Hub

### 3.1 Acciones: modelo y validación

- `ai_agent_actions` (`Models\AgentAction`, prefijo `aga_`, `BelongsToWorkspace`): `key` (único por espacio de trabajo,
  `^[a-z0-9_]{2,32}$`, la herramienta es `action_<key>`), `name` (≤ 60), `kind` (`read` | `write`), `when` (≤ 600, lo lee
  el modelo), `confirm_template` (≤ 300, obligatorio en `write`), `fields` (JSON, ≤ 8: `key`, `label`, `type`
  `string|number|integer|boolean|date|enum`, `required`, `description` ≤ 200, `options` ≤ 20 para `enum`,
  `from_customer`), `request` (JSON: `method` `GET|POST|PUT|PATCH`, `url`, `headers` ≤ 10 sin `authorization`, `cookie`
  ni nombres con `key`, `token`, `secret` o `auth`, `body` ≤ 4 KB, `test_url` opcional), `auth_type`
  (`none|bearer|header|basic`), `auth_header` (nombre, con `header`), `auth_secret` (`encrypted`, nunca en la API: solo
  `auth_configured` y los últimos 4), `response_fields` (JSON ≤ 20: `path`, `label`), `done_template` (≤ 300),
  `status` (`draft|active|paused`), `version_hash` (sha1 de lo que cambia la llamada), `tested_hash`, `tested_at`,
  `test_result` (JSON sin datos del cliente: `ok`, `http_status`, `ms`, `error`, `preview` recortado), `uses_count`,
  `last_used_at`, `created_by`, `updated_by` y cómo va (0.87.0, §3.5): `fail_streak`, `fail_error`, `fail_status`,
  `failed_at`, `down_since` y `down_until`. Tope por espacio de trabajo: `Entitlements::limit('agent_actions')` o
  `igr-ai.actions.max_per_workspace` (20). Desde la 0.90.0 también `type` (quién la hace: `http`, `sheet_lookup`,
  `sheet_append` o `mcp`) y `permission` (§3.6); y, si salió de la lista, `template`, `template_setup`, `hidden_url` y
  `fail_hint` (modelo-de-datos.md).
- `Actions\SaveAgentAction`: valida todo lo de arriba; la URL con `SafeUrl::problem()` (HTTPS pública; las `{{campo}}`
  solo en la ruta y la consulta, nunca en el host); los `{{…}}` del cuerpo, de la URL y de las plantillas solo pueden
  nombrar campos de la acción, `contacto.*`, `conversacion.id`, `conversacion.enlace` y `fecha.hoy` (0.90.0) o, en
  `done_template`, `respuesta.<label>`; cambiar la
  llamada recalcula `version_hash` y una acción `active` con la llamada cambiada vuelve a `draft` hasta probarla.
  Auditoría `agent.action_saved` / `agent.action_deleted` (sin el secreto). Borrar es suave para el historial: la fila
  queda `deleted_at` y sus ejecuciones conservan el nombre.
- `Support\ActionTemplate`: **la** sustitución de `{{…}}` (sin Liquid; en la URL cada valor va con `rawurlencode`; en
  el cuerpo, como valor JSON del tipo del campo, nunca concatenado como texto dentro del JSON).
- `Support\ActionCaller`: **la** llamada. `SafeHttp::for($url)` (DNS revisado, sin redirecciones), tiempo máximo
  `igr-ai.actions.timeout_seconds` (8), respuesta ≤ 256 KB, `Accept: application/json`, `User-Agent: ImaginaGrowth-Agent`,
  `X-IGR-Action: <key>` y `Idempotency-Key: <id de la ejecución>` (las que cambian algo). Éxito = 2xx. Lee JSON (o
  texto ≤ 2.000 caracteres) y saca `response_fields` con rutas de puntos e índices (`items.0.estado`; desde la 0.90.0 una
  parte puede llevar espacios y signos, como la columna «Precio de venta»); sin rutas, el JSON
  aplanado con hasta 40 hojas. Devuelve `ActionOutcome` (`ok`, `http_status`, `ms`, `values` {label: valor}, `error`
  con la clave del motivo: `timeout`, `unsafe_url`, `http_4xx`, `http_5xx`, `not_json`, `too_large`, `connection`).
  Nunca escribe en logs la URL con valores, el cuerpo ni la respuesta (`Pii::mask` en lo que haga falta).
- `Actions\TestAgentAction`: llama con los valores de ejemplo (a `test_url` si existe), guarda `test_result`,
  `tested_hash` y `tested_at`. Límite: 20 pruebas por hora por espacio de trabajo. `POST agent/actions/{id}/activate`
  responde 422 `untested` si `tested_hash !== version_hash` o la última prueba falló. Una correcta contra la dirección de
  verdad recupera la que estaba fallando (0.87.0, §3.5).

### 3.2 Acciones: el agente

- `AgentToolbox::for` suma una herramienta por acción `active` (en `AgentRun::isTest`, también las `draft` para probarlas
  en «Pruébalo»): nombre `action_<key>`, descripción = `when` (+ «Cambia algo: el cliente debe confirmar» en `write`),
  esquema estricto con los campos (`enum` con sus opciones, `required`). `AgentSettings::SKILLS` suma `actions` (vacía:
  la regla mira el prefijo `action_`, así la habilidad apaga todas). La que está pausada porque falló no se ofrece, tampoco
  en «Pruébalo» (0.87.0, §3.5).
- Al llamar (`Tools\ActionTools`):
  1. Valida tipos y obligatorios; un campo `from_customer` cuyo valor normalizado no aparece en `AgentRun::customerTexts`
     se rechaza con `{ok: false, note: 'Pídele ese dato al cliente'}` (no se llama al sistema).
  2. Topes: 10 ejecuciones por conversación y hora y `igr-ai.actions.daily_limit` (2.000) por espacio de trabajo y día
     (Redis `ws:{id}:actions:{día}`); al pasarse, `{ok: false, note: …}` y el turno sigue.
  3. **`read`**: ejecuta (`ActionCaller`), registra la ejecución y devuelve `{ok, values}` o `{ok: false, error}` con una
     nota para que el agente lo diga con honestidad. Los `values` son hechos del turno (salen en `toolFacts()` como
     cualquier herramienta: `ReplyGuard` acepta sus cifras).
  4. **`write`**: **no** ejecuta. Crea la ejecución `awaiting_confirmation` (vence a los
     `igr-ai.actions.confirm_minutes`, 30) con la entrada cifrada, deja en `AgentRun::interactive` dos botones
     (`act1:y:<id>` «Sí, confirmar» y `act1:n:<id>` «No») y devuelve `{needs_confirmation: true, summary: <confirm_template
     con los valores>}` con la nota «Muéstrale este resumen y pídele que confirme con los botones; no digas que ya quedó
     hecho». `SalesAgent::send` manda la respuesta con los botones (o numerados en un canal sin botones, como la agenda).
     Si ya hay una de esta acción esperando en el chat, la reemplaza (la vieja queda `expired`). En `isTest` la ejecución
     queda `simulated` con lo que se habría enviado y la respuesta del agente lo muestra.
- `Support\ActionConfirmationIds` (`act1:`, como `ChatBookingIds`) y `Listeners\ActionConfirmationReply` (oyente de
  `InboundMessageReceived`, cola `default`): un toque `act1:y|n:<id>` de la **misma** conversación, o un texto corto
  (≤ 4 palabras) afirmativo («sí», «si», «confirmo», «dale», «de acuerdo», «hágale», «correcto», «ok») o negativo («no»,
  «cancelar», «mejor no») cuando hay **una sola** ejecución esperando en ese chat. Con el candado de la ejecución:
  - vencida → «Esa confirmación venció; si quieres, lo intentamos de nuevo» y el agente atiende lo que siga;
  - «No» → `declined`, «Listo, no hice ningún cambio» y evento;
  - «Sí» → `confirmed`, ejecuta con `Idempotency-Key`, `succeeded` + `done_template` con los valores de la respuesta, o
    `failed` + «No pude completarlo ahora; te comunico con una persona» y `UpdateConversation::handoff(…, 'action_failed')`.
  `SalesAgent::onInbound` no responde a esos toques ni a ese texto (igual que los de la agenda). Todo sale como mensaje de
  servicio por el despachador, con el actor `ai`.
- `ai_agent_action_runs` (`Models\AgentActionRun`, prefijo `aar_`, `BelongsToWorkspace`): `action_id`, `action_key`,
  `action_name`, `kind`, `conversation_id`, `contact_id`, `turn_id`, `status` (`succeeded|failed|awaiting_confirmation|
  confirmed|declined|expired|simulated|rejected`), `input` (cifrado), `output` (cifrado, recortado a 4 KB), `http_status`,
  `ms`, `error`, `expires_at`, `confirmed_at`, `executed_at`, `is_test`. Evento de la conversación `action` (actor `ai` o
  `contact` al confirmar) con `{run, name, status}` (sin la entrada). Retención: `igr:retention:purge` a los 180 días; en
  `ExportContactData` y `DeleteContactData` van con el contacto.
- Contexto: `AgentContext` dice las acciones de este chat en las últimas 24 h («Consultar mi envío: correcto, estado: en
  reparto»; «Crear garantía: esperando confirmación») para que el agente no repita ni diga lo contrario; sus valores son
  hechos de `ReplyGuard`.
- `igr:agent:actions-expire` (cada 5 min) pasa a `expired` las que vencieron.

### 3.3 Revisor

- `ai_agent_settings.review` (JSON, migración nueva; entra en el borrador que se publica de `AgentConfig` como los demás
  ajustes) y `AgentSettings::reviewRules()`: `enabled` (false), `topics` (de fábrica `complaint`, `refund`, `legal`,
  `health`; cada uno encendido o no), `custom` (≤ 10: `key`, `title` ≤ 40, `description` ≤ 200), `timeout_minutes`
  (5|10|15|30|60, 15), `on_timeout` (`handoff` | `send`, `handoff`), `hold_message` (encendido) y `hold_text` (≤ 200, «Déjame
  revisarlo con el equipo y ya te respondo.»).
- Detección (`Support\ReviewTopics`): (1) el modelo, con la herramienta `request_review(topic, why)` (solo si el revisor
  está encendido; el enum son los temas encendidos y los propios; `PromptBuilder` lista los temas con su descripción en el
  system, estable), y (2) un respaldo sin IA por frases claras en el mensaje que se atiende (`legal`: «demanda»,
  «demandar», «abogado», «superintendencia», «SIC», «Profeco», «denuncia», «tutela», «acción legal»; `refund`:
  «reembolso», «devuélvanme el dinero», «devolución del dinero», «quiero mi plata»; `complaint`: la intención
  `complaint` del clasificador con confianza ≥ 0,8). Salud y los propios solo por el modelo.
- En `SalesAgent::respond`, modo `auto`, con el revisor encendido y un tema detectado, después de validar la respuesta:
  en lugar de enviar, el turno queda `awaiting_approval` con `suggestion` = la respuesta (y las opciones escritas si
  traía botones), `approval_topic`, `approval_due_at` y `approval_status = pending` (columnas nuevas en
  `ai_agent_turns`; `review_status` sigue siendo la marca de errores de la 0.10.0). Si `hold_message`, sale `hold_text`
  (una vez por chat cada 30 min). La conversación guarda `ai_review_turn_id` (columna nueva, índice) y la IA no vuelve a
  responder en ese chat hasta que se resuelva (`AgentAttention`: `ai_hold = review`). Aviso `agent.review` por
  `DeliverTeamNotice` a `InboxAlerts::targets` (push con la acción «Revisar»). Evento `review_requested`. Un traspaso que
  pidió el propio modelo gana sobre la revisión. En `assist` no cambia nada (ya es una sugerencia), pero la sugerencia
  lleva `approval_topic` para que la bandeja lo marque. «Pruébalo» muestra «Esta respuesta esperaría tu aprobación
  (Reembolso)». Los seguimientos automáticos no piden revisión: si el chat tiene una pendiente, no hay seguimiento.
- `Actions\ResolveAgentReview` (`approve` con texto opcional, `discard`) con `lockForUpdate`: aprobar envía por
  `SendInboxMessage` (actor la persona, `keep_ai`), `approval_status = approved` o `edited` (si cambió el texto: cuenta
  como respuesta del equipo y alimenta `LearnFromTeamReply`), `approved_by`, `approved_at`; descartar deja el chat con
  la persona (pausa de la IA como cuando el equipo escribe). Si el cliente escribió después del mensaje que se atendía,
  la respuesta trae `stale: true` y la SPA ofrece «Preparar otra respuesta» (`POST …/ai-review/regenerate`: un turno
  `assist` nuevo sobre el último mensaje que queda como la revisión pendiente).
- `igr:agent:reviews` (cada minuto) resuelve las vencidas: `send` → envía la respuesta tal cual si la ventana sigue
  abierta (si no, `handoff`); `handoff` → `UpdateConversation::handoff(…, 'review_timeout')` con la despedida de siempre.
  `approval_status = expired` y aviso «Venció la revisión».
- `InboxQuery`: filtro `ai_review=1`, `ai_review {turn, topic, due_at, stale}` en la fila y el chat, y los pendientes
  primero en «Por atender». `AgentPerformance` suma `reviews {requested, approved, edited, discarded, expired,
  median_minutes}`.
- «Pruébalo»: `POST agent/sandbox` responde `validation.review {topic, title?}` (`title` solo en los temas propios)
  cuando el turno esperaría aprobación, y la SPA lo dice debajo de la respuesta. El turno queda `awaiting_approval` en
  las listas de turnos. `AgentPerformance.reviews` suma las claves nuevas a las de antes (`ok`, `wrong`, `needs_fix`) y
  «Desempeño» solo las muestra si llegan con `requested` mayor que cero.
- Forma de `review` en `PUT agent/settings` (y en `GET`): `{enabled, topics: {complaint, refund, legal, health: bool},
  custom: [{key, title, description}], timeout_minutes, on_timeout, hold_message, hold_text}`. La SPA arma la `key` de un
  tema propio desde su título (`[a-z0-9_]`, sin repetir ni usar las de fábrica) y no manda filas vacías; al leer acepta
  también `topics` como lista de las claves encendidas.
- Lo que la bandeja da por hecho: en el chat, `ai_review` lleva también `text` (la respuesta preparada; si no llega, la
  SPA usa `ai_suggestion` del mismo turno y no la repite como sugerencia) y `topic_title` en los temas propios; la lista
  trae `counts.ai_review` (el conteo del filtro «Esperan tu aprobación») y `ai_hold` puede ser `review`. `approve`,
  `discard` y `regenerate` responden `{ok: true}` o `{stale: true}` (no se envió: el cliente escribió después). El
  evento `action` lleva también `kind` y, si falló, `error` (la clave del motivo); `review_requested` lleva `{topic,
  title?}`; las ejecuciones `simulated` no salen en el chat. Los traspasos `review_timeout` y `action_failed` tienen su
  motivo en palabras.

### 3.4 API de la SPA

Rutas en `routes/api/agent.php` (ver con `ws.useInbox`; crear, editar, probar, activar, pausar y borrar con
`ws.manageWorkspace`, porque conectan sistemas del negocio con secretos):

- `GET agent/actions` → `{actions: [{id, key, name, kind, status, when, fields, request (sin secreto), auth_type,
  auth_header, auth_configured, auth_hint, response_fields, confirm_template, done_template, tested_at, test_result,
  tested_current, uses_30d, last_used_at, down}], limits: {max, used}, variables: ['contacto.nombre', …]}`. `down` (0.87.0,
  §3.5) es null o `{since, until, retrying, error, http_status, check}`. Desde la 0.90.0, también `type`, `permission`, `mode`,
  `system` y `detail` (lo propio de su tipo: la hoja y sus columnas, o la app de la lista con lo que se eligió, nunca una clave). Las
  rutas de las hojas y de la lista están en `conexiones-abiertas.md` §10.
- `POST agent/actions`, `PUT agent/actions/{id}` (`auth_secret` solo si cambia; `null` lo quita), `DELETE agent/actions/{id}`.
- `POST agent/actions/{id}/test {values, use_test_url?}` → `{ok, http_status, ms, values, error, error_text, preview, action}`.
  Sin `use_test_url` se llama a la dirección de prueba si la hay; la SPA lo manda siempre (0.87.0: antes, quitar la marca
  «Usar la URL de prueba» no cambiaba nada).
- `POST agent/actions/{id}/activate`, `POST agent/actions/{id}/pause`.
- `GET agent/actions/{id}/runs?cursor=` → `{runs: [{id, status, created_at, ms, http_status, error, conversation_id,
  is_test}], next_cursor}`; `GET agent/actions/runs/{run}` (`ws.manageInbox`) con la entrada y la salida.
- Revisor: `PUT agent/settings` acepta `review` (con `draft: true` como el resto); `POST inbox/conversations/{id}/ai-review/approve
  {text?}`, `POST …/ai-review/discard`, `POST …/ai-review/regenerate` (permisos del chat: `InboxAccess`).
- Lo que la SPA da por hecho de estas rutas: `request.headers` va como objeto `{nombre: valor}` (al leer acepta también
  `[{name, value}]`); `request.body` es un JSON válido con cada `{{campo}}` como valor completo entre comillas
  (`"guia": "{{guia}}"`), que `ActionTemplate` cambia por el valor con su tipo; con `basic`, `auth_secret` es
  `usuario:contraseña`, y con `auth_type: none` y un secreto guardado se manda `auth_secret: null`. Crear, editar,
  activar y pausar responden `{action}` con la forma de la lista (la SPA acepta también la acción sola); activar sin una
  prueba vigente responde 422 con `code: untested`. `GET agent/actions/runs/{run}` → `{run: {…, input, output}}`. La
  habilidad «Acciones» es `skills.actions` de `PUT agent/settings`.
- En «Pruébalo» (`tool_calls[].output`, JSON), una herramienta `action_<key>` devuelve `{ok: true, values}`,
  `{ok: false, error}` (la clave del motivo), `{ok: false, note}` (no se llamó: faltó un dato del cliente o el tope) o
  `{needs_confirmation: true, summary}` (una que cambia algo: en la prueba no se ejecuta). Lo que en la prueba no se hizo de verdad lleva además
  `simulated: true` con su `summary`, también cuando el agente la usa sola: la pantalla dice qué habría mandado (0.90.0).

### 3.5 Cuando el sistema del negocio falla (0.87.0)

`Support\ActionHealth` es **el** lugar que lo anota (docs/diseno/agente-pregunta-equipo.md §9). Antes, con el sistema caído,
el agente seguía llamándolo en cada chat y nadie se enteraba.

- **Qué cuenta como falla del sistema** (`faultOf`): no se pudo conectar, tardó más de 8 segundos (también 408), la dirección ya
  no existe o no es segura, error 5xx, contestó algo que no se entiende o demasiado largo, rechazó la clave (401, 403, 407),
  pide un pago (402), recibe más llamadas de las que acepta (429), manda a otra dirección (3xx) o ya no acepta la llamada
  como está (405, 406, 415, 426). Un 400, 404, 409, 422 u otro 4xx suele ser del dato que dio el cliente: no cuenta, corta la
  cuenta (el sistema contestó) y al agente se le dice que ese dato no se encontró o no se aceptó, no que el sistema falló.
- **Solo el uso real:** la consulta del agente y lo que el cliente confirmó. «Pruébalo», las simulaciones y las pruebas que
  fallan en el estudio no cuentan. Varias fallas en la misma respuesta cuentan una vez; si el agente lo intenta de nuevo ahí
  mismo y contesta, la cuenta empieza de cero: el cliente tuvo su dato. Una falla de hace más de 7 días ya no es «seguida».
- **Con tres seguidas se pausa sola:** el agente deja de ofrecerla 30 minutos (`down_until`) y a dueños y administradores
  les llega un aviso con qué revisar según el error («Mis avisos» → Conexiones, `agent.action_down`), que abre esa acción
  en la prueba. `status` no cambia: es lo que decidió una persona. En el chat, el agente sabe qué no puede hacer ahora
  (`ActionHealth::lines`): lo dice con honestidad, sin prometer a qué hora vuelve, y ofrece intentarlo más tarde o a una persona.
- **Una que no se arregla esperando se pausa a la primera (0.90.0):** la columna que ya no está, la clave que venció, el Zap apagado
  (`ActionOutcome::$sure`). Otras dos fallas no dirían nada nuevo, y cada una es un cliente sin respuesta. `fail_hint` guarda qué fue
  exactamente, y el aviso, la tarjeta y el historial lo dicen con las palabras de esa hoja o de esa app. Si «Leer ahora» encuentra la hoja
  rota, se pausa ahí mismo.
- **Se recupera sola:** pasada la media hora se vuelve a ofrecer con el siguiente cliente que la necesite. Si falla, otra
  media hora sin otro aviso; si funciona, se quita solo y avisa que volvió (`agent.action_back`). No se llama al sistema del
  negocio «para ver si ya volvió»: solo cuando un cliente la necesita o alguien la prueba.
- **«Probar ahora»** la recupera al momento si llamó a la dirección de verdad; el aviso de que volvió les llega a los demás,
  no a quien la probó. Con la dirección de prueba no se sabe si el sistema volvió, y el editor lo dice.
- **Lo que el cliente ya tenía por confirmar** se intenta igual si toca «Sí»: es su decisión y el resultado cuenta.
- **Pausarla, activarla o cambiar la llamada** olvida las fallas sin avisar nada: ya la está mirando una persona.
- **Dónde se ve:** la tarjeta («Pausada porque falló», después «Volviendo a probar») con qué revisar, el editor, el resumen del
  estudio («Para que responda mejor», `GET agent/performance` → `actions_failing`) y «Para hoy» del Inicio (el punto
  `agent_actions`; antes de la 0.89.0, la tarjeta «Tu agente necesita»).
- Anotar cómo va nunca corta la respuesta al cliente (si algo falla ahí, se reporta y el turno sigue).

### 3.6 Un permiso por acción y varios tipos (0.90.0)

`docs/diseno/conexiones-abiertas.md` §5 y §10.

- **Lo que decide si pregunta es `permission`**, no `kind`: `alone` (la usa sola), `customer` (le pide confirmación al cliente, §3.2 punto 4) o
  `team` (le pregunta al equipo: la petición, la tarjeta y quién decide, en `docs/inteligencia.md` §6.23). Las que existían quedaron como estaban: `read` → `alone`, `write` → `customer`; una nueva nace igual.
  «Apagada» es `status = paused`, y recuerda su permiso. Si una acción pasa de cambiar algo a consultar, o al revés, el permiso vuelve al de fábrica.
- **El permiso se cambia en el momento** (`SetAgentPermission`, `PUT agent/permissions/{aga}`), sin volver a borrador ni pedir otra prueba. En el
  panel, a una que solo consulta no se le ofrece preguntarle al cliente: no hay nada que confirmar.
- **Una que consulta también puede pedir confirmación** si llega así por otro camino: sin `done_template`, la respuesta al confirmar son sus datos («Estado: En camino»).
- **Una que cambia algo y se hace sola**: la ejecución queda `confirmed` antes de llamar (con su `Idempotency-Key`), el chat dice una sola
  línea al terminar, y la misma acción con los mismos datos en ese chat no se repite en 24 horas (la IA recibe `already_done` con lo que
  contestó la primera). Si no se supo el resultado, la IA no puede decir que quedó hecho ni intentarlo otra vez, y `igr:agent:actions-expire`
  le pasa el chat a una persona, como siempre.
- **«Nueva acción» es una lista** (`conexiones-abiertas.md` §2.3, §2.4 y §3): buscar y anotar en una hoja de Google, y las apps de
  `resources/actions`. El editor de cinco pasos de §2 sigue igual y es «Tu propio sistema»; también abre una de la lista si la cambian toda.
- **Probar antes de guardar:** en las de la lista la prueba va antes. `Support\TriedActions` recuerda una hora la huella de lo que se probó, y con
  esa misma huella se guarda ya probada. Cambiarle el nombre, cuándo usarla o un texto no pide otra prueba.
- **Lo que ya quedó hecho no se vuelve a preguntar:** quien la hace puede decir que eso mismo ya estaba (`Runners\DoneOnce`), y la IA lo dice
  sin pedir otra confirmación.
- **Quién la hace** es un `Runners\ActionRunner` por `type`. `HttpRunner` es la llamada de siempre; las hojas y las otras apps traen el suyo.
- **Las de otra app** (`mcp`, `conexiones-abiertas.md` §4) no piden prueba antes de prenderlas y su cuenta de fallas es de la app: si no contesta o ya no
  nos deja entrar, descansan todas las suyas con un solo aviso y vuelven juntas (`ActionHealth::rest` y `wake`). La que falla sola, con la app bien,
  sigue la regla de §3.5. Una apagada no cuenta para el tope de 20.

## 4. Pruebas (criterios de «listo»)

- Una acción de consulta contra un servidor falso (`Http::fake` sobre `SafeHttp`) responde en el chat con su dato y
  `ReplyGuard` acepta la cifra; con el sistema caído, el agente lo dice sin inventar.
- Una de las que cambian algo nunca llama al sistema sin confirmación: el turno manda el resumen con botones; «No» no
  llama; «Sí» llama una vez con `Idempotency-Key` (dos toques no llaman dos veces); vencida no llama; el «sí» escrito
  funciona con una sola pendiente y no con dos; un toque de otra conversación no hace nada.
- `from_customer`: un número de guía que el cliente no escribió se rechaza sin llamar.
- URL privada, `{{campo}}` en el host, encabezado `Authorization` suelto o secreto en la respuesta de la API → 422 o
  ausente; activar sin prueba de la versión actual → 422 `untested`; cambiar la llamada de una activa la vuelve borrador.
- Tenancy: las acciones y sus ejecuciones no se ven entre espacios de trabajo.
- Una acción que falla (0.87.0): tres fallas seguidas del sistema la pausan con un solo aviso y qué revisar; 400, 404, 409 y 422 no
  cuentan; las pruebas y las simulaciones tampoco; pasada la espera se ofrece otra vez y, si funciona, un aviso de que volvió; la
  que una persona pausó sigue pausada; y anotar no corta la respuesta (`ActionHealthTest`).
- Revisor: con «reembolso» en el mensaje y el revisor encendido, no sale la respuesta, sale el aviso al cliente y el
  aviso al equipo; aprobar envía una vez; editar cuenta como respuesta del equipo; descartar deja el chat con la persona;
  vencer con `handoff` traspasa y con `send` envía; con el revisor apagado nada cambia; en `assist` solo se marca.
- SPA: el editor arma y valida una acción, la prueba muestra el resultado y el error en palabras, activar está bloqueado
  sin prueba, la tarjeta de aprobación en el chat y el filtro de la lista (Vitest); recorrido en el navegador.

## 5. Lo que se decidió al implementar

Precisiones del hub frente a lo de arriba (las secciones 1 a 4 son las que acordó la SPA):

- **Ejecuciones:** `ai_agent_action_runs.confirmation_message_id` guarda el mensaje del cliente que resolvió la
  confirmación: un segundo toque o un reintento del oyente no vuelve a responder, y el agente sabe que ese mensaje ya se
  atendió. Un dato `from_customer` rechazado queda como ejecución `rejected` (no cuenta para el tope por hora ni como
  uso) y cada «Probar» del estudio deja una ejecución `is_test`.
- **Confirmaciones que ya no valen:** además de vencer a los 30 minutos, las que esperaban pasan a `expired` cuando la
  acción cambia su llamada, se pausa o se borra.
- **La llamada:** los encabezados se guardan como objeto (llegan como objeto o como lista); su valor no lleva `{{…}}`
  (422 en `request.headers.<n>.value`: los datos del chat van en la dirección o en el cuerpo; el editor de la SPA lo
  avisa antes de guardar con `headerPlaceholder`). El cuerpo acepta además
  un `{{campo}}` sin comillas (como valor) y dentro de un texto (escapado como parte del texto). Con `basic`, un secreto
  sin «:» responde 422 en `auth_secret`. El secreto entra en `version_hash`: cambiar la clave también pide volver a
  probar.
- **Claves de los mensajes de la IA:** todo lo que envía en nombre de la IA lleva el prefijo `agent:` (la espera del
  revisor `agent:{turno}:hold`, las respuestas a una confirmación `agent:act:{mensaje}`, el envío al vencer
  `agent:{turno}`), así no cuenta como respuesta de una persona (`RunConversationAgent::answered`, lecciones).
- **Revisor:** el chat espera con `ai_hold = review` (el motivo anterior queda en `validation.review.prior_hold` y vuelve
  al resolverse); una revisión nueva en el mismo chat reemplaza a la pendiente (`approval_status = replaced`); el equipo
  que escribe por su cuenta (`UpdateConversation::pauseForTeam`) la descarta. Al vencer, `send` envía solo si la ventana
  sigue abierta **y** el cliente no escribió después (si no, traspasa), con el aviso `agent.review_expired`; `handoff`
  usa el aviso del traspaso y no uno aparte. Los chats que esperan van primero en «Necesitan a una persona»
  (`view = needs_person`, que incluye `ai_hold = review`): la bandeja no tiene una vista «Por atender».
- **Aprobar con el cliente que escribió después:** sin cambios no se envía (`{stale: true}` y sigue pendiente); con el
  texto cambiado sí se envía (`{ok: true}`, `edited`), porque la persona ya vio el chat. Los errores: 409 `{message,
  error: 'resolved'}` si ya se resolvió (otra persona o el vencimiento), 409 `{message, until}` si la hora legal del
  contacto lo aplaza (sigue pendiente) y 422 `{message}` si el canal lo niega o no hay texto. Una respuesta larga sale en
  varios mensajes, 5 como mucho (0.85.0, modulos.md M11): la tarjeta dice en cuántos y, si alcanza a salir solo una parte,
  lo que sigue pendiente es lo que faltó, para que corregirla no toque lo que el cliente ya recibió.
- **Títulos de los temas:** `ai_review.topic_title` llega en todos los temas (los de fábrica, con su nombre en el idioma
  del espacio de trabajo); `validation.review` (en «Pruébalo» y en el detalle de un turno) y el evento
  `review_requested` llevan `title` solo en los propios. En los turnos que esperaron de verdad, `validation.review`
  guarda también `why` y `prior_hold`.
- **Procedimientos:** `GET agent/procedures` suma a `tools` el `action_<clave>` de **toda** acción no borrada (no solo
  las activas) y guardar un procedimiento lo valida contra esa lista (`SaveAgentProcedure::toolChoicesFor`): así pausar
  una acción no deja sin guardar los procedimientos que la nombran. En el chat, el agente solo recibe las activas.
- **Campos que se suman sin romper la forma:** `ai_review.why` en el chat; `action` (con su `test_result` nuevo) en la
  respuesta de `POST agent/actions/{id}/test`; `error: 'untested'` junto a `code` al activar; en el detalle de una
  ejecución, `action {id, key, name, deleted}`, `kind`, `is_test`, `error_text` y las fechas (`expires_at`,
  `confirmed_at`, `executed_at`); y `note` (la indicación para el modelo) en cualquier salida de una herramienta
  `action_<key>` (en «Pruébalo», la de una que cambia algo lleva también `simulated: true`).
- **Web (0.21.0):** en el chat de la web, como en cualquier canal sin botones, «Sí, confirmar» / «No» salen como
  opciones numeradas (las degrada el despachador); las acciones no tienen nada propio de la web.
- **Aviso del celular «Revisar»:** abre el chat con `?accion=revisar`; la SPA trae la tarjeta de aprobación a la vista y
  le da el foco (`focusReview` en `features/inbox/aiReview.ts`).
