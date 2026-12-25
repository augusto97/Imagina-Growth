# Chat en la web con el mismo agente (0.21.0, rediseñado en la 0.26.0)

> Hoja de ruta: `docs/estrategia.md` §8 (0.21.0). Competencia: `docs/competencia.md` §2 («Chat en la web con el mismo
> agente»: Rep AI e Intercom lo tienen; nosotros no). Este documento es el contrato entre el hub, el script del
> navegador, el plugin y la SPA. Si el código y este documento no coinciden, manda este documento o se actualiza en el
> mismo commit.

---

## 1. Qué es

Una burbuja de chat en el sitio del cliente que atiende **el mismo agente con IA** que responde WhatsApp, con lo que
sabe del negocio y del visitante (lo que mira, su carrito, sus compras si tiene sesión). La conversación entra a la
bandeja como un canal más, **«Web»**: una persona la puede tomar, devolver a la IA, cerrar o seguir por WhatsApp.

Por qué ahora:
- **Sitios sin tienda** (corporativos, de servicios, landings): hoy solo tienen el botón de WhatsApp. El chat convierte
  la visita en conversación sin salir del sitio y sin que el visitante dé su número primero.
- **Tiendas:** el comprador que duda en la ficha o en el carrito recibe ayuda en el momento (Rep AI), con el mismo
  agente que ya conoce el catálogo, los pagos y el envío.
- **Métrica:** ventas cerradas desde conversaciones en el mes. Un chat de la web que termina en pedido cuenta igual que
  uno de WhatsApp.

Qué **no** es (por ahora): no reemplaza a WhatsApp (el chat ofrece seguir por WhatsApp), no manda mensajes de marketing
(solo responde), no recibe archivos (texto en esta versión) y no usa WebSocket público (el navegador consulta, §4).

## 2. Cómo se ve

**En el sitio** (paquete `igr-w-chat.js`, Shadow DOM; desde la 0.26.0 el chat es otro, ver §7 —lo que sigue es el de la
0.21.0, que muestran los sitios con el plugin 0.1.6 o 0.1.7—):
- Burbuja flotante abajo a la derecha o a la izquierda, del color de la marca. Con mensajes sin leer, un número.
- Al abrir: cabecera con el nombre del agente (o de la persona que tomó el chat) y «En línea» o «Te respondemos
  pronto», el saludo del negocio, la lista de mensajes, «escribiendo…» y la caja de texto. En el celular ocupa toda la
  pantalla. Esc o la X cierran.
- **Seguir por WhatsApp:** si el negocio lo activa, un botón en la cabecera abre `wa.me` con el número del widget y el
  `(ref: TOKEN)` de siempre (`eventos.md` §6.3), así la conversación de WhatsApp queda unida al mismo visitante.
- **Déjanos tu WhatsApp o correo:** un enlace discreto bajo la caja de texto, y un aviso cuando una persona toma el chat
  o cuando no hay nadie en línea, para seguir la conversación si el visitante se va. Con las casillas de consentimiento
  vigentes de cada canal, sin marcar.
- **Apertura cuando el comprador duda** (opcional): después de N segundos en los tipos de página elegidos (por defecto
  ficha de producto y carrito), un globo corto sobre la burbuja con el texto del negocio («¿Te ayudo a elegir?»). Una
  vez por sesión, nunca en el checkout, y no llama a la IA hasta que el visitante escribe.
- Pie con el enlace a la política de privacidad del negocio (el de los textos de consentimiento).
- Accesible: `aria-live="polite"` en la lista, foco en la caja al abrir, contraste AA, `prefers-reduced-motion`, la
  burbuja con `aria-label`. El texto se pinta con nodos del DOM (nunca `innerHTML`): `*negrita*`, `_cursiva_` y enlaces
  http(s) como en WhatsApp.
- Si el chat está activo con WhatsApp dentro, el widget de WhatsApp aparte no se muestra (una sola burbuja).

**En la bandeja:** el canal «Web» con su ícono en la lista, en los filtros y en el chat; el editor sin plantillas ni
ventana de 24 horas; en el perfil del chat, **«En la web ahora»** (consultó hace menos de 30 s) o «Salió hace 12 min»,
la página que está mirando y de dónde llegó. Si el contacto dejó su WhatsApp, «Seguir por WhatsApp» abre su chat de
WhatsApp.

**En el panel:** un tipo de widget nuevo, **«Chat con tu agente»** (`web_chat`), en Estrategias → Herramientas →
Popups y formularios (galería, objetivo «contact»), con su editor (textos, color, posición, WhatsApp dentro, apertura
cuando duda) y la vista previa. Y una estrategia nueva, **«Atiende en tu web con tu agente»** (`web_chat`, grupo
`attention`, tiendas y servicios), que crea y prende el widget.

## 3. Hub

### 3.1 Canal y cuenta
- `Messaging\Enums\Channel::Web` (`'web'`, «Chat de la web»). `isConversational()` lo incluye; `isSocial()` no.
- Una `ChannelAccount` por sitio: `channel = web`, `provider = web`, `external_id = <site id>`, `identity` = dominio
  del sitio, `status = active`, `is_default = false` (`Messaging\WebChat\WebChatAccounts`). Se crea al activar un widget
  `web_chat` (para su sitio o, sin sitio, para cada sitio conectado) o al primer mensaje, si no existe. Sin migraciones:
  `messages.channel` es texto y `channel_accounts` ya admite el proveedor. No aparece en Ajustes → Canales (no se
  conecta ni se desconecta a mano); la bandeja sí la lista en `accounts`.
- `Messaging\Channels\WebChatDriver` (registrado en `DriverRegistry`): `send()` no llama a nadie (el mensaje ya está en
  la base y el navegador lo lee al consultar) y devuelve éxito con el id del mensaje; `handleWebhook()` no aplica;
  `syncTemplates()` 0; `estimateCost()` 0; `capabilities()`: sin plantillas, sin ventana de 24 horas, texto hasta 2.000
  caracteres, sin medios. Implementa `ShowsTyping`: deja «escribiendo» 20 s en la caché para esa conversación.
- **Estados de entrega:** `sent` al despachar; `delivered` cuando el navegador lo recibe en una consulta; `read` cuando
  lo recibe con el chat abierto y visible (`seen=1`).

### 3.2 Entrada y contacto
- Cada mensaje del visitante entra por `Messaging\Inbound\InboundHandler::handleWeb()` con un `InboundMessage`
  (`providerMessageId = web:<client_id>`, idempotente): una entrada propia porque el contacto ya lo resolvió
  `Messaging\WebChat\WebChat` (no hay teléfono); el resto es lo de siempre (`numberedChoice`, conversación única por
  cuenta y contacto, `InboundMessageReceived`). El `payload` guarda `aid`, `widget` y `page`. Rama web para el contacto,
  en este orden:
  1. `user_token` válido (`Identity\SiteToken`, el `igrUser.token` del plugin) → el contacto de ese `customer_ref`.
  2. La conversación del `chat_token` → su contacto.
  3. `anonymous_id` conocido (`VisitorResolver::fromAnonymous`) → ese contacto.
  4. Si no, un contacto nuevo (`lifecycle_stage = lead`, el país del encabezado de Cloudflare) con la identidad
     `anonymous_id` del visitante, sin nombre ni teléfono: aparece en la bandeja como «Visitante de la web · Manizales»
     (la ciudad o, si no, el país). Se crea directo y no con `IdentityResolver`, que no crea contactos con solo el
     navegador.
