# API pública, webhooks y servidor MCP (M19)

> Guía para quien integra otro sistema con Imagina Growth: Zapier, Make, n8n, un CRM, un ERP, los productos de Imagina o un agente de IA. La referencia de cada endpoint (parámetros y respuestas) la genera Scramble en `https://growth.imagina.cloud/api/docs` (solo la ven el dueño y los administradores del espacio de trabajo).

---

## 1. Autenticación

- Cada token pertenece a **un espacio de trabajo** y se crea en **API e integraciones → Tokens** (dueño o administrador, permiso `manageApi`).
- Se envía en cada petición: `Authorization: Bearer igr_…`.
- El token completo se muestra **una sola vez**. El hub guarda solo su hash y los primeros caracteres (`igr_12|abCD…`) para reconocerlo en la lista.
- Revocar un token lo apaga al instante (`401 token_revoked`).
- **Vencimiento y permisos (0.81.0).** Un token puede tener un día de vencimiento (opcional; sirve todo ese día en la hora del negocio); después responde `401 token_expired`. Con «Editar» se le cambian el nombre, los permisos y el vencimiento sin cambiar el token, así que lo conectado sigue igual; un token vencido vuelve a servir con una fecha nueva. Los de los productos de Imagina y los conectados con OAuth no se editan.
- Un token no es de una persona: sigue funcionando aunque quien lo creó salga del equipo. Crea un token por integración.

## 2. Alcances

| Alcance | Permite |
|---|---|
| `contacts:read` | Listar, buscar y ver contactos (datos personales enmascarados) |
| `contacts:write` | Crear o unir contactos y registrar sus consentimientos |
| `contacts:pii` | Ver correos, teléfonos y nombres completos; recibir datos personales en webhooks creados por la API |
| `events:write` | Enviar eventos del servidor y métricas web |
| `orders:read` | Ver pedidos |
| `segments:read` | Ver segmentos y su número de miembros |
| `campaigns:write` | Crear **borradores** de campaña (y, en MCP, de segmento) |
| `leads:read` | Ver leads y, desde Claude o ChatGPT, sus notas y sus tareas (0.90.0) |
| `leads:write` | Crear leads y cambiarlos; desde Claude o ChatGPT, también anotar y poner o completar tareas (0.90.0) |
| `conversations:read` | Leer los chats de la bandeja, sus mensajes y las plantillas que pueden salir (0.80.0) |
| `conversations:write` | Responder chats con las mismas reglas de la bandeja (0.80.0) |
| `appointments:read` | Ver servicios, horarios libres, citas (0.80.0) y paquetes de sesiones (0.83.0) |
| `appointments:write` | Agendar, mover y cancelar citas (0.80.0) |
| `payments:read` | Ver los enlaces de pago (0.80.0) |
| `payments:write` | Crear enlaces de pago; para mandarlos por el chat hace falta además `conversations:write` (0.80.0) |
| `cases:read` | Ver los casos (solicitudes, quejas, reclamos, devoluciones, garantías y sugerencias), sin las notas del equipo (0.94.0) |
| `cases:write` | Abrir casos (0.94.0) |
| `webhooks:manage` | Suscribir y borrar webhooks (REST hooks de Zapier, Make y n8n) |
| `analytics:read` | Consultar métricas e indicadores |
| `agent:read` | Leer lo que sabe el agente de ventas (solo MCP, 0.70.0) |
| `agent:write` | Cambiar lo que sabe el agente de ventas; sin permiso para la bandeja queda por revisar (solo MCP, 0.70.0) |
| `mcp` | Usar el servidor MCP (se agrega solo a los tokens de tipo MCP) |

Sin el alcance, la respuesta es `403 missing_scope`. Los alcances nuevos no se agregan solos a los tokens que ya existen: para usarlos, agrégalos al token con «Editar» (0.81.0) o crea otro.

## 3. Plan y límites

- El plan debe incluir el módulo `api` (y `mcp` para el servidor MCP). Si no, `402 plan_required`.
- Límite por token y minuto: `api_requests_per_minute` del plan, **120** por defecto. Cada respuesta trae `X-RateLimit-Limit` y `X-RateLimit-Remaining`; al pasarlo, `429 rate_limited` con `Retry-After`.
- Cada petición autenticada suma al uso mensual `api_requests` del espacio de trabajo (M21).
- Antes de revisar el token (0.67.0): cada red tiene un tope de **120** respuestas `401` por minuto en `/v1` y `/api/mcp`; al pasarlo, `429 rate_limited` con `Retry-After`. Un token que funcionó en las últimas 24 horas no pasa por ese tope, así que un cliente que comparte la IP con otros no se frena por los errores de ellos.

## 4. Formato

- JSON en UTF-8, fechas ISO 8601, montos como texto decimal (`"282000.00"`) en la moneda del negocio salvo que el campo diga otra.
- IDs con prefijo: `ws_`, `st_`, `ct_`, `ord_`, `sg_`, `cmp_`, `ld_`, `whk_`, `cnv_` (conversación), `msg_` (mensaje), `tpl_` (plantilla), `ap_` (cita), `bs_` (servicio), `sf_` (persona que atiende), `pyl_` (enlace de pago), `case_` (caso), `cev_` (algo que pasó en un caso) y `usr_` (persona del equipo).
- **Paginación por cursor:** `?limit=` (1 a 100, 25 por defecto) y `?cursor=` con el `next_cursor` de la respuesta anterior. Lo más nuevo primero. `next_cursor: null` = última página.

```json
{ "data": [ … ], "next_cursor": "eyJpZCI6IjAxSkQ…" }
```

## 5. Errores

Siempre con la misma forma; `code` es estable (para programas) y `message` va en español (para personas):

```json
{ "error": { "code": "validation_failed", "message": "Revisa los datos enviados.", "fields": { "email": ["El correo no es válido."] } } }
```

| HTTP | `code` |
|---|---|
| 400 | `bad_request` |
| 401 | `unauthenticated`, `token_revoked`, `token_expired` |
| 402 | `plan_required` (el plan no incluye la API o, al agendar, la agenda) |
| 403 | `missing_scope`, `forbidden` |
| 404 | `not_found` |
| 409 | `idempotency_conflict`, `idempotency_in_progress`, `leads_disabled`; al responder un chat, `outside_hours` y `try_later` (con `Retry-After`); en citas, `slot_taken`, `payment_required`, `paid_appointment` y `conflict` |
| 422 | `validation_failed`, `no_site`, `invalid_query`, `events_rejected`; al responder un chat, los motivos de la tabla «Conversaciones» (§7); en citas, `not_allowed`; en enlaces de pago, `no_payment_account` |
| 429 | `rate_limited`; al abrir un caso, `too_many_cases` (los dos con `Retry-After`) |
| 501 | `vitals_not_enabled` |
| 503 | `unavailable` (con `Retry-After`: otra persona está agendando en ese momento) |

## 6. Idempotencia

Las escrituras (`POST contacts`, `events`, `campaigns`, `leads`, `webhooks`, `conversations/{id}/messages`, `appointments` con sus `reschedule` y `cancel`, `payment-links`, `cases`, y `PATCH leads/{id}`) aceptan `Idempotency-Key: <tu-clave>` (hasta 255 caracteres). Durante 24 h:

- la misma clave con el mismo cuerpo devuelve la respuesta guardada con `Idempotent-Replayed: true`;
- la misma clave con otro cuerpo responde `409 idempotency_conflict`.
- los rechazos (4xx) también se guardan: para volver a intentar lo que se rechazó (por ejemplo, después de `outside_hours`), usa una clave nueva.

Al responder un chat o abrir un caso, manda siempre la clave: la misma nunca envía dos mensajes ni abre dos casos, aunque hayan pasado las 24 h.

Los eventos además son idempotentes por `event_id`.

## 7. Endpoints (`/api/v1`)

