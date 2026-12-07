# Varios agentes por función (0.23.0)

> Parte de la hoja de ruta de `docs/estrategia.md` §8. Lee antes `docs/inteligencia.md` §6.7 (agente), §6.14
> (procedimientos y borrador que se publica), §6.15 (calidad medible), `docs/diseno/acciones-revisor.md` (0.22.0) y
> `hub/CLAUDE.md` §12. Métricas que mueve: chats resueltos y ventas desde conversaciones.

---

## 1. Qué es

Hoy el negocio tiene **un** agente que atiende todo. En la 0.23.0 puede tener, además, agentes con una función
(ventas, soporte, cobranza, citas o uno propio). Cada uno tiene su nombre, su forma de hablar, sus instrucciones, sus
procedimientos y lo que puede hacer, y **reglas** dicen a quién va cada chat. Un agente le pasa el chat a otro con lo que
ya se habló, sin que el cliente repita nada, y cada uno muestra sus resultados.

Decisiones de producto:

- **El agente principal no desaparece.** Es el de siempre (la configuración actual) y atiende todo lo que ninguna regla
  manda a otro. Un negocio que no crea agentes no ve ningún cambio.
- **Lo del negocio se comparte; lo de la función es de cada agente.** Todos leen la misma ficha, la misma biblioteca, las
  mismas reglas aprendidas, la memoria de cada cliente y los mismos horarios de atención y revisor. Cada agente tiene su
  personalidad, sus instrucciones, sus procedimientos, sus habilidades, sus acciones y su descuento (si no los define,
  usa los del principal).
- **El cliente habla con un equipo, no con un laberinto.** Un chat lo atiende un agente a la vez. El traspaso entre
  agentes es interno: el nuevo responde en el mismo turno y se presenta solo si tiene otro nombre. Hay topes contra el
  ping-pong y, si se pasan, el chat va a una persona.
- **Todo entra en el borrador que se publica** (0.17.0): crear, cambiar o borrar un agente y sus reglas se prueba en
  «Pruébalo» y se publica con «Antes / Después», versiones y «Deshacer».