- La conversación es la de esa cuenta y ese contacto (la clave única de siempre). Ventana siempre abierta
  (`ConversationWindow::state()` → `open`, como WhatsApp no oficial).
- El navegador nunca elige el contacto: `aid` no es de confianza y no abre datos personales; lo que se puede leer depende
  del `chat_token` (§4.1).

### 3.3 Salida y reglas
- `SendInboxMessage` y `DefaultMessageDispatcher` aceptan `web`: el destinatario es la conversación (no un teléfono).
  `SendPolicy` deja pasar solo mensajes de servicio (`source_type = inbox` y los del agente); marketing, flujos y
  campañas **no** salen por el chat de la web (motivo `web_chat_service_only`). Sin lista de supresión propia: si el
  contacto se dio de baja de un canal, eso no afecta responderle en el chat que él abrió.
- **Presencia del visitante** (`Messaging\WebChat\WebChatPresence`): cada mensaje y cada consulta guardan en la caché
  `ws:{id}:webchat:seen:<cnv>` (con el prefijo del espacio de trabajo, hub/CLAUDE.md §4) la hora y la página (URL sin
  consulta y título). «Escribiendo…» va en `ws:{id}:webchat:typing:<cnv>` y el canal de llegada en
  `ws:{id}:webchat:source:<cnv>` (`ResolveWebChatSource`, en cola, una vez por conversación: el canal del último evento
  del navegador en 24 h). La bandeja lo muestra (§2) sin escribir en la base en cada consulta.
- **Qué producto mira, en cualquier web** (0.95.0, `docs/diseno/en-cualquier-web.md` §5): de la página se guarda además `key`, la huella de su
  dirección (`ProductPage::key`), sin la dirección completa. Con ella se busca el producto del catálogo de esa web, que manda sobre el número que diga
  la plataforma: es el que el agente puede consultar. Si la persona sigue en la misma página, lo que ya se sabía de ella no se pierde aunque la
  siguiente consulta no lo repita.
- **En una web que cambia de página sin recargar** (0.95.0) el chat sigue abierto, con lo que estaba escrito, y desde ahí el agente y la bandeja ven la
  página nueva. En el pago se esconde, y vuelve en la página siguiente. Sin permiso de cookies se puede abrir, pero no invita ni se abre solo.
- El autor de cada saliente queda como siempre en `conversation_events` (`message`, actor `ai` o la persona). Los
  eventos `message.*` no se emiten para la web (su esquema solo admite correo, WhatsApp y SMS).

### 3.4 El agente
- El mismo `SalesAgent`, disparado por `InboundMessageReceived` como en los demás canales.
- `PromptBuilder` y `AgentContext`: canal «chat de la web del negocio», con la página que el visitante está mirando
  (título, tipo, producto) como contexto. Formato como WhatsApp (`*negrita*`), máximo 650 caracteres (`ReplyStyle`).
- `AgentConditions::CHANNELS` suma `web`: los procedimientos y secciones pueden aplicar solo a la web.
- El agente no tiene el teléfono del visitante: para el estado de un pedido pide el número del pedido y el correo o el
  teléfono (la herramienta compara como siempre). Puede pedir el WhatsApp o el correo para seguir la conversación.
- Paso a una persona: igual que en la bandeja (aviso al equipo, «Te paso con una persona del equipo»). El widget
  muestra el nombre de pila de quien tomó el chat.
- Costo: cuenta en los mismos límites de IA del espacio de trabajo. Tope adicional por conversación: 60 respuestas de
  la IA por hora (lo demás espera a una persona: traspaso con el motivo `rate_limit`).
- La página va en el contexto del turno (`AgentContext`, nunca en el system): la más reciente entre la de la última
  consulta y la que llegó con el mensaje, como dato del navegador y no como instrucción.
- El seguimiento automático no sale por la web, porque el visitante ya no está: desde la 0.73.0 va por WhatsApp o correo a quien dio permiso (modulos.md M11).
- Desde la 0.76.0 crea leads y llena su ficha como los demás chats, con el origen `web_chat` (modulos.md M18).

### 3.5 Widget, estrategia y versión del plugin
- `Onsite\Models\OnsiteWidget::KINDS` suma `web_chat` (flotante, sin `slot`). Esquema (`WidgetSchema`,
  `WidgetValidator`):

  ```jsonc
  "content": {
    "title": "Chatea con nosotros",            // 1–60
    "subtitle": "Respondemos al instante",     // 0–80
    "greeting": "¡Hola! ¿En qué te ayudo?",    // 1–300, primer mensaje que se ve (no se guarda hasta que el visitante escribe)
    "placeholder": "Escribe tu mensaje…",      // 1–60
    "whatsapp": true,                          // botón «Seguir por WhatsApp» (usa el número del canal de WhatsApp del negocio)
    "proactive": { "enabled": true, "delay": 30, "page_types": ["product", "cart"], "text": "¿Te ayudo a elegir?" }
  },
  "design": { "color": "#4f46e5", "position": "right" }
  ```
  Los disparadores de siempre no aplican (`trigger = immediate`); las páginas, dispositivos y visitantes sí.
- `PublicWidgetConfig::entry()` agrega para `web_chat`:
  `"chat": { "agent_name": "Sofía", "whatsapp_number": "573001234567" | null, "privacy_url": "https://…" | null,
  "consent": { "email": { "label": "…", "version": "v2" } | null, "whatsapp": { "label": "…", "version": "v3" } | null } }`
  (la misma forma `{label, version}` de las demás casillas). `agent_name` es el nombre con el que se presenta el agente,
  o el del negocio; `whatsapp_number`, el del canal de WhatsApp del negocio (o el de su perfil) si el widget lo ofrece.
  Desde la 0.91.0 (plugin 0.1.32), `cases_url` y `cases_label` ponen al pie, junto a la política, el enlace a la página de
  peticiones, quejas y reclamos, si el dueño la prendió y marcó que saliera en el chat (`casos-pqr-ayuda.md` §5).
- `design` en `widgets.json`: las llaves de siempre (`layout`, `position`, `display`, `bg`, `text`, `accent`,
  `accent_text`, `image`, `image_layout`) más `color`; `accent` es el mismo `color`. Se guarda solo `{color, position}`.
- **Versión del plugin:** el paquete `igr-w-chat.js` llega con el plugin **0.1.6**. `widgets.json` no incluye
  `web_chat` para un sitio con un plugin anterior (la versión que informa el sitio), y el editor y la estrategia avisan
  «Actualiza el plugin del sitio a la 0.1.6». Para el editor, `GET onsite/options` trae
  `"web_chat": { "min_plugin": "0.1.6", "outdated_sites": [{ "id", "name", "plugin_version" | null }] }` (los sitios
  conectados con un plugin anterior; el editor solo cuenta el sitio del widget si tiene uno).
- `StrategyRegistry`: `web_chat` («Atiende en tu web con tu agente»), grupo `attention`, `both`, requisitos: un sitio
  conectado y la bandeja; recomendado con el agente prendido (sin agente, responde el equipo). Activar crea el widget
  desde la plantilla y lo prende; pausar lo pausa. Bloque nuevo en `PendingSteps` con la pantalla `onsite` (el plugin
  desactualizado es su paso pendiente).