| Método y ruta | Alcance | Qué hace |
|---|---|---|
| `GET me` | — | Espacio de trabajo, alcances del token y límite por minuto |
| `GET contacts` | `contacts:read` | Lista o busca: `email`, `phone` (exactos, con índice ciego), `updated_since` |
| `GET contacts/{ct_…}` | `contacts:read` | Contacto con sus consentimientos |
| `POST contacts` | `contacts:write` | Crea o une por correo/teléfono (`email`, `phone`, `first_name`, `last_name`, `city`, `country`, `renewal_at` (AAAA-MM-DD, flujo 20 de renovación; `null` la borra), `tags`, `overwrite`, `site_id`, `consents`) |
| `POST events` | `events:write` | Hasta 100 eventos: `custom.*`, `form.submitted`, `identify` |
| `POST vitals` | `events:write` | Métricas web de Imagina Turbo (501 hasta que exista `page.vitals`) |
| `GET orders` · `GET orders/{ord_…}` | `orders:read` | Pedidos; filtros `contact_id`, `status`, `paid`, `created_since`, `updated_since` (por la hora en que llegó aquí, ver abajo); el detalle trae las líneas |
| `GET segments` · `GET segments/{sg_…}` | `segments:read` | Segmentos con `member_count` |
| `POST campaigns` | `campaigns:write` | Borrador de campaña (`name`, `channel`, `segment_ids`) con `panel_url` para revisarla. `needs_approval` (0.94.0): `true` si en ese negocio toda campaña necesita aprobación; nadie la programa sin ella, y se pide desde la revisión en el panel |
| `GET leads` · `GET leads/{ld_…}` | `leads:read` | Leads; filtros `stage`, `contact_id`, `temperature`, `lost_reason_key`, `updated_since`. `lost_reason` es el motivo como se lee; `lost_reason_key`, `lost_reason_label` y `lost_reason_detail`, la clave en la lista del negocio, su nombre y lo que se escribió (0.92.0). `paid` es lo que ha pagado: si lo ganó un pago (`won_by_payment`), en las ventas cuenta eso y no `value` (0.85.0) |
| `GET leads/lost-reasons` | `leads:read` | Los motivos por los que se pierde un lead en ese negocio: `key` (no cambia si le cambian el nombre), `label` y `active` (0.92.0) |
| `POST leads` | `leads:write` | Crea el lead (`contact_id` o `email`/`phone`, `service`, `value`, `message`, `external_id`, `source`) |
| `PATCH leads/{ld_…}` | `leads:write` | `stage` (+ `lost_reason_key` de la lista y `lost_reason`, el detalle; una clave que no existe se ignora y no frena el cambio), `value` (nunca menos de lo que ya pagó: 422), `next_step`, `next_step_at`, `external_crm_id` |
| `GET analytics/catalog` | `analytics:read` | Métricas y dimensiones con su definición |
| `POST analytics/query` | `analytics:read` | `metrics` (1–4), `dimensions` (0–2), `from`, `to`, `compare`, `granularity`, `channel`, `device`, `city`, `limit` |
| `GET analytics/kpis` | `analytics:read` | KPI del tablero, los chats, sus ventas, los leads y las citas por `month=AAAA-MM` o `from`/`to`, con comparación (`compare_period` dice con qué fechas); con `daily=1`, también `daily`, una fila por día (0.80.0) |
| `GET conversations` · `GET conversations/{cnv_…}` | `conversations:read` | Chats de la bandeja; filtros `contact_id`, `status` (`open`, `pending`, `closed`), `channel` (`whatsapp`, `messenger`, `instagram`, `web` y, desde la 0.96.0, `email`), `updated_since` (con mensajes desde esa hora). `outcome`, `outcome_name` y `closed_at` dicen cómo terminó la última vez que se cerró (0.88.0) |
| `GET conversations/{cnv_…}/messages` | `conversations:read` | Mensajes del chat, lo más nuevo primero |
| `GET conversations/{cnv_…}/templates` | `conversations:read` | Plantillas aprobadas que pueden salir por el número de ese chat y sus variables |
| `POST conversations/{cnv_…}/messages` | `conversations:write` | Responde con `text` o con `template_id` + `variables`; `reply_to`, `keep_ai` |
| `GET booking-services` · `GET booking-services/{bs_…}/slots` | `appointments:read` | Servicios que se pueden agendar y sus horarios libres (`date`, `days` hasta 14, `staff_id`) |
| `GET appointments` · `GET appointments/{ap_…}` | `appointments:read` | Citas, con lo que vale, lo pagado y lo que falta (0.82.0); filtros `from`, `to`, `status`, `contact_id`, `updated_since` |
| `POST appointments` | `appointments:write` | Agenda (`contact_id`, `service_id`, `start`, `staff_id`, `notes`) |
| `POST appointments/{ap_…}/reschedule` · `…/cancel` | `appointments:write` | Mueve a otro horario libre (`start`) o cancela (`reason`) |
| `GET booking-packages` | `appointments:read` | Paquetes de sesiones que tiene el negocio, con cuántos se vendieron y cuántos siguen en uso (0.83.0); filtro `state` (`on_sale`, `paused`, `archived`) |
| `GET package-purchases` · `GET package-purchases/{pku_…}` | `appointments:read` | Paquetes que compró la gente, con sus sesiones y su vencimiento (0.83.0); filtros `contact_id`, `package_id`, `status` (`active`, `used`, `expired`, `refunded`, `pending`), `updated_since` |
| `GET payment-links` · `GET payment-links/{pyl_…}` | `payments:read` | Enlaces de pago; filtros `contact_id`, `status`, `updated_since`. `paid_amount` es lo que queda cobrado y `refunded_amount`, la parte que se devolvió (0.84.0) |
| `POST payment-links` | `payments:write` | Crea un enlace (`contact_id` o `conversation_id`, `concept`, `amount`, `kind`, `hours`) y, con `send: true`, lo manda por ese chat |
| `GET cases` · `GET cases/{case_…}` | `cases:read` | Casos; filtros `status` (`received`, `reviewing`, `waiting`, `resolved`, `cancelled` u `open`, los tres primeros), `kind`, `contact_id`, `number` y `updated_since`. El detalle trae `history` (0.94.0) |
| `POST cases` | `cases:write` | Abre un caso (`contact_id`, `email`/`phone` o `conversation_id`; `kind`, `what`, `subject`, `order_id`, `appointment_id`, `reference`, `received_at`, `notify`) (0.94.0) |
| `GET/POST webhooks` · `DELETE webhooks/{whk_…}` | `webhooks:manage` | Suscripciones REST hooks (§10) |

**Comparación (0.76.0):** `compare` es `month` (los mismos días del mes pasado), `previous` (el periodo anterior), `year` o `none`. Sin mandarlo, un mes del calendario se compara con los mismos días del mes pasado y cualquier otro rango con el periodo anterior, como en el panel; la respuesta trae el modo que se usó. Si el rango llega hasta hoy, el tramo con el que se compara se corta en la misma hora (0.84.0). Si el negocio casi no existía en ese tramo (su primera venta es posterior), la comparación llega en `null` (0.84.0). `revenue` son todas las ventas del negocio por su fecha de pago (`orders_revenue` + `links_revenue` + `won_revenue`, inteligencia.md §1).

### «Lo nuevo desde…» en pedidos (0.80.0)

`updated_since` compara con la hora en que el pedido **llegó o cambió en Imagina Growth** (`synced_at` en cada pedido), no con la fecha de la tienda: un pedido que la tienda manda tarde también aparece. La primera página trae `next_updated_since`: guárdalo y mándalo como `updated_since` en la siguiente consulta. Va dos minutos atrás a propósito, así que un pedido puede venir repetido: reconócelo por su `id`.

### Contactos y consentimiento

- Sin `contacts:pii`, `email`, `phone`, `first_name` y `last_name` vuelven enmascarados (`a***@ejemplo.com`).
- Los consentimientos **solo** se registran si vienen en `consents`: `[{ "channel": "whatsapp", "action": "granted", "legal_text_version": "v3", "occurred_at": "…", "page_url": "…" }]`. Quedan con origen `api`, el token como evidencia y la versión del texto legal (si no se envía, la vigente del canal). Quien llama responde por haber mostrado ese texto (cumplimiento.md §3.1).
- No hace falta tener un sitio web conectado (0.80.0): un negocio que solo atiende por WhatsApp también crea contactos y leads. Con varios sitios, `site_id` dice de cuál viene; sin él se usa el primero. Un `site_id` que no existe responde `422 no_site`. Los eventos (`POST events`) sí necesitan un sitio.

### Eventos

```json
POST /api/v1/events
{ "events": [ { "event": "custom.cotizacion_enviada", "event_id": "0193a7b2-…", "occurred_at": "2026-11-17T18:05:00-05:00",
                "identity": { "email": "ana@ejemplo.com" }, "properties": { "valor": 120000 } } ] }
→ 202 { "accepted": 1, "rejected": [] }
```