Referencias: respond.io deja que un agente de IA asigne el chat a otro agente de IA, a una persona o a un equipo
([respond.io, asignar](https://respond.io/help/ai-skills/ai-skill-assign-to-agent-or-team)); Kommo pone un agente por
etapa del embudo, el chat abierto sigue con el agente que lo atiende y el número de agentes activos depende del plan
([Kommo, usar agentes](https://support.kommo.com/docs/work-with-ai-agents)). Intercom va al revés y junta ventas y
soporte en un solo agente ([CX Today](https://cxtoday.com/intercom-fin-ai-agent-sales-expansion)): por eso aquí un solo
agente sigue siendo lo normal y los demás son opcionales.

Lo que no es: no hay agentes que conversen entre ellos ni que atiendan un chat a la vez; no hay agentes con otra ficha
u otra biblioteca (eso es otro negocio: otro espacio de trabajo); las reglas no reemplazan la asignación a personas de
la bandeja (`inbox.rules`).

## 2. Cómo se ve

- **Estudio del agente → selector de agente arriba** («Principal ▾», con el emoji y el nombre; `?agente=<clave>`). Al
  elegir otro, las secciones propias de cada agente (Cómo habla, Instrucciones, Procedimientos, Lo que hace, Pruébalo)
  muestran y guardan lo de ese agente; en cada una, un aviso discreto «Usa lo del principal» con «Personalizar» cuando
  el agente no lo define. Las compartidas (Lo que sabe, Cómo aprende, Por revisar, Avisos y traspasos, Revisión de una
  persona) llevan «Compartido por todos los agentes».
- **Nueva sección «Agentes»** del estudio:
  - Lista: el principal arriba y cada agente con su emoji, nombre, función, estado (Activo, En pausa, Nuevo sin
    publicar), un resumen de sus reglas («WhatsApp de cobros · cuando hablan de pagos») y lo de los 30 días (chats,
    resueltos sin persona, ventas).
  - **«Nuevo agente»** desde una plantilla: Ventas, Soporte, Cobranza, Citas (solo con servicios) o En blanco. La
    plantilla trae nombre, emoji, para qué sirve, instrucciones por secciones, habilidades, procedimientos sugeridos y
    una regla propuesta. Todo queda en borrador y se puede editar antes de publicar.
  - Tope del plan a la vista («2 de 3 agentes»); con el tope lleno, el botón dice cuál plan da más.
  - **«A quién va cada chat»**: reglas en orden, cada una en una frase («Si llega por **WhatsApp de cobros** → 💳
    Cobranza», «Si llega de un **anuncio** → 🛍️ Ventas», «Si el cliente habla de **su pedido, un envío o una garantía**
    → 🧰 Soporte»), con subir, bajar, editar y borrar. Gana la primera que se cumple; si ninguna, el principal.
    «Probar una situación» elige canal, número, si viene de un anuncio, si es cliente y un mensaje de ejemplo, y dice qué
    agente lo atendería y por qué regla (o por qué ninguna).
  - **«Pasar a otro agente»** (por agente): encendido por defecto; a cuáles puede pasar (todos por defecto) y «cuándo»
    (texto corto opcional que lee el agente).
- **Editor de una regla** (hoja): condiciones combinables (todas deben cumplirse): canales, números o cuentas concretas
  (las conectadas, por nombre), de dónde llegó (cualquiera o un anuncio), cliente (cualquiera, nuevo o que ya compró),
  horario (cualquiera, dentro o fuera) y **tema** (uno de los de fábrica: «quiere comprar», «su pedido o un envío»,
  «reclamo o garantía», «pagos o cobros», «agendar o cambiar una cita», o uno propio con una descripción corta).
- **Pruébalo** con varios agentes: «Probar como: Principal / Ventas / … / Según las reglas». Con «según las reglas» la
  prueba dice qué agente tomó el chat y, si hubo traspaso, lo muestra en la conversación («🛍️ Ventas le pasó el chat a
  🧰 Soporte: pregunta por una garantía»).
- **En la bandeja**:
  - La fila de un chat que atiende la IA muestra el emoji del agente; el filtro «Agente» (Principal, Ventas…) está junto
    a los canales.
  - La barra de la IA del chat dice «Atiende 🧰 Soporte» y su menú permite **cambiar de agente** (o volver al principal).
  - La línea de tiempo marca los traspasos («🛍️ Ventas → 🧰 Soporte · pregunta por una garantía») y los cambios
    manuales.
- **Desempeño**: un selector «Todos / Principal / Ventas / …» filtra las cifras, la calidad, los temas y la experiencia;
  la tabla «Por agente» compara chats atendidos, resueltos sin persona, pasados al equipo, pasados a otro agente, nota
  media y ventas desde conversaciones.
- **Inicio**: «Ventas desde conversaciones» abre su detalle con el reparto por agente cuando hay más de uno.

## 3. Hub

### 3.1 Modelo

- `ai_agents` (`Models\AgentProfile`, prefijo `agt_`, `BelongsToWorkspace`; migración nueva): `key` (única por espacio
  de trabajo, `^[a-z0-9_]{2,32}$`, nunca `main`), `name` (≤ 40), `role` (`sales|support|collections|booking|custom`, de
  la plantilla), `avatar` (emoji ≤ 8), `description` (≤ 300: para qué sirve; la leen los demás agentes para saber a quién
  pasar), y lo que puede personalizar, `null` = usa lo del principal: `persona_name`, `personality`, `scope`,
  `instruction_sections` (misma forma y topes que las del principal), `skills`, `actions` (lista de claves de acciones de
  la 0.22.0; `null` = todas las activas), `discount_rules`, `follow_up`, `max_steps`, `handoff_assignees` (≤ 10 miembros:
  a quién asigna cuando este agente pasa el chat al equipo; vacío = las reglas de siempre), `transfer` (`{enabled, to:
  list<clave>|null, when ≤ 300}`). Además `status` (`active|paused`, se cambia al instante, fuera del borrador), `position`,
  `published` (la foto publicada, como `AgentProcedure`), `pending_delete`, `created_by`, `updated_by`.
- **Borrador:** la fila es el borrador; `published` es lo que usan los chats. Un agente nuevo tiene `published = null`
  (no atiende hasta publicar). Borrar marca `pending_delete` y desaparece al publicar. Mismo patrón que los
  procedimientos (0.17.0).
- `ai_agent_settings.routing` (JSON, en `AgentConfig::DRAFT_FIELDS`): lista ordenada (≤ 20) de `{agent, conditions}` con
  `conditions = {channels: list<canal>, accounts: list<cha_…>, source: any|ad, customer: any|new|returning, hours:
  any|open|closed, topic: null|purchase|order|complaint|payment|booking|custom, topic_text ≤ 200}`.
  `Support\AgentRouting::normalize` limpia (`AgentConditions` para las partes comunes); una regla a un agente borrado o
  en pausa se salta.
- Instrucciones compartidas: cada sección del principal suma `shared` (bool, `false` por defecto): «También para los
  demás agentes». Un agente lee sus secciones y, después, las del principal marcadas `shared`.
- Procedimientos: `ai_agent_procedures.agents` (JSON, migración nueva; `null` = todos los agentes, como hasta hoy; una
  lista de claves con `main` para el principal). Un procedimiento creado desde la página de un agente nace solo para ese
  agente.
- Conversación: `conversations.ai_agent_id` (nulo = principal, índice) y `ai_transfer` (JSON cifrado: `{from, to, reason,
  summary, at}`, el último traspaso; se borra al cerrar el chat como las instrucciones, y con `DeleteContactData`).
- Turnos: `ai_agent_turns.ai_agent_id`. Notas de calidad: `conversation_scores.ai_agent_id` (el agente del último turno
  calificado). Lo que envía la IA guarda `payload.ai_agent` (la clave, `main` para el principal) sin migrar `messages`.
- Topes: `Entitlements::limit('ai_agents')` (agentes además del principal) o `igr-ai.agents.max` (10) como techo. Planes
  de fábrica: Tienda · Crece 2, Tienda · Pro 5, Servicios · Pro 3, Agencia 10, Plataforma sin tope; los demás 0. El
  editor de planes de la plataforma suma el campo. Con el tope bajado, los agentes de más quedan en pausa (los más
  nuevos primero) y se avisa al dueño.

### 3.2 La configuración de un agente

- `AgentConfigView` suma `agents` (los publicados o los del borrador, según la vista) y `agent` (el que se está leyendo,
  `null` = principal). `AgentConfig::forAgent(AgentConfigView $view, ?string $key): AgentConfigView` devuelve la vista
  **efectiva**: una copia sin guardar de los ajustes del principal con lo que el agente personaliza encima (`persona_name`,
  `avatar`, `personality`, `scope`, `instruction_sections` = las suyas + las `shared` del principal, `skills`,
  `discount_rules`, `follow_up`, `max_steps`) y los procedimientos filtrados por `agents`. Así `PromptBuilder`,
  `AgentToolbox`, `AgentContext` y `ReplyGuard` no cambian: leen `$run->settings` como siempre. **Nunca** armes la mezcla
  en otro lado.
- `AgentToolbox::for` respeta `actions` del agente (solo `action_<clave>` de la lista) y suma `transfer_to_agent` (§3.4)
  si hay otros agentes activos a los que puede pasar.
- El system sigue estable **por agente** (la caché de prompts va por agente; con ≤ 10 agentes el costo de escritura es
  acotado). Lleva, para el traspaso, la lista de los agentes a los que puede pasar con su `description`.
- `changes()`, `publish()`, `discard()`, `snapshot()` (`SNAPSHOT_SCHEMA` 2, con `agents` y `routing`), `restore()`,
  `undo()` y `diff()` incluyen los agentes y las reglas («Nuevo agente Soporte», «Regla 2: ahora va a Cobranza»). Una
  foto de esquema 1 se lee como «solo el principal».

### 3.3 A quién va cada chat

- `Support\AgentRouter::route(Conversation, Message, AgentConfigView): RouteDecision` (`agent`, `rule` índice o null,
  `topic`, `confidence`). Se decide:
  - cuando la IA va a atender un chat **sin agente** (`conversations.ai_agent_id` vacío y sin decisión en el ciclo);
  - al empezar un **ciclo nuevo** (el chat estaba cerrado y vuelve a escribir).
  Dentro de un ciclo el chat sigue con su agente (como en Kommo): solo cambia por traspaso o a mano.
- Reglas en orden; la primera que se cumple gana. Las condiciones sin tema se evalúan sin IA (canal, cuenta, anuncio con
  `AgentConditions::cameFromAd`, cliente nuevo o recurrente, horario). Si una regla tiene **tema**, se pregunta una sola
  vez por mensaje, con todos los temas de las reglas pendientes:
  - `Support\TopicDetector` (función `agent_routing`, grupo `fast`, salida estructurada `{topic, confidence}`, con el
    mensaje y las últimas 6 líneas sin correos ni teléfonos, como `ClassificationContext`; en caché 10 min por texto y
    temas). Gana con confianza ≥ 0,6.
  - Sin IA o si falla: el clasificador de siempre (`purchase` → «quiere comprar», `support` → «su pedido o un envío»,
    `complaint` → «reclamo») y frases claras para `payment` («pagar», «pago», «cuota», «abono», «saldo pendiente»,
    «link de pago», «comprobante») y `booking` («cita», «agendar», «reservar», «turno», «cambiar la hora»). Los temas
    propios solo con IA.
- La decisión se guarda (`ai_agent_id` y el evento `agent_routed` con la regla y el tema, actor `ai`) **antes** del
  turno, con el candado de la conversación que ya usa `RunConversationAgent`. Un agente en pausa o borrado cae al
  principal.
- `AgentAttention` no cambia: decide **si** atiende la IA; el router, **cuál** agente.

### 3.4 Pasar a otro agente

- Herramienta `transfer_to_agent` (`Tools\TransferTools`), solo si el agente tiene `transfer.enabled` y hay a quién:
  `{agent: enum de claves, reason ≤ 200, summary ≤ 600}`. Con «cuándo» del agente en la descripción de la herramienta.
- Al llamarla, `Actions\TransferConversationAgent` (con `lockForUpdate`):
  1. Topes: no al mismo agente; no de vuelta al que acaba de pasarlo por el mismo mensaje; ≤ 2 traspasos por mensaje del
     cliente y ≤ 4 por chat al día. Pasado un tope, `UpdateConversation::handoff(…, 'agent_loop')` (a una persona).
  2. Cambia `ai_agent_id`, guarda `ai_transfer` y el evento `agent_transferred` `{from, to, reason}` (actor `ai`).
  3. Termina el turno sin enviar nada (`status = transferred`) y despacha en el momento `RunConversationAgent` para el
     mismo mensaje con el agente nuevo (`answered()` no cuenta un turno `transferred`).
- El agente nuevo recibe en `AgentContext` (nunca en el system) «Te pasó este chat {nombre}: {motivo}. Lo que ya se sabe:
  {resumen}». Las cifras del resumen cuentan como del cliente para `ReplyGuard` solo si aparecen en lo que escribió el
  cliente o en los resultados de herramientas del chat (el resumen no inventa hechos). Si el nombre de quien se presenta
  cambia, la primera respuesta se presenta en una línea («Hola, soy Laura, de soporte»): regla de `PromptBuilder`.
- Cambio a mano: `Actions\ChangeConversationAgent` desde la bandeja (`PUT inbox/conversations/{id}/ai-agent {agent}`,
  `null` = principal): evento `agent_changed` (actor la persona), sin `ai_transfer`.
- Traspaso al equipo (no a otro agente): igual que hoy (`handoff`), pero si el agente tiene `handoff_assignees`,
  `AssignConversation::auto($c, among: …)` elige entre esas personas disponibles (turnos como siempre) y, si ninguna
  está, sigue con las reglas de la bandeja.

### 3.5 Plantillas de agentes

`Support\AgentRoleTemplates` con los textos en `lang/es/agents.php` (lo regional en `lang/es_MX` y `lang/es_VE`, como los
procedimientos):

| Plantilla | Emoji | Habilidades | Regla propuesta |
|---|---|---|---|
| Ventas | 🛍️ | productos, carrito, conocimiento, calificación | tema «quiere comprar» o llega de un anuncio |
| Soporte | 🧰 | pedidos, conocimiento, acciones de consulta | tema «su pedido o un envío» o «reclamo o garantía» |
| Cobranza | 💳 | pedidos (con el enlace de pago), conocimiento | tema «pagos o cobros» |
| Citas (servicios) | 📅 | agenda, conocimiento, calificación | tema «agendar o cambiar una cita» |
| En blanco | 🤖 | lo del principal | ninguna |

Cobranza nunca presiona, amenaza ni da por pagado algo (`PaymentClaims` sigue mandando); `get_order_status` devuelve el
`pay_url` de un pedido de ese contacto que espera pago (`orders.pay_url`, 0.16.0). Una plantilla sin tienda no ofrece
Ventas con carrito ni Cobranza de pedidos (usa `useBusiness`/`business_type`).

### 3.6 Resultados por agente

- `AgentPerformance` y `ConversationQuality` aceptan `agent` (clave o `main`) y devuelven `by_agent`: chats atendidos
  (conversaciones con turnos del agente en el periodo), resueltos sin persona, pasados al equipo, pasados a otro agente,
  recibidos de otro agente, nota media y temas. Una sola consulta agrupada (sin una por agente).
- `MoneyGenerated::fromConversations` suma `agents: {clave: {revenue, orders}}` con el agente del mensaje atribuido
  (`payload.ai_agent`; los de antes de la 0.23.0 son del principal). Sigue siendo **la** consulta del dinero.
- `InboxQuery`: filtro `ai_agent` y `ai_agent {key, name, avatar}` en la fila y el chat (una consulta para todos).

### 3.7 API de la SPA

Rutas en `routes/api/agent.php` (ver con `ws.useInbox`; crear, editar, borrar, pausar, ordenar y las reglas con
`ws.manageInbox`, como el resto del estudio). La clave del principal es `main` en todas partes.

- `GET agent/agents?view=draft|published` → `{agents: [AgentRow], routing: [Rule], limits: {max, used, upgrade_plan},
  templates: [{role, name, avatar, description, available, reason}], topics: [{key, label}] (los de fábrica),
  accounts: [{id, channel, name}] (las cuentas conectadas para las reglas), main_stats_30d: {…las cifras de
  stats_30d del principal} | null (0.23.1, para su tarjeta)}`. El principal **no** va en `agents`.
  - `AgentRow = {key, name, role, avatar, description, status (active|paused), is_new (nunca publicado), pending_delete,
    own: {persona_name, personality, scope, instruction_sections, skills, actions, discount_rules, follow_up,
    max_steps} (cada uno `null` = usa lo del principal), transfer: {enabled, to (null = todos), when},
    handoff_assignees: [usr_…], stats_30d: {chats, resolved, handoffs, transfers_out, transfers_in, avg_score, revenue,
    orders}}`.
  - `Rule = {agent, conditions: {channels, accounts, source, customer, hours, topic, topic_text}}`.
- `GET agent/agents/{key}?view=` → `{agent: AgentRow, effective: {…las mismas claves de own con el valor que rige}}`.
- `POST agent/agents {template, name?}` → 201 `{agent}`; en el tope, 422 `{message, code: 'limit', upgrade_plan}`.
- `PUT agent/agents/{key} {name?, avatar?, description?, own?: {…parcial; null = vuelve a usar lo del principal},
  transfer?, handoff_assignees?}` (siempre en el borrador) → `{agent}`.
- `DELETE agent/agents/{key}` (en el borrador: `pending_delete`; uno nunca publicado se borra del todo).
- `POST agent/agents/{key}/pause|resume` (al instante) y `PUT agent/agents/order {keys}` (al instante; solo el orden).
- `PUT agent/routing {rules}` (en el borrador) → `{routing}`; `POST agent/routing/simulate {channel, account_id?, source,
  customer, hours, text, view?}` → `{agent, rule (índice o null), topic, confidence, why}` (cuenta contra el límite de
  la IA).
- Secciones del principal: `instruction_sections[].shared` (bool) por el guardado de siempre.
- Procedimientos: `agents` (lista de claves con `main`, o `null` = todos) en la lista y al guardar.
- `POST agent/sandbox {…, agent?: clave | 'main' | 'route'}` responde además `agent: {key, name, avatar}`,
  `routed: {rule, topic} | null` y `transfers: [{from, to, reason}]`.
- Bandeja: `PUT inbox/conversations/{id}/ai-agent {agent: clave | 'main'}`. Con agentes además del principal, la fila y
  el chat traen `ai_agent: {key, name, avatar}` (el principal incluido) y la lista trae `ai_agents: [{key, name,
  avatar}]` para el filtro `ai_agent=<clave|main>`; sin agentes, `ai_agent` es `null` y `ai_agents` `[]`. Los eventos
  del chat: `agent_routed {to, rule, topic}`, `agent_transferred {from, to, reason}` y `agent_changed {from, to}`
  (claves; la SPA pone los nombres con `ai_agents`).
- `GET agent/performance?agent=` y `GET agent/quality?agent=` filtran y suman `by_agent: [{key, name, avatar, chats,
  resolved, handoffs, transfers_out, transfers_in, avg_score, revenue, orders}]` (vacío sin agentes).
- Inicio: `GET home` suma en las ventas desde conversaciones `agents: [{key, name, avatar, revenue, orders}]` cuando hay
  más de un agente.

## 4. Pruebas (criterios de «listo»)

- Sin agentes nada cambia: la suite del agente pasa igual y el system del principal es el mismo byte a byte.
- Un agente personalizado solo en la personalidad usa todo lo demás del principal; uno con habilidades propias no ofrece
  las herramientas apagadas; uno con `actions` solo ve esas acciones; las secciones `shared` del principal llegan a
  todos.
- Rutas: por canal, por cuenta, por anuncio, por cliente nuevo, por horario y por tema (con la IA de prueba y sin IA por
  frases); la primera que se cumple gana; un agente en pausa cae al principal; dentro del mismo ciclo el chat sigue con
  su agente; en un ciclo nuevo se vuelve a decidir.
- Traspaso: el agente nuevo responde **una** vez al mismo mensaje con el resumen en el contexto; no hay respuesta del
  que pasó; dos traspasos de ida y vuelta por el mismo mensaje terminan con una persona; `handoff_assignees` asigna entre
  esas personas.
- Borrador: un agente nuevo no atiende hasta publicar; `changes()` lo muestra; «Deshacer» y «Volver a esta versión»
  devuelven agentes y reglas; una foto de esquema 1 se restaura.
- Tope del plan: crear de más responde 422 con el plan que da más; bajar el tope pausa los más nuevos.
- Resultados: `by_agent` y `MoneyGenerated` reparten por el agente del mensaje atribuido.
- Tenancy: agentes, reglas y la decisión no se ven entre espacios de trabajo.
- SPA: selector de agente en el estudio, crear desde plantilla, editar y ordenar reglas, «Probar una situación», el
  agente en la fila y en la barra del chat, cambiar de agente y el filtro de Desempeño (Vitest); recorrido en el
  navegador.

## 5. Lo que se decidió en el hub al implementar

Precisiones del hub frente a lo de arriba (las secciones 1 a 4 son las que acordó la SPA):

- **Prefijo `agp_`** (no `agt_`): `agt_` ya es el de los turnos (`AgentTurn`).
- **El ciclo:** `conversations.ai_routed_at` dice que el agente ya se decidió en este ciclo. Cerrar, reabrir y el ciclo
  nuevo de `OnInboundMessage` lo vacían; `ai_agent_id` se queda hasta que el ciclo nuevo decide (así la bandeja sigue
  mostrando quién lo atendía). Cerrar también borra `ai_transfer`. `agent_routed` solo se guarda si lo atiende un agente
  o si cambia (que el principal siga con un chat sin agente no deja eventos). Un chat con un agente que se pausó o se
  borró vuelve al principal con su `agent_routed {to: main}`.
- **El traspaso responde en el mismo candado:** en lugar de despachar otro `RunConversationAgent`, `SalesAgent` repite el
  turno con el agente nuevo dentro del mismo candado del chat (sin carreras con otro mensaje y sin otra vuelta por la
  cola). El turno que pasó queda `transferred` con `handoff_reason = agent:<clave>` y `validation.transfer {to,
  reason}`; las herramientas que consultó cuentan como hechos para el agente siguiente. «Pruébalo» aplica los mismos
  topes con lo que pasó en la prueba.
- **El resumen no es un hecho:** no entra en los hechos de `ReplyGuard`; el contexto lo dice («un dato o una cifra vale
  solo si lo dijo el cliente o salió de una herramienta»). La línea para presentarse va en el contexto del turno, no en
  el system, para que el system siga estable por agente.
- **El dinero por agente** va con el agente del **último turno que armó el carrito** (`ai_agent_turns.cart_id` →
  `ai_agent_id`), no con `payload.ai_agent`: lo que suma la IA en `MoneyGenerated` ya sale de los carritos del agente, y
  así la venta y su agente salen de la misma fila. Los turnos de antes de la 0.23.0 son del principal. La nota de
  calidad guarda el agente del último turno calificado que no fue un traspaso.
- **Al equipo:** `UpdateConversation::handoff(..., array $among = [], ?string $agent = null)` y el evento `handoff` suma
  `agent` (sin él para el principal). `AssignConversation::auto($c, $among)` reparte entre las personas del grupo que
  estén conectadas, con turnos propios del grupo; si ninguna, sigue con las reglas de la bandeja. Con la asignación
  automática apagada en la bandeja tampoco reparte el grupo.
- **El seguimiento** (0.10.0) lo escribe el agente del chat y no ofrece `transfer_to_agent`.
- **Rutas de más:** `POST agent/agents/{key}/restore` devuelve uno que se borraba al publicar. Claves reservadas: `main`,
  `route` (lo que pide «Pruébalo» para que decidan las reglas) y `order` (la ruta del orden).
- **Validación:** una regla con tema propio sin descripción responde 422 en `rules.<n>.conditions.topic_text` (sin
  descripción la regla quedaría sin tema y tomaría todos los chats). `avatar` acepta hasta 16 caracteres sin letras ni
  números (un emoji con modificadores).
- **Tema sin IA:** las frases claras dan confianza 0,7; el clasificador de siempre, la suya con 0,6 como mínimo.
  `simulate` calcula el horario con el del negocio si no se pide uno y limpia correos y teléfonos del texto.
- **Tope del plan:** las filas en total (activas y en pausa) tampoco pasan del techo `igr-ai.agents.max`. «Deshacer» y
  «Volver a esta versión» traen los agentes que no caben en pausa. `EnforceAgentLimit` corre desde `AssignPlan` y
  `SavePlan` y avisa con `agent.limit` (grupo conversaciones). Los planes de fábrica reciben `ai_agents` en la migración
  desde `config/igr-plans.php`.
- **La plantilla Soporte** sin tienda no propone la regla de pedidos; Ventas sin tienda no busca en el catálogo ni arma
  carritos; Soporte solo trae las acciones de consulta.
- **Negocios de servicios (0.23.1):** Ventas y Soporte traen su descripción, sus secciones y su «cuándo pasa el chat»
  sin pedidos ni envíos (`agents.templates.<rol>.services` en `lang/es/agents.php`; Ventas propone una cotización o una
  cita y Soporte pasa a Ventas a quien quiere contratar). Cobranza sigue pidiendo una tienda.
- **El plan que da más (0.23.1):** `upgrade_plan` es el más barato **del mismo tipo** (tienda u otros servicios, por
  `plans.metric`) que da más agentes; si no hay, `null` y la SPA dice «Ver los planes». Antes a un negocio de servicios
  se le ofrecía «Tienda · Pro».
- **Las frases de las reglas (0.23.1):** el hub y la SPA usan las mismas palabras para cada tema («quiere comprar o
  saber precios», «pregunta por un pedido que ya hizo», «trae una queja», «habla de pagos o cobros», «pide una cita o
  reserva») y el horario no repite «llega» cuando ya va el canal o la cuenta («Si llega por chat de la web y fuera de
  tu horario»).

## 6. Lo que asumió la SPA

- **El agente elegido en el estudio** va en la dirección (`?agente=<clave>`) y se conserva al moverse entre secciones;
  sin agentes además del principal el estudio es el de siempre (no hay selector). Desde «Agentes», «Configurar» abre
  «Cómo atiende» con ese agente.
- **Lo de otro agente se guarda con su propia barra** (`AgentSaveBar`), que sube si también hay cambios del principal
  sin guardar. Lo heredado se ve con los valores del principal sin poder cambiarse y «Personalizar» lo copia; «Volver a
  usar lo del principal» guarda `null`. En la personalidad de otro agente solo se cambian el estilo y el saludo (el
  nombre y el emoji van en su tarjeta; las notas del tono son del principal). «Revisar» las instrucciones lee el
  borrador del principal: en las de otro agente no se ofrece.
- **El orden** de los agentes se cambia con flechas (subir y bajar), no arrastrando, y se guarda al instante.
- **Las reglas** se guardan enteras en cada cambio (`PUT agent/routing` con la lista completa). Al quitar un canal, las
  cuentas de ese canal dejan de contar en la regla. Los temas de fábrica salen de `topics`; el propio pide su
  descripción.
- **«Pruébalo»** ofrece «Probar como» con el agente del estudio o «Según las reglas» (`agent: 'route'`), y debajo de cada
  respuesta quién respondió, por qué regla y los traspasos.
- **Procedimientos:** «Qué agentes lo usan» (todos o algunos, el principal incluido) solo con varios agentes; uno nuevo
  creado desde la página de un agente es solo de ese agente.
- **Publicar:** los agentes y las reglas se leen en frases con el nombre de cada agente.
- **Bandeja:** el emoji del agente en la fila, el filtro «Agente» solo con agentes además del principal, «Atiende 🧰
  Soporte ▾» en la barra de la IA con «Cambiar de agente» y «Deshacer», y los eventos con los nombres de `ai_agents`
  (un agente que ya no está se dice «un agente que ya no está», sin la clave). El principal va primero y una sola vez,
  lo mande o no el hub en `ai_agents`.
- **Desempeño y Calidad:** «Todos / Principal / …» filtra la pantalla y «Por agente» muestra la tabla; sin agentes no
  se ve. **Inicio** reparte las ventas desde conversaciones por agente cuando hay más de uno.
- **Un hub sin la 0.23.0** se ve como «sin agentes» (`normalizeAgents` completa la respuesta).
- **Ajustes del recorrido (0.23.1):** en la fila de la bandeja el emoji del agente reemplaza al robot (no van los dos);
  la tarjeta del principal muestra sus cifras como las demás; la función no se repite bajo el nombre cuando es la misma
  («Ventas»); la plantilla vacía se llama «En blanco»; las condiciones de una regla van una por renglón y en el celular
  los botones de cada regla bajan a su propio renglón; «Probar una situación» no repite la regla (solo el tema); en el
  Inicio, «Por agente» solo aparece cuando algún agente vendió y el principal sin nombre propio se llama «Principal», no
  «Principal (principal)».