- Lo que fijó el hub: el mínimo es `PluginRelease::WEB_CHAT_MIN`; un sitio que no ha informado su versión cuenta como
  anterior; la caché de `widgets.json` lleva la versión en la clave; `outdated_sites` incluye los sitios conectados o
  degradados (`id` es el id público del sitio) y la estrategia queda en `attention` con el problema `plugin_outdated`
  (su arreglo lleva a `sitios`).

### 3.6 Bandeja (API de la SPA)
- `InboxQuery::accounts()` y los filtros incluyen `web`.
- Cada conversación web trae `visitor`: `{ "online": true, "last_seen_at": "…", "page": { "url": "…", "title": "…" },
  "source": "Google orgánico" | null, "whatsapp_conversation_id": "cnv_…" | null }` (`online` = consultó hace menos de
  30 s; `whatsapp_conversation_id`, opcional: la conversación de WhatsApp del mismo contacto si existe, la que abre
  «Seguir por WhatsApp» en el perfil del chat; sin ella, el perfil solo dice que tiene WhatsApp en su ficha). La SPA
  solo enlaza la página si es http(s).
- `composer`: como Messenger e Instagram (texto libre, sin plantillas, sin ventana).
- En los demás canales, `visitor: null`. Una conversación web trae además `no_window: true`, `window_open: true` y
  `window_expires_at: null`. `whatsapp_conversation_id` sale con una sola consulta por lista (del mismo espacio de
  trabajo; si el contacto tiene varias, la más reciente).

## 4. Endpoints públicos (navegador → hub)

Como los de `api-connector.md` §8.3: sin firma, por la clave pública del sitio, CORS solo de los dominios del sitio,
`POST` con `Content-Type: text/plain;charset=UTF-8` y cuerpo JSON, `404` con una clave desconocida o un sitio
desconectado, `429` con `{"error":"rate_limited"}`. La forma exacta la fija
`hub/tests/Contract/PublicEndpointsContractTest.php` y el hub simulado del plugin sirve las mismas formas.

### 4.1 El `chat_token`
- Lo emite el hub con el primer mensaje y el navegador lo guarda en `localStorage` (`igr_chat:<site>`). Es un token
  firmado por el hub (HMAC con una clave derivada de la del hub y el sitio) con `{cnv, site, aid, exp}`; vence a los 30
  días sin uso y se renueva con cada mensaje.
- **Solo el `chat_token` deja leer los mensajes de una conversación**, y solo los de esa conversación. Con un token
  vencido, alterado, de otro sitio o de una conversación borrada: `401 {"error":"chat_expired"}` (también al enviar con
  ese token) y el navegador empieza un chat nuevo. Forma: `base64url(JSON)` "." `hex(HMAC-SHA256)`; la clave es
  `HMAC(APP_KEY, "igr-webchat:" + id del sitio)` (`Messaging\WebChat\ChatToken`).
- **Con `chk` (0.90.0, §10):** el token del navegador donde la persona comprobó quién es lleva además esa comprobación
  (`wcc_…`). Desde ese momento, uno sin `chk` ya no abre ese chat.
- Las notas internas, los eventos del sistema, las instrucciones para la IA y lo que escribió el equipo como borrador
  **nunca** salen por estos endpoints: solo los mensajes enviados al visitante y los suyos.

### 4.2 `POST /p/{public_key}/chat/messages` — enviar

```jsonc
// pide
{ "aid": "<_igr_aid>", "widget_id": "wg_…", "chat_token": null, "user_token": null,
  "client_id": "c0a8…-uuid", "text": "Hola, ¿tienen envío a Cali?",
  "page": { "url": "https://tienda.co/producto/x", "title": "Producto X", "type": "product", "product_id": "123" } }
// responde 201
{ "chat_token": "…", "message": { "id": "msg_…", "from": "visitor", "text": "…", "at": "2026-12-06T15:00:00Z", "client_id": "…" },
  "cursor": "msg_…" }
```
- `text` de 1 a 1.000 caracteres (se recorta el espacio); `client_id` de 8 a 64 caracteres `[A-Za-z0-9_-]` (un UUID
  sirve). Si no, `422 {"error":"invalid_request","message":"…"}`.
- El mismo `client_id` devuelve el mismo mensaje (`201`) a quien lo escribió (su `chat_token` o, sin token, el mismo
  `aid`). Usado por otro visitante: `409 {"error":"client_id_conflict"}`.
- Límites: 20 por minuto por IP (con hash) y 8 por minuto por navegador; 300 mensajes del visitante por conversación en
  24 horas (`429`). `widget_id` debe ser un `web_chat` activo del sitio (`404 {"error":"unknown_widget"}` si no).
- **Muchas personas en una misma red (0.84.0):** 100 chats nuevos al día por red y sitio; pasado ese tope no se cierra el
  chat: el `429` trae `verify` y, con un toque de la persona, el mensaje entra (`docs/api-connector.md` §8.4).
- **`v: 5` (0.90.0, §10):** el chat sabe mostrar la tarjeta para comprobar quién es; la respuesta trae `check`. Un código
  escrito en el mensaje se guarda tapado y así vuelve en `message.text`.
- **Un mensaje a la vez (0.84.0):** el navegador manda el siguiente cuando el anterior tiene respuesta. Antes, «Hola» y
  enseguida la pregunta salían los dos sin `chat_token` y el hub abría dos conversaciones y dos contactos.

### 4.3 `GET /p/{public_key}/chat/messages?t=<chat_token>&after=<cursor>&seen=1` — consultar

```jsonc
{ "messages": [ { "id": "msg_…", "from": "visitor|agent|person", "name": "Sofía", "text": "…", "at": "…" } ],
  "cursor": "msg_…",           // el último; sin mensajes nuevos, el mismo que llegó
  "typing": false,             // el agente o una persona está escribiendo
  "status": "open",            // open | closed (cerrado: el siguiente mensaje lo reabre)
  "agent": { "name": "Sofía", "kind": "ai|person" },
  "poll_ms": 3000 }            // cada cuánto volver a consultar
```
- Sin `after`: los últimos 50. Con `after`: los posteriores (hasta 50) y lo que el equipo envió antes y todavía no
  había llegado al navegador (estado `sent`). Solo los mensajes del visitante y los salientes `sent`, `delivered` o
  `read`; un mensaje sin texto no sale. `from: person` lleva el nombre de pila de quien lo escribió, `agent` el nombre
  del agente y los del visitante `name: null`.
- `poll_ms`: 2.000 mientras se espera una respuesta (último mensaje del visitante sin responder, o `typing`), 8.000 con
  el chat a la vista (`seen=1`) y 30.000 si no (para el número de no leídos). El navegador no consulta con la pestaña
  oculta ni con el chat cerrado y sin conversación.
- `agent`: `{name: <nombre de pila>, kind: "person"}` si la IA no atiende y alguien tomó el chat; si no, el nombre del
  agente con `kind: "ai"` si la IA atiende (prendida, `ai_mode = auto` y sin pausa) o `"person"` si no.
- Opcionales `page_url` y `page_title`: la página en la que sigue el visitante (en una petición de otro origen el
  `Referer` solo trae el dominio). El hub guarda la URL sin consulta ni fragmento.
- Límites: 120 por minuto por IP y 40 por minuto por navegador. Responde `Cache-Control: no-store`.
- Desde la 0.72.0 (§9) una consulta sin novedades no toca la base y el navegador puede dejar una conexión abierta.
- Con `v=5` (0.90.0, §10) trae `check`: null o lo que la tarjeta para comprobar quién es tiene que mostrar.

### 4.4 `POST /p/{public_key}/chat/contact` — dejar WhatsApp o correo