El hub arma el sobre de eventos.md §2 (`source.type = server`, `sdk = hub/api-v1`), valida sobre y propiedades contra el contrato y lo manda a la misma ingesta que el plugin. Motivos de rechazo: `event_not_allowed`, `properties`, `envelope`, `site_not_found`, `site_mismatch`, `too_large`.

### Conversaciones (0.80.0)

```json
POST /api/v1/conversations/cnv_01JD…/messages
Idempotency-Key: pedido-1234-listo
{ "text": "Tu pedido ya está listo para recoger." }
→ 201 { "data": { "id": "msg_01JD…", "direction": "out", "from": "api", "type": "text", "text": "…", "status": "queued", … } }
```

- **Mismas reglas que la bandeja.** `text` solo sale si la persona escribió en las últimas 24 horas (`can_reply` y `window_expires_at` lo dicen en la conversación); en un WhatsApp por QR y en el chat de la web no existe ese límite. Fuera de la ventana se usa `template_id` con una plantilla de `GET …/templates`. El marketing necesita el permiso de la persona, no le sale a quien pidió no recibir más mensajes y espera al horario legal. En Messenger e Instagram un sistema tiene 24 horas: los 7 días son solo para una persona del equipo.
- Si no puede salir, no se guarda ningún mensaje y la respuesta dice por qué:

| HTTP | `code` | Qué hacer |
|---|---|---|
| 422 | `window_closed` | Pasaron las 24 horas: usa una plantilla |
| 422 | `opted_out` | La persona pidió no recibir más mensajes |
| 422 | `no_consent` | Falta su permiso para mensajes de marketing |
| 422 | `channel_unavailable` | El número o la página está desconectado, o la persona no tiene ese canal |
| 422 | `template_unavailable` | La plantilla no está aprobada o es de otro número |
| 422 | `other_assistant` | Otra herramienta conectada al mismo número de WhatsApp atiende el chat y Meta no deja contestarlo (0.87.0) |
| 422 | `not_sent` | Otro motivo; `message` lo explica |
| 409 | `outside_hours` | Es de marketing y no es hora: vuelve a intentarlo después de `Retry-After` |
| 409 | `try_later` | Es de marketing y la persona ya recibió los que le tocan por ahora o está conversando con el negocio: después de `Retry-After` |

- Como cuando responde el equipo, **la IA se pausa** en ese chat; con `"keep_ai": true` sigue atendiendo. La respuesta sale en la bandeja como «Otro sistema (API)» y no cuenta en los tiempos de respuesta del equipo.
- `from` dice quién escribió: `contact`, `team`, `ai`, `api`, `automation` u `other_assistant` (otra herramienta conectada al mismo número de WhatsApp, 0.87.0). Los archivos salen como `kind`, `mime`, `name` (el nombre con que lo mandaron, si se sabe; 0.96.0) y `caption`, sin enlace para bajarlos. Si el equipo borró el archivo que mandó el cliente, el mensaje llega con `type: "erased"`, sin archivos y con lo que haya quedado escrito en `text` (0.88.0).
- Sin `contacts:pii`, los correos y teléfonos que aparezcan dentro de un texto salen tapados. Los chats marcados como personales no existen para la API (`404`).
- **En un chat de correo (0.96.0)** `text` sale como un correo, en el mismo hilo, con la dirección y la firma del negocio, y no hay límite de 24 horas. Por la API no lleva copia ni archivos. Lo que llega por ahí es `email.inbound`, sin el texto (docs/eventos.md §4.6).
- Todavía no se puede empezar un chat con alguien que nunca ha escrito ni recibido un mensaje: para eso están las campañas y las automatizaciones.

### Citas (0.80.0)

- Pide los horarios (`GET booking-services/{id}/slots?date=2027-01-15&days=7`) y agenda con uno de sus `start`. Son los mismos que ve un cliente en la página de reservas, con su anticipación mínima y su cupo por día. A la persona le llega el mismo aviso que si agendara ella y la cita aparece en la agenda del equipo.
- `409 slot_taken`: alguien tomó el horario; pide los horarios otra vez. `422 not_allowed`: la regla del servicio no lo permite para esa persona (`message` lo explica y `fields.service_id` trae el motivo).
- **Un servicio que se paga antes** (`pay_before: true`) todavía no se agenda por la API: `409 payment_required`, y no se aparta la hora ni se manda ningún cobro. Comparte la página de reservas o agéndalo desde la agenda.
- **Cuánto pagó y cuánto falta (0.82.0):** cada cita trae `total` (lo que vale), `paid` (lo que entró: el anticipo y lo que se haya pagado después, en línea o en el negocio, sin lo que se le devolvió; en una cita cancelada con penalidad es lo que se quedó el negocio, 0.85.0), `balance_due` (lo que falta) y `currency`. Si la cita no se cobró por la agenda, `paid` y `balance_due` son `null`. No los calcules restando: lo que falta puede ser 0 porque el negocio decidió no cobrarlo.
- Una cita ya pagada no se cancela por la API (`409 paid_appointment`): en la agenda se decide si se devuelve el dinero.

### Paquetes de sesiones (0.83.0)

- **Cuántas le quedan** son `sessions_left`; `sessions_total` es siempre `sessions_used` + `sessions_left` + `sessions_lost` (las que se perdieron al vencer o al devolver el paquete). Úsalas como vienen, sin restar.
- **`plus_tax`** (0.98.0) en `GET booking-services` y `GET booking-packages`: el precio se muestra con «+ IVA». `price` es el valor que se cobra.
- Sin `status`, `GET package-purchases` trae todas menos las que no se han pagado; con `status=pending`, solo esas.
- **Una cita que usó un paquete** trae `payment_status: package` y `package_purchase_id`, sin dinero. En `GET appointments/{id}`, `package` dice además `session` (la 4), `sessions_total` (de 10), `sessions_left`, `expires_at` y `returned` (la sesión ya volvió; `session` queda en `null`).
- Al agendar por la API, si la persona tiene un paquete que cubre el servicio, la cita usa una sesión, igual que en la página de reservas. Al cancelar por la API cancela el negocio: la sesión vuelve.
- `422 not_allowed` con `package_expires` o `package_used` en `fields.service_id`: la fecha pasa del vencimiento, o alguien gastó la última sesión mientras tanto.
- `counts_as_sale: false` es una compra que el negocio anotó sin sumarla a sus ventas (por ejemplo, de antes de usar la plataforma). Las notas del equipo no salen por la API.
- Vender, ajustar y devolver un paquete se hace en la agenda, no por la API.

### Enlaces de pago (0.80.0)

- Usan la cuenta de Mercado Pago o Wompi del negocio (`422 no_payment_account` si no hay). Crear un enlace no cobra nada: cobra cuando la persona lo paga. `kind` es `payment` o `deposit` (anticipo) y `hours` cuánto dura.
- Con `conversation_id` y `"send": true`, sale por ese chat con las reglas de arriba: la respuesta trae `message_id` o, si no pudo salir, `not_sent: {code, message}` (el enlace ya existe: compártelo por otro medio).
- Para saber cuándo pagó, suscribe un webhook a `payment_link.paid` (§9).

### Casos (0.94.0)

```json
POST /api/v1/cases
Idempotency-Key: ticket-4821
{ "email": "ana@ejemplo.com", "kind": "claim", "what": "El pedido llegó con una pieza rota.", "reference": "5012", "received_at": "2027-01-04T15:20:00-05:00" }
→ 201 { "data": { "id": "case_01JD…", "number": 1042, "status": "received", "due_at": "2027-01-27T04:59:59+00:00", … }, "created": true, "notified_by": null }
```

- **De qué es** (`kind`): `request` (solicitud), `complaint` (queja), `claim` (reclamo), `return` (devolución), `warranty` (garantía) o `suggestion` (sugerencia). Si el negocio no usa ese tipo, responde 422 en `kind`. El plazo sale de los ajustes del negocio, en días hábiles, y se cuenta desde `received_at` (cuándo lo dijo) o desde ahora.
- **De quién es:** un contacto (`contact_id`), un correo o un teléfono (se crea la persona o se une a la que ya está) o quien escribe en un chat (`conversation_id`). Se toma como alguien a quien ya atendiste: por ese correo o ese teléfono va a salir la respuesta, así que manda solo datos que hayas comprobado.
- **De qué habla:** `order_id` y `appointment_id` tienen que ser de esa persona. Con `reference`, el número que ella te dio, queda unido a su pedido si tiene uno así; si no, queda escrito.
- **A la persona no se le escribe** salvo con `"notify": true`. Entonces recibe el número y el enlace de su caso por donde se pueda y `notified_by` dice por dónde: `chat`, `whatsapp`, `template` (una plantilla de WhatsApp), `email` o `null` si no hubo cómo. Lo demás (responderle, darle más tiempo, cerrarlo) se hace en la app.
- **Repetir no abre otro.** Con la misma `Idempotency-Key` es siempre el mismo caso. Sin ella, si esa persona ya tiene abierto uno del último día con el mismo tipo y las mismas palabras (y el mismo pedido, si los dos lo dicen), responde 200 con ese y `created: false`, sin importar por dónde llegó.
- **Dos sistemas que se copian los casos no paran solos.** Si el tuyo abre un caso aquí cuando recibe `case.opened`, por un webhook o por el paso «Avisar a otro sistema» de una automatización, que ignore los avisos con `via: "api"`: los abrió él. Por si acaso hay un tope al día por la API, de 20 casos por persona y 1.000 por negocio (`IGR_CASES_API_PER_PERSON_DAY` y `IGR_CASES_API_PER_WORKSPACE_DAY`): al pasarlo, 429 `too_many_cases`. Los repetidos no cuentan.
- **Lo que se lee** es lo mismo que ve el cliente en la página de su caso: las notas del equipo y los cambios de responsable no salen. En `history`, `by` dice quién: `team`, `customer`, `agent` (el agente con IA) o `app` (la app u otro sistema). `on_time` y `business_days` dicen si se le contestó a tiempo y en cuántos días hábiles.
- Sin `contacts:pii`, los correos y teléfonos que haya dentro de un texto salen tapados y `url` viene en `null`: con ese enlace se ve el caso sin una cuenta, así que compártelo solo con esa persona.
- `updated_since` trae los que cambiaron de tipo, de estado, de fecha o de responsable y aquellos en los que la persona agregó algo. Lo que el equipo le escribe no cambia esa hora: para saber que se le contestó, suscribe un webhook a `case.resolved` (§9).

## 8. Productos de Imagina

En **API e integraciones → Productos de Imagina**, «Conectar» crea un token con los alcances del producto y, si se da su URL, el webhook con sus eventos:

| Producto | Alcances | Webhook |
|---|---|---|
| Imagina CRM | contactos (con datos personales), leads, pedidos | `contact.created`, `form.submitted`, `lead.*`, `appointment.*`, `quote.requested`, `order.paid` |
| Imagina Base | contactos, pedidos, segmentos | `order.*`, `customer.registered` (para las listas de Base, mejor §8.3) |
| Imagina Proposals | contactos, leads | `lead.stage_changed`, `lead.won`, `quote.requested` |
| Imagina Reports | `analytics:read` (`GET analytics/kpis`), segmentos, pedidos | — (los pasos, abajo) |
| Imagina Search | `analytics:read`, `events:write` | — |
| Imagina Turbo | `events:write` (`POST vitals`) | — |

[verificar] Nombres y URL de cada producto con su equipo.

**Ecosistema primero (0.34.0, revisión de módulos A14):** «Ecosistema Imagina» es la primera pestaña de API e integraciones y la de entrada, y Conexiones muestra arriba cuántos productos de Imagina están conectados con un enlace a esa pestaña. Cada tarjeta dice desde cuándo está conectado y su último uso, y tiene «Desconectar» (revoca los tokens del producto y borra sus webhooks, `DELETE integrations/ecosystem/{producto}`; auditoría `integration.ecosystem_disconnected`). «Conectar» abre la página del producto donde empieza la conexión si su URL https está configurada (`IGR_ECOSYSTEM_{CRM|BASE|PROPOSALS|REPORTS|SEARCH|TURBO}_CONNECT_URL`, `igr.api.ecosystem.connect_urls`).

**El camino que funciona hoy (0.80.0):** la tarjeta sale solo si el producto ya está conectado, si tiene su página para conectar o si tiene un camino propio (`way` en el resumen: `sync`, Base, §8.3; `report`, Reports; `signals`, Proposals, §8.4). CRM, Search y Turbo no se muestran hasta que tengan dónde conectarse; sus alcances y la autorización de §8.1 siguen iguales. Sincronizar con Base o recibir los avisos de Proposals cuenta como conectado, con su último paso o su error en `link`.

**Las cifras en Imagina Reports (0.80.0):** «Ver los pasos» da la dirección (`GET analytics/kpis?from={start}&to={end}&daily=1`), la clave y las métricas para pegar en una fuente «Endpoint» de Reports. Reports admite una sola fuente «Endpoint» por sitio.

### 8.1 Conectar un producto sin copiar el token

El hub es el **servidor de autorización de OAuth 2.1** de sus productos (RFC 6749, RFC 7636 y RFC 9700). Cada producto es un **cliente público** con PKCE: su `client_id` es su clave (`crm`, `base`, `proposals`, `reports`, `search`, `turbo`), no hay secreto y el desafío `S256` es obligatorio.

1. **El producto manda a la persona a** `GET https://growth.imagina.cloud/oauth/ecosystem/authorize` con:

| Parámetro | |
|---|---|
| `client_id` | La clave del producto |
| `redirect_uri` | https, sin usuario ni fragmento y **del producto** (0.67.0): una de sus URL exactas (`IGR_ECOSYSTEM_{CRM\|BASE\|PROPOSALS\|REPORTS\|SEARCH\|TURBO}_REDIRECT_URIS`, separadas por comas) o, si no tiene, en uno de sus dominios: el de su URL de «Conectar», `<producto>.<dominio>` o el dominio mismo de `IGR_ECOSYSTEM_REDIRECT_HOSTS` (por defecto `imagina.cloud,imaginalaweb.com`). Otro subdominio no sirve |
| `state` | Opcional, hasta 500 caracteres; vuelve tal cual |
| `code_challenge` | `BASE64URL(SHA256(code_verifier))`, 43 caracteres |
| `code_challenge_method` | `S256` |
| `webhook_url` | Opcional, https y en un dominio del producto (los mismos de la `redirect_uri`): el hub crea el webhook con los eventos del producto (tabla de arriba) |

   Con un `client_id` o una `redirect_uri` que no sirven, el hub **nunca** redirige a esa URL: muestra el error en su pantalla. Con lo demás mal, vuelve a la `redirect_uri` con `error=invalid_request` y el `state`.

2. **La persona aprueba** en `/conectar-producto` (con su sesión del hub y la 2FA si el negocio la exige): ve el producto, lo que podrá hacer, a qué dominio vuelve, a cuál irán los avisos del webhook y elige el negocio (solo los que administra con `manageApi`; con varios, ninguno por defecto; uno sin la API en el plan no se puede elegir). «Cancelar» vuelve con `error=access_denied`. Al aprobar (`POST /api/w/{ws}/integrations/ecosystem/{producto}/authorize`, auditoría `integration.ecosystem_authorized`) vuelve a la `redirect_uri` con `code` y `state`. El código es de **un solo uso** y vence a los 10 minutos (`igr.api.ecosystem.code_minutes`); en la base solo queda su hash y lo demás cifrado (`ecosystem_auth_codes`).

3. **El producto canjea el código** desde su servidor:

```http
POST /oauth/ecosystem/token
Content-Type: application/x-www-form-urlencoded

grant_type=authorization_code&client_id=crm&code=…&redirect_uri=https%3A%2F%2Fcrm.imagina.cloud%2Fgrowth%2Fcallback&code_verifier=…
```

```json
{
  "access_token": "igr_…",
  "token_type": "Bearer",
  "scope": "contacts:read contacts:write contacts:pii leads:read leads:write orders:read",
  "workspace": { "id": "ws_…", "name": "Café del Eje" },
  "api_base": "https://growth.imagina.cloud/api/v1",
  "webhook": { "id": "whk_…", "url": "https://crm.imagina.cloud/hooks/growth", "events": ["…"], "secret": "whsec_…" },
  "webhook_error": null
}
```

   El token es el de siempre (`api_clients` con `preset`, los alcances del producto), del espacio de trabajo y no de la persona; queda en la auditoría `integration.ecosystem_connected` con `via = authorization`. Si el webhook no se pudo crear (p. ej. el tope de webhooks), el token se entrega igual con el motivo en `webhook_error`. Las respuestas llevan `Cache-Control: no-store`. Errores (RFC 6749 §5.2, `{error, error_description}`): `unsupported_grant_type`, `invalid_client` (401), `invalid_request` e `invalid_grant` (el código no existe, venció, ya se usó, es de otro producto o de otra `redirect_uri`, el verificador no corresponde, quien aprobó ya no administra la API de ese negocio, el negocio está cerrado o su plan ya no incluye la API, o se llegó al tope de tokens). Un código se borra al primer intento de canje, aunque falle.