```jsonc
{ "chat_token": "…", "aid": "…", "name": "Ana", "email": "ana@correo.co", "phone": "+573001234567",
  "consents": { "email": true, "whatsapp": false } }
// responde 200 { "ok": true }
```
- `CaptureContact` (origen `web_chat:wg_…`, el widget del último mensaje del visitante) une el dato al contacto de la
  conversación y registra cada casilla marcada con su prueba, como un formulario. Al menos un dato (el nombre solo
  también vale); teléfono en E.164 del país del negocio. Límites como el envío de widgets (30/min por IP y 8 por
  navegador). `widget_id` no hace falta.
- **Sin fusión automática:** el correo o el teléfono se unen al contacto de la conversación solo si ningún otro
  contacto los tiene y el contacto no tiene otro correo u otro teléfono. Si son de otro contacto, el dato y sus casillas
  quedan en ese contacto, la conversación sigue con el visitante y nada se fusiona: si no, con solo escribir un correo
  ajeno el agente vería los pedidos y la memoria de otra persona. La fusión la decide el equipo desde el perfil.
- Errores: `422 {"ok":false,"error":"invalid_request","message":"…"}` y `401 {"ok":false,"error":"chat_expired"}`.
  Deja el evento `contact_details` en la conversación y avisa a la bandeja (`InboxUpdated`, motivo `contact`).

### 4.5 Seguir por WhatsApp
- El botón usa el mismo formato del widget de WhatsApp (`texto (ref: TOKEN)`, `cta.clicked` con `wa_ref`): el hub ya une
  ese `wa_ref` con el visitante (`InboundHandler::linkVisitor`), así el chat de WhatsApp queda en el mismo contacto.

## 5. Navegador y plugin

- `tracker/widgets/chat.ts` → `igr-w-chat.js` (`CHUNKS` del runtime: `web_chat` → `chat`; límite de `scripts/check.mjs`:
  6 KB gzip en la 0.21.0 y 12 KB desde la 0.26.0, §7.8). Usa el `Ctx` de siempre (`base`, `aid()`, `token()`, `get`/`post` con `text/plain` y `credentials:'omit'`,
  `track`).
- Guarda en `localStorage` `{ token, cursor, unread }` por sitio. Sin `localStorage` (modo privado estricto) funciona
  mientras la página esté abierta.
- Eventos al tracker: `widget.shown` al mostrar la burbuja, `cta.clicked` con `cta = web_chat_open` al abrir y con
  `wa_ref` al seguir por WhatsApp. Sin cambios en el contrato de eventos.
- El plugin **0.1.6** trae el paquete en `assets/` (lo compila `tracker/scripts/build.mjs`). Nada más cambia en el
  plugin: el HTML del sitio sigue igual para todos (principio 2) y no hay llamadas del servidor de WordPress.
- El hub simulado del plugin (`connector/tests/fixtures/mock-hub.php`) sirve §4.2 a §4.4 con las mismas formas.

## 6. Pruebas (criterios de «listo»)
- **Hub (Pest):** un mensaje crea la conversación web y el contacto (visitante anónimo, `user_token` válido y `aid`
  conocido); el `client_id` repetido no duplica; el `chat_token` de otro sitio, vencido o alterado da `401`; nunca salen
  notas ni eventos del sistema; aislamiento entre espacios de trabajo; límites `429`; `SendPolicy` rechaza marketing por
  web; el agente responde por web con el contexto de la página; estados `delivered`/`read` al consultar; `widgets.json`
  sin `web_chat` con el plugin 0.1.5; la estrategia crea y pausa el widget; contrato de §4 en
  `PublicEndpointsContractTest`.
- **Navegador (Vitest):** envío y consulta con el intervalo de `poll_ms`, pausa con la pestaña oculta, reintento del
  mismo `client_id` tras un error de red, `401` empieza un chat nuevo, el texto nunca se pinta como HTML, apertura
  cuando duda una vez por sesión, una sola burbuja con WhatsApp dentro; tamaño ≤ 6 KB gzip.
- **SPA (Vitest):** canal «Web» en la lista y los filtros, editor sin plantillas, «En la web ahora» y la página, editor
  del widget con su vista previa.
- **Recorrido:** en la tienda de prueba un visitante pregunta por un producto, el agente responde con el precio de la
  tienda, el visitante deja su WhatsApp, una persona toma el chat desde la bandeja y el visitante ve su respuesta.

## 7. Rediseño (0.26.0)

El pedido: «lo siento feito, básico e incompleto». El chat de la 0.21.0 era una caja de mensajes con texto plano: sin
pantalla de inicio, sin forma de tocar una opción, con los productos como enlaces sueltos, sin tema oscuro y con un
editor de cuatro textos. Los referentes (Intercom, Crisp, Tidio, Rep AI) abren con un inicio que invita a escribir,
muestran productos y opciones como tarjetas y botones, piden los datos dentro de la conversación y preguntan cómo les fue
al terminar. Lo que sigue es el contrato del chat nuevo; §1 a §6 siguen valiendo donde §7 no dice otra cosa.

### 7.1 Cómo se ve
El detalle de cada pieza (medidas, teclado, accesibilidad, lo que se guarda) está en `tracker/CLAUDE.md` §8. En resumen:
- **Burbuja** de 60 px del color de la marca, o una píldora con texto (`launcher: label`, «¿Te ayudamos?»); el número de
  no leídos; la X con el panel abierto. Separación del borde configurable (8 a 160 px) para no tapar otros botones.
- **Panel** de 384×640 (pantalla completa en el celular, con el teclado bien manejado), tema claro, oscuro o el del
  sistema (`mode`), cabecera con la foto o la inicial del agente, «en línea», el estado y el menú «Más opciones» (Seguir
  por WhatsApp, Dejar mi WhatsApp o correo, Silenciar el sonido).
- **Inicio** (sin conversación): la cabecera con el degradado de la marca y el título grande, el saludo, hasta 4
  preguntas sugeridas que se envían al tocarlas y, con WhatsApp, la tarjeta «¿Prefieres WhatsApp?».
- **Conversación:** separadores de día, nombre y foto al empezar cada grupo, hora de cada mensaje, «escribiendo»
  animado, opciones como fichas (§7.3), productos y carrito como tarjetas (§7.3), la tarjeta para dejar los datos y la
  calificación (§7.4).
- **Con el panel cerrado:** la vista previa de la respuesta sobre la burbuja, el número en el título de la pestaña y un
  tono corto (`sound`, se puede silenciar).

### 7.2 Esquema del widget
Lo nuevo del widget `web_chat` (`WidgetSchema::webChatExtras()` da los valores de fábrica, que reciben también los chats
guardados antes de la 0.26.0 sin que nadie los edite; `WidgetValidator` los limpia):

```jsonc
"design": { "color": "#4f46e5", "position": "right",
  "mode": "light",            // light | dark | auto (sigue el tema del sistema del visitante)
  "launcher": "icon",         // icon | label (píldora con content.launcher_text)
  "avatar_url": null,         // solo https; si no, la inicial del nombre del agente
  "offset_bottom": 20, "offset_side": 20 },   // 8 a 160 px
"content": { …lo de §3.5,
  "launcher_text": "¿Te ayudamos?",           // hasta 30
  "suggestions": ["¿Qué medios de pago aceptan?", "¿Cuáles son sus horarios?", "Quiero hablar con una persona"],
                                              // hasta 4 de hasta 60, sin vacías ni repetidas; [] guardado a propósito se respeta
  "contact": "handoff",       // handoff | early | off (§7.4)
  "rating": true, "sound": true }
```
En `widgets.json`, `design` suma `mode`, `launcher`, `avatar` (la URL https o null), `offset_bottom` y `offset_side`; el
contenido viaja como se guardó, con lo de fábrica si falta.