**Qué debe hacer cada producto:** guardar `code_verifier` y `state` en su sesión antes de redirigir, comparar el `state` a la vuelta, canjear desde el servidor (nunca desde el navegador) y guardar el token y el secreto del webhook cifrados. [verificar] Que cada producto (CRM, Base, Proposals, Reports, Search, Turbo) tenga su botón «Conectar con Imagina Growth» y su URL de vuelta en un dominio permitido.

### 8.2 Imagina Whats sin copiar la clave

Para Imagina Whats el hub es el **cliente**: en Conexiones → WhatsApp → Imagina Whats, «Conectar con Imagina Whats» lleva a autorizar allá y vuelve con la clave, sin pegarla. El hub ya está listo y probado con un doble (`tests/Feature/Messaging/ImaginaWhatsAuthorizationTest.php`); se enciende con `IGR_IMAGINA_WHATS_CLIENT_ID` (sin él, solo se ofrece pegar la clave, que sigue funcionando igual). **Imagina Whats todavía no ofrece este flujo.** Lo que debe ofrecer:

- **`GET {IGR_IMAGINA_WHATS_URL}/oauth/authorize`** (`igr-messaging.imagina_whats.oauth.authorize_path`): con `response_type=code`, `client_id`, `redirect_uri` = `https://growth.imagina.cloud/oauth/imagina-whats/callback` (registrada para ese cliente; comparación exacta), `scope` = los permisos de la clave separados por espacios (`account.view wa.send wa.read wa.accounts.view webhooks.view webhooks.manage`), `state`, `code_challenge` y `code_challenge_method=S256`. La persona inicia sesión en Imagina Whats, ve los permisos y aprueba; vuelve a la `redirect_uri` con `code` y `state`, o con `error` (`access_denied` si cancela) y `state`.
- **`POST {IGR_IMAGINA_WHATS_URL}/oauth/token`** (`token_path`): formulario con `grant_type=authorization_code`, `code`, `redirect_uri`, `client_id` y `code_verifier`. Cliente **público** (sin secreto), PKCE S256 obligatorio, código de un solo uso y corto (10 minutos o menos). Responde `200 {"access_token": "<clave de API con esos permisos>", "token_type": "Bearer"}`: el `access_token` **es una clave de API** de la cuenta, la misma que hoy se crea a mano (10 a 300 caracteres), así el resto de la integración no cambia. Errores con `{error, error_description}` y código 4xx.

El hub canjea el código en el servidor y guarda la clave cifrada en su caché 15 minutos (`grant_minutes`), amarrada a la persona y al negocio; nunca va al navegador ni a la URL. De vuelta en Conexiones, el diálogo se abre solo, revisa la cuenta (`authorized: true` en `check` y `connect` en lugar de `api_key`) y la persona elige el número y acepta el riesgo como siempre. La auditoría `channel.imagina_whats_risk_accepted` dice `via` (`key` o `authorization`).

### 8.3 Imagina Base: clientes, oportunidades y pedidos en sus listas (0.64.0)

Aquí el hub es el **cliente** de la API REST de Imagina Base (`https://base.imagina.cloud/api/v1`, o la instalación que diga el negocio, solo https): el negocio pega una llave `ib_pat_…` de **Base → Ajustes → API** con permiso «Leer y escribir» y el hub llena las listas que elija (`docs/modulos.md` M19, `hub/CLAUDE.md` §21). La llave actúa como la persona que la creó: su rol (Base → Ajustes → Roles) necesita «Usar la API» y, para que el hub cree la lista y sus campos, «Gestionar listas» y «Gestionar campos»; el plan de Base tiene que traer la API (si no, `401`). La llave va solo en `Authorization: Bearer`, cifrada en reposo, nunca en la URL ni en el log.

Fuente: la guía de integraciones de Imagina Base (la skill `imagina-base-integraciones`, 0.65.1).

| Para qué | Llamada a Base |
|---|---|
| Probar la llave (empresa, persona, permiso) | `GET /whoami` |
| Elegir la lista y sus campos | `GET /lists`, `GET /lists/{id}/fields` |
| Crear la lista, un campo o una opción | `POST /lists`, `POST /lists/{id}/fields`, `POST /lists/{id}/fields/{campo}/options` |
| No duplicar: buscar por un dato que no se repite | `GET /lists/{id}/records?filter_tree=…` con el campo y hasta 100 valores |
| Crear y actualizar por lotes (hasta 500) | `POST /lists/{id}/records/batch`, `PATCH /lists/{id}/records/batch` |
| El aviso de vuelta | `POST /webhooks`, `PATCH /webhooks/{id}`, `DELETE /webhooks/{id}` |

- **Ritmo:** Base deja 300 peticiones por minuto por llave y 1.200 por empresa; el hub usa hasta `IGR_IMAGINA_BASE_PER_MINUTE` (240) por conexión. Un `429` pausa esa sincronización el tiempo de `Retry-After`.
- **Respuestas:** una colección viene como `{data: [...], meta: {next_cursor}}`; un recurso suelto (una lista, un campo, un registro, un webhook) viene **sin envolver**. `POST …/fields/{campo}/options` devuelve el campo completo. Un registro es `{id, list_id, data, relations, parent_id, …}`.
- **Valores:** en `data` con la clave `f{id del campo}`. Las relaciones («Cliente») se escriben en `data` con los IDs de los registros de la lista de clientes (reemplazan el conjunto) y se **leen** de `relations` (`{f{id}: [ids]}`), nunca de `data`; una selección, con el `value` de su opción (el hub crea la opción si falta).
- **Errores:** `{code, message, data: {status, errors: {slug: mensaje}}}`. El hub decide por `code`: `unauthorized`/`api_token_invalid` (llave vencida, borrada o plan sin API: la conexión queda en `error`), `api_read_only`, `forbidden` (al rol le falta un permiso, p. ej. «Gestionar listas»), `forbidden_create`, `plan_limit_reached` (el lote entero; pausa 30 min), `managed_field_locked`, `api_route_not_allowed`, `api_token_tenant_mismatch`, `validation_failed` y `api_rate_limited`. Un alta que choca con un campo que no admite repetidos («… no admite valores repetidos», `400`) quiere decir que el registro ya está: el hub lo busca por ese dato, lo enlaza y lo llena en la misma vuelta. Los mensajes se guardan sin datos personales (`Pii::scrub`).
- **El aviso:** el hub crea **un** webhook por conexión con `record.created`, `record.updated` y `record.deleted` de las listas que traen algo de vuelta, hacia `POST https://growth.imagina.cloud/webhooks/imagina-base/{ibc_…}`. Base devuelve el secreto una sola vez al crearlo. Cada aviso trae `X-Webhook-Signature: t=<segundos>,v1=<HMAC-SHA256 hex de "t.cuerpo" con el secreto whsec_… completo>` (5 minutos de tolerancia; `BaseSignature`, probada con el vector oficial de Base) y `X-Webhook-Id`; el hub responde `200` rápido (lo demás va a la cola), `401` con otra firma y `410` si la conexión ya no existe (Base borra la suscripción). Un aviso repetido (el mismo `X-Webhook-Id` o el mismo `id` del cuerpo) no se aplica dos veces.
- **Cuerpo que lee el hub:** `event`, `id`, `tenant.id`, `list.id`, `record.id`, `record.data`, `record.relations` y, solo en `record.updated`, `changes [{field, before, after}]`. Base arma el registro **al entregar** el aviso (el estado de ese momento), así un aviso atrasado no pisa uno más nuevo. Sin `changes`, el hub compara cada campo de ida y vuelta con lo último que mandó; un `changes: []` no hace nada. La prueba de Base (`"event": "ping"`, «Enviar una prueba») responde `200` sin aplicar nada.
- **Búsqueda por campo:** `filter_tree` con una condición `in` sobre el campo (hasta 100 valores); una relación no se filtra por aquí.

[verificar] La prueba con una Imagina Base real (conectar, crear la lista y sus campos, el aviso de vuelta).

### 8.4 Avisos de Imagina Proposals (0.80.0)

En la tarjeta de Imagina Proposals, «Recibir sus avisos» da una dirección (`POST /webhooks/imagina-proposals/{prc_…}`) para crear un webhook en Proposals, y ahí se pega la clave que Proposals muestra una sola vez (cifrada, nunca vuelve a salir).

- **Firma:** `X-Imp-Signature: sha256=` + HMAC-SHA256 del cuerpo crudo. Una firma mala, o una conexión sin clave, responde 401; una que ya no existe, 410. Cada aviso cuenta una vez por `event_id`.
- **Qué hace:** con `proposal.viewed`, `proposal.accepted` o `proposal.signed`, y `proposal.payment.paid`, busca a la persona por `data.contact.email` y lo anota en su lead abierto (o en el que se cerró en los últimos 90 días): el número, el total y su moneda. No guarda el correo, el asunto ni el enlace. Sin persona o sin lead no crea nada.
- **La etapa:** el negocio elige a cuál pasa con cada aviso; sin elegir, solo se anota. Solo avanza, solo en el embudo principal y nunca un lead cerrado. Al ganarlo usa el total de la propuesta si está en la moneda del negocio.
- **En el panel:** `GET|POST|PUT|DELETE integrations/imagina-proposals` (permiso `manageApi`).

## 9. Webhooks salientes

### 9.1 Suscripción

En **API e integraciones → Webhooks** (o por la API, §10): URL **HTTPS pública**, eventos exactos (`order.paid`), por grupo (`lead.*`) o todos (`*`), y si incluye datos personales. El secreto `whsec_…` se muestra una sola vez; se puede rotar.

Eventos: los de eventos.md §4 que llegan a la ingesta o genera el hub (pedidos, carritos, contactos, leads, citas, cotizaciones, mensajes, reseñas, fidelización, suscripciones, `custom.*`), más los que solo existen aquí:

| Evento | Cuándo | `data` |
|---|---|---|
| `contact.created` | Contacto nuevo, una vez por contacto | — |
| `chat.message_received` (0.80.0) | Llegó un mensaje a la bandeja, por cualquier canal | `message_id`, `conversation_id`, `channel`, `type`, `opted_out`; `text` solo con datos personales |
| `chat.opened`, `chat.closed` (0.80.0) | Se abrió (o reabrió) o se cerró un chat | `conversation_id`, `channel`, `by`; al cerrar, `resolution_seconds` y cómo terminó (0.88.0): `outcome`, que no cambia aunque el negocio le cambie el nombre, y `outcome_name`; vacíos si no se dijo |
| `chat.assigned` (0.80.0) | El chat quedó a cargo de alguien, o de nadie | `conversation_id`, `channel`, `by`, `assigned_to` |
| `chat.handoff` (0.80.0) | La IA lo pasó a una persona | `conversation_id`, `channel`, `by`, `reason` |
| `appointment.*` (0.82.0) | Los eventos de citas (eventos.md §4), si la cita se cobró por la agenda | suman `total`, `paid_amount`, `balance_due` y `currency` como están al mandar el aviso (`paid`, en `appointment.booked`, sigue diciendo solo si pagó al reservar) |
| `package.purchased` (0.83.0) | Alguien compró un paquete de sesiones, o el equipo lo registró. No sale si se registró sin contar como venta o con una fecha de hace más de dos días | `purchase_id`, `package_id`, `package_name`, `sessions`, `amount`, `currency`, `source`, `manual`, `expires_at` |
| `package.used` (0.83.0) | Se gastó una sesión en una cita | `purchase_id`, `package_id`, `package_name`, `appointment_id`, `sessions_left` |
| `package.expiring` (0.83.0) | Al paquete le faltan 30, 15, 7, 3 o 1 días y todavía tiene sesiones | los tres de arriba, `days_left`, `sessions_left`, `expires_at` |
| `package.finished`, `package.expired` (0.83.0) | Ya usó todas, una vez por compra; o venció con sesiones sin usar | los tres de arriba y `sessions`, o `sessions_lost` |
| `case.opened` (0.91.0) | Se abrió un caso: una solicitud, una queja, un reclamo, una devolución, una garantía o una sugerencia | `case_id` (`case_…`), `number`, `kind`, `via` (`chat`, `form`, `agent`, `team` o `api`), `order_id` (el número interno del pedido en la tienda), `appointment_id`, `due_at` |
| `case.updated` (0.91.0) | Cambió algo que el cliente también ve: de qué es, en qué va, un paso, la fecha, o agregó información. Una nota del equipo o un cambio de responsable no salen | `case_id`, `number`, `kind`, `change`, `status`, `due_at`, `rating` (solo al calificar) |
| `case.resolved` (0.91.0) | Se le contestó, una vez por respuesta: si se vuelve a abrir y se contesta otra vez, sale otra | `case_id`, `number`, `kind`, `on_time`, `business_days`, `reopened` |
| `quote.sent` (0.92.0: `source: document`) | Le mandaron una cotización con renglones, una vez por cotización | `source`, `quote_id` (`sqt_…`), `lead_id`, `service` (su título), `value`, `currency` |
| `quote.viewed`, `quote.accepted`, `quote.declined` (0.92.0) | La abrió (uno al día como mucho), la aceptó o dijo que no (una vez por versión) | `quote_id`, `lead_id`, `number`, `version`, `value`, `currency`; `first`; `deposit` y `by` (`contact`, `staff` o `payment`); `reason` y `by` |
| `payment_link.paid`, `payment_link.expired`, `payment_link.refunded` (0.80.0) | Pagaron un enlace, venció sin pagar (hasta una hora y 10 minutos después), o se devolvió ese pago completo (si se devolvió una parte, el enlace sigue `paid` y `GET payment-links` lo dice en `refunded_amount`, 0.84.0) | `payment_link_id`, `kind`, `amount`, `paid_amount`, `currency`, `provider`, `payment_method`, `paid_at`, `conversation_id`, `lead_id`, `appointment_id`, `quote_id` (0.92.0); `concept` solo con datos personales. Lo que faltaba de una cita llega con `kind: balance`, y lo que se pagó en el negocio, con `provider: manual` (0.82.0). Una transferencia que avisó el banco y alguien confirmó, con `provider: bank` (0.96.0) |
| `webhook.ping` | Prueba | — |

`by` es `team`, `ai`, `contact`, `api` o `system`. Los chats marcados como personales no salen por ningún webhook de chat. El dinero de un paquete también llega en `payment_link.paid`: si recibes los dos, súmalo una sola vez. Una cotización aceptada (`quote.accepted`) todavía no es dinero: lo que pagaron llega en `payment_link.paid`. Los de los casos nunca llevan lo que contó la persona, lo que se le contestó ni una nota del equipo, tampoco con datos personales (con ellos llegan su correo, su teléfono y su nombre): para leerlos, `GET cases/{case_…}` (0.94.0, §7).

### 9.2 Cuerpo

```json
{
  "id": "0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b7a",
  "event": "order.paid",
  "occurred_at": "2026-11-17T18:05:00-05:00",
  "workspace_id": "ws_01JD…",
  "site_id": "st_01JD…",
  "contact_id": "ct_01JD…",
  "data": { "order": { "order_id": "1234", "totals": { "total": "282000.00" }, "billing": { "city": "Manizales" } } }
}
```

Sin «incluir datos personales», `data` va sin correos, teléfonos, nombres ni direcciones y no hay bloque `contact`. Con la opción: `data` completo y `"contact": { "email", "phone", "first_name", "last_name" }`, y en `chat.message_received`, `whatsapp.inbound`, `social.inbound` y `message.sent`, el texto del mensaje en `data.text` (0.80.0; hasta 4.096 caracteres, o lo que dijo la nota de voz). El texto se toma al enviar y no queda en el registro: si la persona borró el mensaje, un reenvío ya no lo lleva. `id` es el `event_id`: úsalo para no procesar dos veces.

### 9.3 Cabeceras y firma