### 7.3 Opciones y tarjetas
La consulta (§4.3) con **`v=2`** (la pide el chat nuevo) trae en cada mensaje del agente o de una persona, además del
texto:
- **`options`** `[{n, title}]`: un saliente con opciones (agenda, preguntas de calificación de leads, confirmar una
  acción; `payload.options` de `NumberedOptions`) va sin la lista numerada ni el «Responde con el número» en `text` y
  con las opciones aparte. El chat las pinta como fichas debajo del último mensaje; tocar una envía su título, que el hub
  traduce como siempre (`NumberedOptions::match` → `button_payload`).
- **`cards`** (hasta 3 por mensaje, `WebChatRich::cards`, en lote): cada enlace del texto (ya rastreado, `/c/{código}`)
  que lleva a un producto publicado del catálogo sincronizado sale como
  `{kind: "product", url, title, image?, price, regular_price?, currency?, out_of_stock?}` (`image` solo https;
  `regular_price` solo si está en oferta). El enlace para comprar o pagar de `payload.sell` sale como
  `{kind: "cart" | "payment", url}`. La `url` es la misma rastreada del texto: el clic se cuenta y se atribuye igual. El
  chat quita esa URL del texto para no repetirla.

**Sin `v=2`** (el chat de los plugins 0.1.6 y 0.1.7) el hub responde como en la 0.21.0: el texto completo con la lista
numerada y sin `options` ni `cards`, así un sitio que no ha actualizado no pierde las opciones.

**Fotos y PDF (hub 0.32.0, plugin 0.1.11, revisión de módulos C9):** la bandeja manda por el chat de la web fotos (JPG,
PNG, WebP) y PDF. Con **`v=3`** cada mensaje trae `media` (`{type: image|document, url, name}`, api-connector.md §8.4):
el chat pinta la foto (se abre en otra pestaña al tocarla) o el documento con su nombre, y en la vista previa de la
burbuja dice «📷» o «📄 nombre.pdf». Solo URLs https. Un sitio con el chat de la 0.1.8 a la 0.1.10 recibe el enlace
al final del texto y el editor del widget avisa «Actualiza el plugin a la 0.1.11».

### 7.4 Datos de contacto y calificación
- La consulta trae también **`known`** (la conversación ya tiene a quién escribirle: el contacto tiene correo o
  teléfono, o dejó sus datos en este chat) y **`rated`** (el chat está cerrado y ya se calificó desde el último cierre o,
  desde la 0.88.0, se cerró junto con otros: a esos no se les pregunta nada, `ChatRating::unasked`).
- **Dejar los datos** (§4.4) se ofrece como una tarjeta dentro de la conversación, una sola vez, según
  `content.contact`: `handoff` cuando una persona toma el chat o no hay nadie que responda; `early` después de la
  primera respuesta; `off` solo desde el menú. Nunca con `known`. Las casillas, como siempre, sin marcar.
- **Calificar:** con `content.rating`, el chat cerrado (`status: closed`) y sin `rated`, «¿Cómo te atendimos?» con cinco
  caras.

```jsonc
// POST /p/{public_key}/chat/rating
{ "chat_token": "…", "aid": "…", "score": 5 }   // 1 a 5
// 200 { "ok": true }
```
- Una por cierre: calificar otra vez el mismo cierre cambia el puntaje; si el chat se reabre y se vuelve a cerrar, se
  puede calificar de nuevo. `409 {"ok": false, "error": "not_closed"}` si el chat no está cerrado (el chat quita la
  tarjeta), `422 {"ok": false, "error": "invalid_request", "message"}` fuera de 1 a 5, `401 chat_expired`. Límites: 30 por
  minuto por IP y 8 por navegador.
- Deja el evento `visitor_rating` (actor `contact`, `data.score`) en la conversación: la bandeja lo pinta en la historia
  del chat («Calificó la atención: 😍 5 de 5») y cuenta en los resultados (§7.6).

### 7.5 Editor y vista previa (SPA)
- **Editor** (`features/onsite/editors/WebChatEditor.tsx`) por secciones: **Apariencia** (colores sugeridos y uno propio,
  tema, lado, botón con ícono o texto, foto del agente con su vista y error si no es https, separación del borde),
  **Bienvenida** (título, subtítulo, saludo, texto de la caja y las preguntas sugeridas, cada una editable y con
  «Quitar», «Agregar una pregunta» hasta 4 e «Ideas para empezar» de tienda o de servicios), **Durante la conversación**
  (cuándo pedir los datos, calificación, sonido y WhatsApp; aviso si no hay un WhatsApp conectado,
  `options.web_chat.has_whatsapp`) y **Apertura cuando duda**.
- **Vista previa** (`ChatPreview.tsx`): el chat del sitio con los mismos colores, formas y textos, en cinco momentos
  (inicio, conversación con tarjeta y opciones, con tu equipo, al terminar con la calificación y solo la burbuja), con
  el nombre con el que responde (`options.web_chat.agent_name`: el de tu agente o el de tu negocio). En el inicio se
  puede escribir: quien puede configurar el agente (`manageInbox`) recibe la respuesta del agente en borrador
  (`POST agent/sandbox` con `config: draft` y `situation.channel = web`), como en «Pruébalo».
- **Plugin viejo:** con un sitio en un plugin anterior a 0.1.6 el aviso de §3.5; con el 0.1.6 o el 0.1.7,
  «Actualiza el plugin a la 0.1.8 para ver el chat nuevo» (`options.web_chat.redesign_plugin` y `old_chat_sites`), con
  el botón de descarga: ese sitio sigue con el chat de antes, que funciona.

### 7.6 Resultados
En «Resultados» del widget, en lugar de vistas y envíos (un chat no los tiene): `GET onsite/widgets/{id}/stats?days=`
de un `web_chat` responde (`Messaging\Queries\WebChatStats`)

```jsonc
{ "chat": { "range": { "from", "to" },
            "totals": { "chats", "ai_only", "with_team", "handoffs", "contacts", "ai_rate", "contact_rate",
                        "ratings", "rating_avg", "rating_happy", "orders", "revenue" },
            "daily": [ { "date": "2026-12-01", "chats": 4 } ] },
  "currency": "COP" }
```
- **Chats:** conversaciones del sitio del widget (o de todos si no tiene sitio) con un mensaje del visitante en el
  periodo. **Solo la IA:** las que nadie del equipo respondió ni se pasaron a una persona; **con tu equipo**, las que sí.
  **Datos dejados:** con el evento `contact_details`. Las tasas son fracciones (null sin chats).
- **Calificación:** promedio y porcentaje de 4 y 5 de los `visitor_rating` del periodo.
- **Ventas:** pedidos pagados del periodo atribuidos a un mensaje de estos chats o hechos con un carrito que armó la IA en
  uno de ellos, en la moneda del espacio de trabajo. Para un negocio sin tienda, la SPA muestra los traspasos en su
  lugar.
- La SPA (`ChatStats.tsx`) lo pinta con tarjetas de cifras, la tendencia diaria y su tabla, y un estado vacío que lleva
  a la bandeja.