| Cabecera | Valor |
|---|---|
| `X-IGR-Signature` | `t=<unix>,v1=<hex>` con `v1 = HMAC-SHA256(secreto, "<t>.<cuerpo>")` (mismo esquema que el connector, api-connector.md) |
| `X-IGR-Signature-Previous` | Solo durante las 24 horas siguientes a cambiar la clave (0.81.0): el mismo formato, firmado con la clave **anterior** |
| `X-IGR-Event` | `order.paid` |
| `X-IGR-Delivery` | `whd_123` (cada intento tiene el suyo) |
| `X-IGR-Attempt` | `1`, `2`… |

Verifica la firma sobre los bytes recibidos, con comparación de tiempo constante, y rechaza `t` con más de 5 minutos de diferencia.

```php
[$t, $v1] = /* separar "t=…,v1=…" */;
$ok = abs(time() - $t) <= 300 && hash_equals(hash_hmac('sha256', $t.'.'.$body, $secret), $v1);
```

**Cambiar la clave sin cortes (0.81.0).** Al cambiarla en el panel, la anterior sirve 24 horas más. En ese tiempo cada aviso trae las dos firmas: `X-IGR-Signature` con la nueva y `X-IGR-Signature-Previous` con la anterior. Tienes dos caminos:

- **No cambias nada en tu código.** Si tu sistema todavía tiene la clave anterior y rechaza el aviso (un código de `400` a `500`, menos `429`), se lo mandamos otra vez enseguida, con el mismo `id` y con `X-IGR-Signature` hecha con la clave anterior. Pega la nueva antes de que pasen las 24 horas.
- **Aceptas cualquiera de las dos cabeceras** con la clave que tengas, y así te ahorras el segundo envío:

```php
$ok = false;
foreach (['HTTP_X_IGR_SIGNATURE', 'HTTP_X_IGR_SIGNATURE_PREVIOUS'] as $cabecera) {
    [$t, $v1] = /* separar "t=…,v1=…" de $_SERVER[$cabecera] */;
    $ok = $ok || (abs(time() - $t) <= 300 && hash_equals(hash_hmac('sha256', $t.'.'.$body, $secret), $v1));
}
```

Solo se guarda una clave anterior: si la cambias dos veces en el mismo día, sirven las dos últimas.

### 9.4 Entrega, reintentos y cortes

- Éxito: respuesta 2xx en menos de 10 s. No se siguen redirecciones.
- Si falla: reintentos a **1 min, 5 min, 30 min, 2 h y 12 h** (6 intentos en total).
- **Un corte no apaga nada ni pierde avisos (0.80.0).** Tras **15 fallos seguidos** los avisos se **guardan** en vez de enviarse, y se prueba cada tanto con el más antiguo (a los 5 minutos, luego a los 15 y después cada hora). Cuando el sistema responde, lo guardado sale solo, de a 200 por minuto.
- A la **hora** de estar así los dueños reciben un correo. Solo después de **3 días** sin una sola respuesta buena se **pausa**, con otro correo; se reactiva desde el panel.
- El registro de entregas (30 días) muestra cada intento con su código y duración; se puede **reenviar** cualquier entrega (mismo cuerpo, mismo `id`), **reenviar todos los que fallaron** desde una hora (hasta 5.000 por vez; los que ya llegaron no se repiten) y **probar** con `webhook.ping`.
- Al volver de un corte los avisos pueden llegar en desorden: usa `occurred_at` para saber cuál es el más nuevo e `id` para no procesar dos veces.

## 10. Zapier, Make y n8n

- **Zapier y Make (REST hooks):** con un token con `webhooks:manage`, al activar el disparador hacen `POST /api/v1/webhooks` con `{ "url": "<su URL>", "events": ["lead.created"] }` (guardan el `secret` y el `id`) y al apagarlo `DELETE /api/v1/webhooks/{id}`. Para recibir datos personales, `"include_pii": true` y el token con `contacts:pii`.
- **n8n:** nodo *Webhook* como URL de una suscripción creada en el panel; verifica la firma en un nodo *Code* con el secreto. Para acciones, nodo *HTTP Request* con `Authorization: Bearer igr_…`.
- Acciones típicas: crear o actualizar contacto (`POST contacts`), crear lead (`POST leads`), mover etapa (`PATCH leads/{id}`), enviar evento (`POST events`), responder un chat (`POST conversations/{id}/messages`), agendar (`POST appointments`) y crear un enlace de pago (`POST payment-links`).
- Un caso completo: `chat.message_received` avisa del mensaje, tu sistema lee el chat con `GET conversations/{id}/messages` y responde con `POST conversations/{id}/messages`, con el `id` del aviso como `Idempotency-Key`.

## 11. Servidor MCP

- **URL:** `https://growth.imagina.cloud/api/mcp` (transporte HTTP «streamable»).
- **Dónde se conecta (0.90.0):** en **Agente con IA → Claude y ChatGPT**, a donde llega cualquier persona del equipo que atienda chats, y en **API e integraciones → Claude y ChatGPT** (antes «Claude y otras IA»), quien administra. Las dos pantallas usan la misma tarjeta, con la dirección, los pasos de cada asistente y qué pedirle. Para presentarlo en sus directorios, `docs/guia-directorios.md`.
- **Token:** créalo en **API e integraciones → Claude y ChatGPT → Claude Code u otro programa** (tipo MCP). Necesita además los alcances de las herramientas que usará: `analytics:read` (`get_kpis`, `run_metric_query`, `get_ad_visits`, `list_insights`), `agent:read` (`get_agent_knowledge`), `agent:write` (`update_agent_knowledge`), `segments:read` (`list_segments`), `contacts:read` (+ `contacts:pii` para ver datos completos en `get_contact_summary` y en los leads), `campaigns:write` (`draft_campaign`, `draft_segment`), `leads:read` (`list_leads`, `get_lead`, `list_tasks`) y `leads:write` (`create_lead`, `update_lead`, `add_lead_note`, `create_task`, `complete_task`). `get_setup_status` (cómo está configurado el negocio: web, canales y su tipo, anuncios, agenda, estrategias, lo que falta y señales de operación; `Workspaces\Queries\SetupStatus`) y `list_delivery_issues` (mensajes salientes fallidos, rebotados, negados o aplazados de los últimos 1 a 30 días, agrupados por canal, origen y motivo, sin destinatarios y con el detalle del proveedor sin correos ni teléfonos) no piden alcance extra: sirven para revisar la configuración de un cliente desde Claude, y no se le abren a quien solo atiende chats. La configuración dice qué funciones tiene el negocio, sin nombrar su plan. El plan debe incluir `mcp`.
- **Los leads y las tareas (0.90.0).** Hacen lo mismo que el panel, con las mismas reglas (`app/Domain/Services/Leads/Actions`: `AddLead`, `EditLead`, `MoveLead`, `AddLeadNote`, `SaveLeadTask`): dejan historia con el nombre de la persona, disparan las automatizaciones y las conversiones, y se deshacen igual.

    | Herramienta | Qué recibe | Qué hace |
    |---|---|---|
    | `list_leads` | `status` (`open` si no se dice, `won`, `lost`, `all`), `stage`, `funnel`, `owner` (`me`, `none`, `usr_…` o el nombre), `search`, `temperature`, `created_since`/`created_until` (AAAA-MM-DD, `today`, `yesterday`), `sort` (`recent`, `activity`, `value`, `score`), `limit` (20; hasta 50), `page` | Los leads con su etapa, su valor, quién los atiende y la tarea que sigue, y los embudos con sus etapas. Sin `funnel`, los de todos los embudos |
    | `get_lead` | `lead_id` | Un lead con sus tareas, sus notas y su historia |
    | `create_lead` | `contact_id`, o `name` con `phone` o `email`; `service`, `value`, `stage`, `funnel`, `owner`, `note` | Crea el lead. Si esa persona ya tiene uno abierto, no crea otro: lo devuelve con `already_open` |
    | `update_lead` | `lead_id` y `stage`, `funnel`, `value`, `service`, `owner`, `next_step`, `next_step_at`, `lost_reason`, `leave_won` o `undo` | Todo o nada. Al ganarlo sin valor o perderlo sin motivo, lo hace y devuelve en `ask` lo que falta preguntar. `undo` devuelve la etapa durante 10 minutos, a quien la movió |
    | `add_lead_note` | `lead_id`, `text` | Deja una nota en la historia |
    | `list_tasks` | `status`, `due` (`overdue`, `today`, `week`, `all`), `kind` (`task`, `call`), `owner`, `lead_id`, `limit`, `page` | Las tareas y las llamadas |
    | `create_task` | `lead_id`, `title`, `due_at` (AAAA-MM-DD, a las 9 a. m. del negocio, o con hora), `kind`, `note`, `owner` | Crea la tarea. Una fecha que ya pasó se rechaza |
    | `complete_task` | `task_id`, `done` | La completa o la vuelve a abrir |

    **De quién son.** Con la cuenta de una persona, se ve y se cambia lo mismo que en el panel: quien no ve a todos los contactos (`viewAllContacts`) solo tiene los leads que atiende, y uno ajeno, sin dueño o de otro negocio responde «No encontramos ese lead». Con un token `igr_…`, que no es de nadie, se ven todos, como en la API. Los nombres salen como en el panel; los correos y los teléfonos, tapados sin `contacts:pii`, también dentro de las notas y las respuestas de un formulario.