### 7.7 Lo que no cambia
El contrato de eventos (sin `schema_version` nuevo), el `chat_token`, los límites de §4, la regla de no fusionar
contactos (§4.4), que el chat nunca envía marketing y que el HTML del sitio es el mismo para todos.

### 7.8 Plugin y tamaño
- El chat nuevo llega con el plugin **0.1.8** (`PluginRelease::WEB_CHAT_REDESIGN`). No hace falta un mínimo nuevo: el
  hub sigue sirviendo al chat de antes (§7.3 sin `v=2`) y los campos nuevos de `widgets.json` el chat de antes los
  ignora.
- El paquete pasa de 6 a **12 KB gzip** como máximo (`tracker/scripts/check.mjs`): es una aplicación de mensajería
  completa, solo se descarga en los sitios con el chat activo y después de la página, y no pasa por el tracker, que sigue
  en 6 KB.
- El hub simulado del plugin (`connector/tests/fixtures/mock-hub.php`) acepta en `POST /_chat/reply` `options`, `cards` y
  `close: true`, y sirve `POST /chat/rating`.

### 7.9 Pruebas
- **Hub (Pest, `WebChatTest`, `PublicEndpointsContractTest`):** opciones aparte y tarjetas de producto (oferta, agotado,
  foto solo https) y de carrito con `v=2`; sin `v=2`, el texto completo; tocar una opción llega como su respuesta;
  calificar solo cerrado, de 1 a 5, una por cierre, en la bandeja y en los resultados; `known` y `rated`; esquema nuevo
  con los valores de fábrica y la limpieza de las preguntas; resultados del widget; `onsite/options` con
  `agent_name`, `has_whatsapp` y los sitios con el chat de antes.
- **Navegador (Vitest, `tracker/test/chat.test.ts`):** la consulta con `v=2`, preguntas sugeridas, opciones, tarjetas,
  contacto y sus modos, calificación, tema, texto del botón, foto, separación y sonido.
- **SPA (Vitest, `features/onsite/webChat.test.tsx`):** el editor por secciones, la vista previa en sus momentos y
  escribiendo en ella, los resultados y su estado vacío, y los avisos del plugin.

## 8. A la medida (0.59.0, plugin 0.1.21)

El botón y la ventana del chat, y el botón flotante de WhatsApp, se personalizan como en Intercom, Tidio o Crisp. Una
sola clase manda: `Onsite\Support\LauncherStyle` (valores de fábrica, limpieza en `WidgetValidator` y lo que publica
`widgets.json`). **Los valores de fábrica son lo que se veía antes**: un chat o un botón guardado antes de la 0.59.0, o
uno nuevo sin cambios, publica exactamente lo mismo que antes.

### 8.1 Esquema
```jsonc
"design": { …lo de §7.2,
  "launcher": "icon",                 // icon (círculo) | rounded (cuadrado redondeado) | label (píldora con texto)
  "launcher_icon": "chat",            // chat | bubble | dots | lines | forum | help | headset | sparkle
  "launcher_image_url": null,         // https; va en lugar del ícono
  "launcher_size": 60,                // 44–76 px (WhatsApp: 56)
  "launcher_bg": null, "launcher_fg": null,   // #RRGGBB; sin color, el de la marca y el texto que mejor se lea
  "launcher_shadow": "medium",        // none | soft | medium (la de siempre) | strong
  "launcher_animation": "none", "launcher_animation_delay": 5,   // pulse | bounce | shake, a los 0–120 s
  "launcher_badge": true,             // el número de no leídos
  "mobile_position": null, "mobile_offset_bottom": null, "mobile_offset_side": null,   // null = igual que en el computador
  "appear": "load", "appear_after": 5,          // load | time (segundos) | scroll (% de la página)
  "panel_width": 384, "panel_height": 640, "panel_radius": 20,   // 320–480, 440–760, 0–28
  "font": "site",                     // site | system | rounded | geometric | serif (pilas del sistema, nada de Google Fonts)
  "header": "gradient", "header_color": null, "header_color2": null, "header_always": false,   // gradient | solid | plain
  "visitor_bubble": null, "agent_bubble": null,
  "auto_open": "off", "auto_open_after": 10 },  // off | time | scroll; solo en el computador y una vez por sesión
"content": { …lo de §7.2,
  "agent_name": "",                   // hasta 40; vacío = el del agente o el del negocio
  "status_hours": false,              // «en línea» o «Te respondemos …» según el horario del negocio
  "offline_text": "", "whatsapp_title": "", "whatsapp_body": "", "contact_title": "", "contact_body": "",
  "rating_title": "", "rating_body": "" }       // vacíos = los textos de siempre
```
El botón de WhatsApp usa las llaves comunes (`launcher` `label`, `icon` o `rounded`, tamaño, sombra, animación,
posición por dispositivo y `appear`) y suma `wa.color = "custom"` con `launcher_bg`/`launcher_fg`. Las páginas y los
dispositivos donde sale el chat son los de siempre (`targeting.pages` y `targeting.devices`).

### 8.2 Lo que publica `widgets.json`
Solo lo que cambia: `design.vars` (variables CSS `--bs`, `--br`, `--lb`/`--lf`, `--sh`, `--obm`/`--osm` y, en el chat,
`--pw`/`--ph`/`--pr`, `--ff`, `--hb`/`--hf`, `--vb`/`--vf`, `--ab`/`--af`; en WhatsApp, también `--ob`/`--os`),
`animation {kind, delay}`, `appear` y `auto_open` `{mode, value}`, `mobile_position`, y en el chat `icon` (el trazo SVG),
`launcher_image`, `badge: false` y `header_always: true`. Los colores de texto los calcula el hub (`ReadableColor`) y las
sombras, fuentes e íconos salen de las tablas de `LauncherStyle`, nunca de lo que escribe el cliente. Con
`status_hours`, `chat.hours` trae el mismo horario que el saludo del botón de WhatsApp, con el subtítulo como texto de
abierto y `offline_text` (o «Te respondemos {cuando}») fuera de horario; el navegador decide con la hora del negocio.

### 8.3 Navegador y plugin
- `tracker/widgets/lib/launcher.ts` (compartido por `igr-w-chat.js` e `igr-w-wa.js`): aplica `vars` en línea, decide
  cuándo aparece (y cuenta la vista al aparecer), cuándo se abre solo y la animación. Las hojas de estilo usan
  `var(--x, valor de siempre)`, así que un paquete nuevo con un widget sin cambios se ve igual.
- Llega con el plugin **0.1.21** (`PluginRelease::WEB_CHAT_STYLE`). Con uno anterior, el chat y el botón siguen como
  antes (ignoran las llaves nuevas); el editor avisa «Actualiza el plugin a la 0.1.21 para ver todas estas opciones»
  solo si se usa algo nuevo (`options.web_chat.old_style_sites`, `options.wa_button.old_style_sites`).
- Tamaños: `igr-w-chat.js` 12.175 B de 12.288 y `igr-w-wa.js` 3.614 B de 3.712 (gzip).

### 8.4 Editor y vista previa (SPA)
- `WebChatEditor` por partes, en una sola fila: **Apariencia** (color, tema y letra), **Botón** (forma, ícono o imagen,
  tamaño, colores, sombra, llamar la atención, no leídos y la burbuja de saludo), **Ventana** (tamaño y esquinas,
  cabecera, burbujas, quién atiende y el estado según el horario), **Textos** (inicio, fuera de horario, sugerencias y
  tarjetas) y **Comportamiento** (cuándo aparece, abrir solo, dispositivos, páginas, posición por dispositivo y durante
  la conversación). Cada parte lleva la vista previa a su momento (el botón cerrado, el inicio o la conversación).