- **Qué queda en borrador:** `draft_campaign` crea una campaña en borrador (se revisa y envía en Campañas; desde la 0.81.0, con `text` y, en un correo, `subject`, deja también el mensaje escrito y dice en `message_problems` qué corregir); `draft_segment` valida la definición y deja una propuesta que alguien con permiso de marketing aprueba en **API e integraciones → Claude y ChatGPT → Claude Code u otro programa**. Ambas devuelven el enlace de aprobación. Si en el negocio toda campaña necesita aprobación (0.94.0), `draft_campaign` lo dice en `needs_approval` y en su nota: se pide desde la revisión de la campaña, en el panel; por aquí no se pide ni se da.
- **Listas por páginas (0.81.0):** `list_segments`, `list_insights` y `list_delivery_issues` aceptan `page` y devuelven `total`, `page` y `next_page` (null cuando no hay más).
- **Las citas por anuncio (0.94.0):** `get_ad_visits` (alcance `analytics:read`; `from` y `to`, los últimos 30 días si no se dicen, hasta un año) devuelve lo de «Del anuncio a la venta» en un negocio con agenda: las citas que se agendaron, cuántas personas llegaron, cuáles faltan por su fecha o por marcar, y las campañas que más personas trajeron con lo que costó cada una (`docs/inteligencia.md` §1.9). Sin agenda responde `bookings: false`; un costo en `null` quiere decir que falta el gasto de esos días o que son menos de tres. No trae nombres ni datos de personas.
- **El agente de ventas desde Claude (0.70.0):** `get_agent_knowledge` (alcance `agent:read`) lee lo que sabe el agente: la ficha del negocio, las instrucciones por secciones, los procedimientos, las preguntas frecuentes, los textos y las reglas, cada parte con su `ref` y su `version`. `update_agent_knowledge` (alcance `agent:write`) cambia o agrega hasta 20 partes de una vez con la `version` que leyó: si alguna cambió desde entonces, no se aplica nada y pide volver a leer. Si la persona de la conexión administra la bandeja (dueño o administrador), el cambio se aplica al instante; si no (otro rol, un token sin persona o `review: true`), queda en **Bandeja → Agente → Por revisar** para que alguien lo apruebe, con aviso al equipo. Las instrucciones del servidor le piden al asistente mostrar el antes y el después y confirmar antes de cambiar (desde la 0.90.0 van ahí y no en la descripción de cada herramienta, porque el directorio de Claude no acepta descripciones con órdenes). Con OAuth, quien atiende la bandeja recibe estos alcances; **una conexión hecha antes de la 0.70.0 debe volver a conectarse** para tenerlos. Así el negocio ajusta su agente con el modelo y el plan de Claude que prefiera, sin gastar la IA de la plataforma.
- **Cada herramienta lleva su título y tres marcas explícitas (0.90.0):** `readOnlyHint`, `destructiveHint` (en las ocho que cambian algo) y `openWorldHint` (en `create_lead` y `update_lead`, porque una etapa puede arrancar una automatización o avisarle a una red de anuncios). Las 20 caben en una sola página de `tools/list`. Una herramienta nueva sin eso no pasa las pruebas (`McpLeadsTest`).
- **Con OAuth, sin copiar tokens (0.34.0, A14; ChatGPT desde la 0.90.0):** la persona pega la URL del servidor en Claude (**Customize → Connectors → Add custom connector**) o en ChatGPT. El asistente se registra solo, la persona entra a Imagina Growth, elige el negocio en `/conectar-mcp` y aprueba; vuelve con su token. Así funciona:
    - **Servidor de autorización:** Laravel Passport (OAuth 2.1, código de autorización con PKCE `S256` obligatorio, clientes públicos) y las rutas de `laravel/mcp`: metadatos del recurso (RFC 9728) en `/.well-known/oauth-protected-resource/api/mcp`, del servidor (RFC 8414) en `/.well-known/oauth-authorization-server`, registro dinámico de clientes (RFC 7591) en `POST /oauth/register` (desde la 0.67.0, 10 por minuto y 200 por día por red; los que no se usan en 7 días se borran con `igr:mcp:prune-clients`), `GET /oauth/authorize` y `POST /oauth/token`. El 401 de `/api/mcp` lleva `WWW-Authenticate: Bearer resource_metadata="…"` para que el cliente sepa por dónde empezar. Un solo alcance, `mcp:use`.
    - **A dónde puede volver un cliente:** solo a Claude (`https://claude.ai`, `https://claude.com`), a ChatGPT (`https://chatgpt.com` y, para presentarlo en su directorio, `https://platform.openai.com`; 0.90.0) y a clientes locales (`http://localhost`, `http://127.0.0.1`, para Claude Code y Claude Desktop). Se cambia con `IGR_MCP_REDIRECT_DOMAINS`.
    - **El dominio, para el directorio de ChatGPT (0.90.0):** el texto que da OpenAI se pega en Plataforma → Ajustes → Páginas legales (`IGR_MCP_OPENAI_CHALLENGE` de respaldo) y sale en `/.well-known/openai-apps-challenge`; vacío, esa dirección no existe.
    - **Atado a una persona y a un negocio:** al aprobar queda un cliente `mcp` en **API e integraciones → Tokens** que dice «OAuth · nombre de la persona», con una sola conexión por persona y cliente (aprobar otro negocio desconecta el anterior y sus tokens). El asistente puede lo que el rol de la persona permite en ese negocio, calculado al aprobar y otra vez en cada llamada (`McpOAuthScopes`): `analytics:read` con acceso a los tableros, `segments:read` y `contacts:read` con acceso a todos los contactos, `contacts:pii` solo quien puede exportar, `campaigns:write` (borradores) quien maneja el marketing, `agent:*` quien atiende la bandeja y `leads:*` quien lleva leads. Desde la 0.90.0 lo conecta cualquiera al que le quede algo de esa lista: quien solo atiende chats, con sus leads, sus tareas y el agente, sin las cifras ni la configuración del negocio. Si a la persona la sacan del equipo, el token deja de servir; si le cambian el rol, Claude se ajusta.
    - **Tokens:** de una hora, con renovación de 30 días; Claude los renueva solo. Con una conexión activa que ya tiene todo lo que permite el rol, volver a autorizar no pide aprobar otra vez. **Un permiso nuevo no se agrega solo (0.90.0):** la conexión hecha antes sigue igual, la herramienta contesta qué permiso le falta y, al desconectarla y volver a conectarla, la pantalla sale con el negocio elegido y lo nuevo marcado «Nuevo». Quien lo tenía conectado antes de la 0.90.0 hace eso una vez para tener los leads y las tareas. Revocar la conexión en Tokens revoca al instante el token, la renovación y los códigos.
    - **Solo el MCP:** el token OAuth no sirve en la API pública (`/api/v1`), que sigue con los tokens `igr_…`.
    - **Llaves:** el hub firma los tokens con un par RSA en `storage/oauth-*.key` (compartido entre versiones), que crea `php artisan igr:mcp:keys` solo si faltan; el actualizador lo corre en cada versión. También pueden venir en `PASSPORT_PRIVATE_KEY` y `PASSPORT_PUBLIC_KEY`.
- **Con el token del espacio de trabajo:** los clientes que dejan poner el token en la cabecera `Authorization: Bearer igr_…` (Claude Code, abajo, y Claude Desktop desde su archivo de configuración) siguen funcionando igual.
- **Claude Code:**

```bash
claude mcp add --transport http imagina-growth https://growth.imagina.cloud/api/mcp --header "Authorization: Bearer igr_…"
```

- Las cifras salen de la capa semántica (las mismas definiciones del tablero). El servidor le pide al agente no inventarlas.