- El botón de WhatsApp (`WaWidgetEditor`) comparte los controles (`editors/LauncherFields.tsx`): forma, tamaño, color
  (de WhatsApp, de la marca u otro), sombra, animación, posición por dispositivo y cuándo aparece.
- La lógica pura está en `features/onsite/launcher.ts` (rangos, variables, colores legibles y cabecera iguales a los del
  hub) y `ChatPreview` usa las mismas variables, escaladas, con el estado «Fuera de horario» como momento.

### 8.5 Pruebas
- **Hub (Pest, `WebChatStyleTest`):** lo de antes publica lo mismo, validación (colores, https, rangos), lo que se
  publica, cabecera, textos y horario, el botón de WhatsApp, el aviso del plugin y `widgets.json` igual desde la caché.
- **Navegador (Vitest, `tracker/test/launcher.test.ts`):** sin cambios como antes, variables, ícono e imagen, aparición,
  abrir solo (no en el celular), animación, no leídos, textos y el estado fuera de horario, en el chat y en WhatsApp.
- **SPA (Vitest, `launcher.test.ts`, `webChat.test.tsx`, `waButton.test.tsx`):** las partes del editor y su efecto en
  la vista previa, y el aviso del plugin.
- **De punta a punta (manual, 0.59.0):** una página local con el `widgets.json` del hub y los paquetes del plugin, en
  computador y celular con Playwright: cada opción se aplica y un mensaje enviado llega a la bandeja.

---

## 9. En vivo (0.72.0, plugin 0.1.24)

Antes, cada visitante con el chat a la vista preguntaba cada 2 a 8 segundos y cada pregunta hacía unas 12 consultas a la
base. Con 1.000 chats abiertos eran entre 125 y 500 peticiones por segundo casi siempre para responder «nada nuevo».

### 9.1 Consultar sin tocar la base
- `WebChat\WebChatPulse` guarda la última respuesta **sin mensajes nuevos** por permiso y sitio (60 s) junto con la marca
  de la conversación (`ws:{id}:webchat:rev:{cnv}`). Si la consulta es la misma (cursor, versión, `seen`, `live`) y la marca
  no cambió, se responde esa: cero consultas a la base. Los límites por red y por navegador valen igual y la bandeja
  sigue viendo al visitante en línea con su página.
- La marca cambia (`touch`) al guardar un mensaje del chat de la web, cuando cambia quién atiende o el estado de la
  conversación, con «escribiendo», la calificación y los datos de contacto. Sale de los modelos (`Message::saved`,
  `Conversation::saved`), después del commit. Lo que se cambie con un `UPDATE` directo se ve a los 60 s como mucho.
- Funciona con los plugins de antes: el navegador no manda nada nuevo.

### 9.2 La conexión abierta
- El navegador (`v=4`) recibe `live`, la dirección de un `EventSource` hacia el **hub Mercure que ya trae FrankenPHP**, en
  el proceso `growth-app` y en el mismo dominio (`/.well-known/mercure`, sin nada nuevo que instalar ni abrir). El permiso
  (JWT HS256, 1 hora) solo deja escuchar esa conversación; nadie sin permiso se conecta y publicar pide el del hub.
- `WebChatPulse::touch` avisa (`WebChatLive::notify`) solo si ese navegador tiene la conexión abierta. **El aviso no lleva
  datos**: el navegador consulta con su `chat_token`, así que un aviso perdido o repetido no cambia nada.
- El hub da la dirección solo si la conversación está abierta y tuvo un mensaje en las últimas 24 horas. Con ella, el
  navegador consulta cada 60 s (para seguir «en línea», 90 s de margen), cada 15 s si espera respuesta y cada 5 s con
  «escribiendo», por si un aviso se pierde.
- Si algo no la deja (plugin de antes, una red que la corta, un FrankenPHP sin Mercure, el hub de avisos caído), el chat
  sigue por consultas. `notify` no insiste por un minuto si no le responden.
- **Servidor:** `bin/growth-web` la enciende en `growth-app` si esta versión de FrankenPHP la entiende, con la clave
  derivada de `APP_KEY` (`growth-env derive igr-live`, la misma de `WebChatLive::key`). Se apaga con
  `IGR_WEBCHAT_LIVE=false`.

### 9.3 Pruebas
- **Hub (`WebChatLiveTest`):** cero consultas sin novedades (con `v=3` y `v=4`), lo que cambia se ve enseguida, el permiso
  y la clave del sitio, los límites, la dirección con su firma, el aviso sin datos solo a quien tiene la conexión y la
  caída del hub de avisos.
- **Navegador (`chat.test.ts`):** abrir, avisar, un aviso durante una consulta, pestaña oculta, cortes y rechazos.
- **Servidor (`infra/tests/system`):** encendida solo en `growth-app` y apagada con un FrankenPHP que no la entiende.
- **Carga:** docs/rendimiento.md §9.

---

## 10. Comprobar quién es (0.90.0, plugin 0.1.31)

Antes de dar o cambiar algo de una persona, el chat le pide un código que le llega a su correo o a su WhatsApp. Qué se
decidió y por qué está en `docs/diseno/conexiones-abiertas.md` §6; aquí, cómo funciona. Viene apagado y, apagado, el
agente contesta igual que antes.

### 10.1 Una sola regla
- `WebChat\Verify\ChatIdentity::of($chat)` responde null (otro canal o apagado: no se pide nada), `asks` (falta) o
  `proven` (lo comprobó y todavía vale). La preguntan las herramientas del agente, lo que la IA sabe de la persona, la
  bandeja y el navegador: ninguno lo decide por su cuenta. Se prende con `content.verify` del widget `web_chat`; manda el
  chat prendido de ese sitio. No sale en `widgets.json`: el navegador se entera cuando el hub le pide algo.
- **Las herramientas del agente** pasan todas por `Agent\Tools\IdentityGate` (`AgentToolbox::for`). `PERSONAL` son las que
  dicen o cambian algo de alguien; `OPEN`, las de todos. Una que no está en ninguna espera el código y hace fallar una
  prueba. En `asks` no se ejecutan: el chat muestra la tarjeta y la IA recibe qué escribirle, nunca si esa persona está
  registrada. Lo que nació en ese mismo chat (la cita que agendó, el paquete que compró) sigue abierto. `my_quotes` (0.92.0) va en `PERSONAL` con la misma excepción: sin comprobarlo, solo las cotizaciones
  que se mandaron en ese chat; `prepare_quote`, en `OPEN`. Igual los casos (0.93.0): `my_cases` y `add_to_case` van en `PERSONAL` y, sin comprobarlo, solo ven los que nacieron en ese chat; `open_case`, en `OPEN`, porque reclamar no pide
  identificarse. Al comprobar quién es, el caso que abrió ahí pasa a su nombre (`HandOver`). Y la página de una cotización mandada por ahí no saluda por su nombre a quien no ha dejado sus datos en ese chat (`QuotePage::known`).
- **Las acciones propias** (`Agent\Support\PersonalActions`): la que consulta con el correo o el teléfono de la ficha
  espera siempre; las que el dueño marcó (`content.verify_actions`), también; y cualquiera que tome algo de la ficha,
  cuando esa ficha ya era de alguien antes de este chat. Un tipo de acción que toma datos de la ficha lo declara con
  `Runners\TakesFromProfile`; si lo olvida, los recibe vacíos (`ActionCall::for(profile: false)`).

### 10.2 El código
- `web_chat_checks`: una fila sin canal es la tarjeta abierta, esperando el dato (60 minutos). Al escribirlo, esa fila es
  el primer código; cada uno que pida después es otra. `ChatChecks` tiene los cinco pasos: `ask`, `request`, `verify`,
  `close` («Ahora no») y `leave` («Salir»).
- Seis números. Se guarda su huella (HMAC con la clave de la app, atada a la fila: el mismo número en otro chat no sirve),
  se compara en tiempo constante con todos los que ese chat pidió y siguen vivos, porque los correos llegan en desorden, y
  uno equivocado les cuenta un intento a todos. Cinco intentos, diez minutos, una vez.
- **La misma respuesta exista o no ese dato.** La petición no busca a nadie: guarda la fila, cuenta los topes y contesta.
  `SendCheckCode` (cola `messages:live`, cifrado) busca después de quién es (`CheckPerson`). Si no es de nadie guarda una
  huella cualquiera y no manda nada; ni acertando ese número se entra.
- **Topes** (`config/igr-public.php` → `chat_check`): 30 segundos entre un código y otro, 3 por hora desde un chat, 3 por
  hora y 5 al día al mismo correo o número, 20 por hora desde una red y 200 por hora en un negocio; y 60 códigos probados
  por hora desde una red, en cualquier chat. Con los tres de su chat ya usados, el agente lo pasa a una persona.
- **El mensaje** (`CheckMessage`) es de servicio (`authentication`, cumplimiento.md §4.1). En `messages` el código queda
  tapado (`••••••`): el de verdad espera cifrado en la caché lo que vale (`Support\SecretText`) y se pone al salir. Si la
  cola se demoró y venció, no sale. Por WhatsApp, con la plantilla de autenticación del número oficial (`CheckTemplate`).
- **Escrito en el mensaje** (`TypedCheck`): mientras se lo están pidiendo, su correo, su WhatsApp o el código también
  sirven en la caja de siempre. El código se tapa antes de guardar el mensaje y la IA no recibe ni uno ni otro. Si venía
  con algo más («es 482 913, y quiero cancelarla»), eso sí lo contesta el agente. Es lo que hace funcionar un plugin
  anterior, que no muestra la tarjeta.

### 10.3 El chat pasa a su dueño
- `HandOver`, en la misma transacción: pasa **esta visita** (lo escrito sin una pausa de más de 30 minutos; lo que el
  equipo tardó en contestar no cuenta) con lo que se agendó, se compró o se pidió en ella. Los perfiles no se unen.
  - Todo el chat es de esta visita: pasa entero. Si ella ya tenía uno en ese sitio se juntan (`JoinChats`): queda el de
    actividad más reciente, con los mensajes de los dos.
  - Trae mensajes de otro día: se quedan con el visitante y lo de hoy va al chat de ella, el que tenía o uno nuevo.
  - En ese navegador ya lo había comprobado **otra** persona: no pasa nada de lo escrito; ella empieza en su chat.
- `ChatPass` dice qué abre cada `chat_token`. En un chat que ya es de alguien solo entra el navegador que lo comprobó
  (`chk`), y ve desde donde empezó esa visita (`from_message_id`), no lo que esa persona habló otro día en otro lugar. A
  las 24 horas queda `locked`: no lee ni escribe hasta que lo compruebe otra vez, y entonces sigue donde iba. Con el
  interruptor apagado de nuevo, todos entran como siempre.
- **Contesta lo que ya había preguntado:** `Agent\Jobs\AnswerAfterCheck` (cola `ai:live`) vuelve con la respuesta. Si
  mientras tanto escribió otra cosa, le contesta el turno de ese mensaje. Si atiende una persona se le avisa
  (`conversation.identity_verified`), y si la IA no puede, el chat le queda a alguien con lo que falta.

### 10.4 Endpoints
`POST /p/{clave}/chat/check` (su correo o su WhatsApp, u otro código), `POST …/chat/check/code` (el código: devuelve el
`chat_token` con el que sigue) y `POST …/chat/check/end` («Ahora no» o «Salir»). La forma exacta, en
`docs/api-connector.md` §8.4. Todos responden con `check`, el paso en el que va: `to`, `code`, `done`, `locked` o null.

### 10.5 Navegador y plugin
- `igr-w-verify.js` (2,7 KB gzip) baja solo cuando el hub pide comprobar; quien nunca lo necesita no lo descarga. En
  `igr-w-chat.js` queda lo que toca la conversación: cambiar el `chat_token` sin perder un mensaje, y cerrar la vista
  cuando vence (`tracker/CLAUDE.md` §8).
- La casilla del código abre el teclado de números, acepta «482 913» o el mensaje completo pegado y el que sugiere el
  celular (`one-time-code`), y se manda sola con los seis números. «Mandar otro» tiene cuenta regresiva y «Cambiar el
  correo» vuelve al primer paso. Con lector de pantalla, los errores se anuncian y la cuenta regresiva no.
- Dos pestañas: una deja el código nuevo en `localStorage` y las demás lo toman. Sin almacenamiento funciona mientras la
  página esté abierta.

### 10.6 Bandeja y configuración (API de la SPA)
- `GET inbox/conversations/{id}` trae `identity`: null o `{state: asked|proven, channel, to, at, until, problem}`, con el
  correo o el número tapado (`CheckForTeam`). `problem` (`nobody`, `failed`) solo lo ve el equipo. En la conversación,
  el evento `identity_check` cuenta cada paso; el de quien ya lo comprobó no se pliega con los demás.
- `POST inbox/conversations/{id}/identity` («Acciones» → «Comprobar quién es», `AskIdentity`): primero sale un mensaje de
  quien atiende y después la tarjeta. Sin poder pedirlo, `422` con el motivo (`identity_off`, `identity_done`,
  `identity_no_channel`, `identity_gone`, `identity_spent`).
- `GET onsite/options` → `web_chat.check` (`CheckSetup`): cómo va cada camino, lo que cobra Meta por código, las acciones
  propias y las webs con un plugin anterior. `POST wa-templates/check-code` crea en Meta el mensaje con el código, solo
  con el clic de quien administra lo que se envía.

### 10.7 Pruebas
- **Hub:** `WebChatCheckTest` (recorrido, adivinar, topes, vencido, repetido, de otro chat, dos chats con un correo, un
  correo en dos fichas, otra persona en el mismo computador, sin correo pero con WhatsApp), `WebChatIdentityTest` (el
  agente y sus herramientas, el chat tomado por una persona, la IA apagada, todo igual con el interruptor apagado),
  `SecretMessageTest`, `WebChatCheckSetupTest`, `WebChatCheckPrivacyTest`, `ChatIdentityTest` (bandeja),
  `WebChatCheckTenancyTest` y el contrato en `PublicEndpointsContractTest`.
- **Navegador (`verify.test.ts`):** la tarjeta contra un hub simulado: teclado, pegar, lector de pantalla, dos pestañas,
  sin almacenamiento, sin red y vencida.
- **De punta a punta (manual, 0.90.0):** una página local con el plugin compilado y el hub, en computador, celular y
  oscuro, con la bandeja abierta al lado: pedirlo desde «Acciones», correo mal escrito, código equivocado, el bueno
  pegado, la respuesta, las 24 horas y «Salir de este chat».
