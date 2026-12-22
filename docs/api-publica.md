# API pública, webhooks y servidor MCP (M19)

> Guía para quien integra otro sistema con Imagina Growth: Zapier, Make, n8n, un CRM, un ERP, los productos de Imagina o un agente de IA. La referencia de cada endpoint (parámetros y respuestas) la genera Scramble en `https://growth.imagina.cloud/api/docs` (solo la ven el dueño y los administradores del espacio de trabajo).

---

## 1. Autenticación

- Cada token pertenece a **un espacio de trabajo** y se crea en **API e integraciones → Tokens** (dueño o administrador, permiso `manageApi`).
- Se envía en cada petición: `Authorization: Bearer igr_…`.
- El token completo se muestra **una sola vez**. El hub guarda solo su hash y los primeros caracteres (`igr_12|abCD…`) para reconocerlo en la lista.
- Revocar un token lo apaga al instante (`401 token_revoked`).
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
| `leads:read` | Ver leads |
| `leads:write` | Crear leads y cambiar su etapa |
| `webhooks:manage` | Suscribir y borrar webhooks (REST hooks de Zapier, Make y n8n) |
| `analytics:read` | Consultar métricas e indicadores |
| `agent:read` | Leer lo que sabe el agente de ventas (solo MCP, 0.70.0) |
| `agent:write` | Cambiar lo que sabe el agente de ventas; sin permiso para la bandeja queda por revisar (solo MCP, 0.70.0) |
| `mcp` | Usar el servidor MCP (se agrega solo a los tokens de tipo MCP) |

Sin el alcance, la respuesta es `403 missing_scope`.

## 3. Plan y límites

- El plan debe incluir el módulo `api` (y `mcp` para el servidor MCP). Si no, `402 plan_required`.
- Límite por token y minuto: `api_requests_per_minute` del plan, **120** por defecto. Cada respuesta trae `X-RateLimit-Limit` y `X-RateLimit-Remaining`; al pasarlo, `429 rate_limited` con `Retry-After`.
- Cada petición autenticada suma al uso mensual `api_requests` del espacio de trabajo (M21).
- Antes de revisar el token (0.67.0): cada red tiene un tope de **120** respuestas `401` por minuto en `/v1` y `/api/mcp`; al pasarlo, `429 rate_limited` con `Retry-After`. Un token que funcionó en las últimas 24 horas no pasa por ese tope, así que un cliente que comparte la IP con otros no se frena por los errores de ellos.

## 4. Formato

- JSON en UTF-8, fechas ISO 8601, montos como texto decimal (`"282000.00"`) en la moneda del negocio salvo que el campo diga otra.
- IDs con prefijo: `ws_`, `st_`, `ct_`, `ord_`, `sg_`, `cmp_`, `ld_`, `whk_`.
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
| 401 | `unauthenticated`, `token_revoked` |
| 402 | `plan_required` |
| 403 | `missing_scope`, `forbidden` |
| 404 | `not_found` |
| 409 | `idempotency_conflict`, `idempotency_in_progress`, `leads_disabled` |
| 422 | `validation_failed`, `no_site`, `invalid_query`, `events_rejected` |
| 429 | `rate_limited` |
| 501 | `vitals_not_enabled` |

## 6. Idempotencia

Las escrituras (`POST contacts`, `events`, `campaigns`, `leads`, `webhooks`, `PATCH leads/{id}`) aceptan `Idempotency-Key: <tu-clave>` (hasta 255 caracteres). Durante 24 h:

- la misma clave con el mismo cuerpo devuelve la respuesta guardada con `Idempotent-Replayed: true`;
- la misma clave con otro cuerpo responde `409 idempotency_conflict`.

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
| `GET orders` · `GET orders/{ord_…}` | `orders:read` | Pedidos; filtros `contact_id`, `status`, `paid`, `created_since`, `updated_since`; el detalle trae las líneas |
| `GET segments` · `GET segments/{sg_…}` | `segments:read` | Segmentos con `member_count` |
| `POST campaigns` | `campaigns:write` | Borrador de campaña (`name`, `channel`, `segment_ids`) con `panel_url` para revisarla |
| `GET leads` · `GET leads/{ld_…}` | `leads:read` | Leads; filtros `stage`, `contact_id`, `temperature`, `updated_since` |
| `POST leads` | `leads:write` | Crea el lead (`contact_id` o `email`/`phone`, `service`, `value`, `message`, `external_id`, `source`) |
| `PATCH leads/{ld_…}` | `leads:write` | `stage` (+ `lost_reason`), `value`, `next_step`, `next_step_at`, `external_crm_id` |
| `GET analytics/catalog` | `analytics:read` | Métricas y dimensiones con su definición |
| `POST analytics/query` | `analytics:read` | `metrics` (1–4), `dimensions` (0–2), `from`, `to`, `compare`, `granularity`, `channel`, `device`, `city`, `limit` |
| `GET analytics/kpis` | `analytics:read` | KPI del tablero por `month=AAAA-MM` o `from`/`to`, con comparación (`compare_period` dice con qué fechas) |
| `GET/POST webhooks` · `DELETE webhooks/{whk_…}` | `webhooks:manage` | Suscripciones REST hooks (§10) |

**Comparación (0.76.0):** `compare` es `month` (los mismos días del mes pasado), `previous` (el periodo anterior), `year` o `none`. Sin mandarlo, un mes del calendario se compara con los mismos días del mes pasado y cualquier otro rango con el periodo anterior, como en el panel; la respuesta trae el modo que se usó. `revenue` son todas las ventas del negocio por su fecha de pago (`orders_revenue` + `links_revenue` + `won_revenue`, inteligencia.md §1).

### Contactos y consentimiento

- Sin `contacts:pii`, `email`, `phone`, `first_name` y `last_name` vuelven enmascarados (`a***@ejemplo.com`).
- Los consentimientos **solo** se registran si vienen en `consents`: `[{ "channel": "whatsapp", "action": "granted", "legal_text_version": "v3", "occurred_at": "…", "page_url": "…" }]`. Quedan con origen `api`, el token como evidencia y la versión del texto legal (si no se envía, la vigente del canal). Quien llama responde por haber mostrado ese texto (cumplimiento.md §3.1).
- Se necesita un sitio conectado (o `site_id`): la identidad se resuelve igual que en la ingesta.

### Eventos

```json
POST /api/v1/events
{ "events": [ { "event": "custom.cotizacion_enviada", "event_id": "0193a7b2-…", "occurred_at": "2026-11-17T18:05:00-05:00",
                "identity": { "email": "ana@ejemplo.com" }, "properties": { "valor": 120000 } } ] }
→ 202 { "accepted": 1, "rejected": [] }
```

El hub arma el sobre de eventos.md §2 (`source.type = server`, `sdk = hub/api-v1`), valida sobre y propiedades contra el contrato y lo manda a la misma ingesta que el plugin. Motivos de rechazo: `event_not_allowed`, `properties`, `envelope`, `site_not_found`, `site_mismatch`, `too_large`.

## 8. Ecosistema Imagina

En **API e integraciones → Ecosistema Imagina**, «Conectar» crea un token con los alcances del producto y, si se da su URL, el webhook con sus eventos:

| Producto | Alcances | Webhook |
|---|---|---|
| Imagina CRM | contactos (con datos personales), leads, pedidos | `contact.created`, `form.submitted`, `lead.*`, `appointment.*`, `quote.requested`, `order.paid` |
| Imagina Base | contactos, pedidos, segmentos | `order.*`, `customer.registered` (para las listas de Base, mejor §8.3) |
| Imagina Proposals | contactos, leads | `lead.stage_changed`, `lead.won`, `quote.requested` |
| Imagina Reports | `analytics:read` (`GET analytics/kpis?month=`), segmentos, pedidos | — |
| Imagina Search | `analytics:read`, `events:write` | — |
| Imagina Turbo | `events:write` (`POST vitals`) | — |

[verificar] Nombres y URL de cada producto con su equipo.

**Ecosistema primero (0.34.0, revisión de módulos A14):** «Ecosistema Imagina» es la primera pestaña de API e integraciones y la de entrada, y Conexiones muestra arriba cuántos productos de Imagina están conectados con un enlace a esa pestaña. Cada tarjeta dice desde cuándo está conectado y su último uso, y tiene «Desconectar» (revoca los tokens del producto y borra sus webhooks, `DELETE integrations/ecosystem/{producto}`; auditoría `integration.ecosystem_disconnected`). «Conectar» abre la página del producto donde empieza la conexión si su URL https está configurada (`IGR_ECOSYSTEM_{CRM|BASE|PROPOSALS|REPORTS|SEARCH|TURBO}_CONNECT_URL`, `igr.api.ecosystem.connect_urls`); si no, la tarjeta dice que se conecta desde el producto. «Conectar a mano» (crear el token y pegarlo) sigue funcionando igual.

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

## 9. Webhooks salientes

### 9.1 Suscripción

En **API e integraciones → Webhooks** (o por la API, §10): URL **HTTPS pública**, eventos exactos (`order.paid`), por grupo (`lead.*`) o todos (`*`), y si incluye datos personales. El secreto `whsec_…` se muestra una sola vez; se puede rotar.

Eventos: los de eventos.md §4 que llegan a la ingesta o genera el hub (pedidos, carritos, contactos, leads, citas, cotizaciones, mensajes, reseñas, fidelización, suscripciones, `custom.*`), más `contact.created` (contacto nuevo, una vez por contacto) y `webhook.ping` (prueba).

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

Sin «incluir datos personales», `data` va sin correos, teléfonos, nombres ni direcciones y no hay bloque `contact`. Con la opción: `data` completo y `"contact": { "email", "phone", "first_name", "last_name" }`. `id` es el `event_id`: úsalo para no procesar dos veces.

### 9.3 Cabeceras y firma

| Cabecera | Valor |
|---|---|
| `X-IGR-Signature` | `t=<unix>,v1=<hex>` con `v1 = HMAC-SHA256(secreto, "<t>.<cuerpo>")` (mismo esquema que el connector, api-connector.md) |
| `X-IGR-Event` | `order.paid` |
| `X-IGR-Delivery` | `whd_123` (cada intento tiene el suyo) |
| `X-IGR-Attempt` | `1`, `2`… |

Verifica la firma sobre los bytes recibidos, con comparación de tiempo constante, y rechaza `t` con más de 5 minutos de diferencia.

```php
[$t, $v1] = /* separar "t=…,v1=…" */;
$ok = abs(time() - $t) <= 300 && hash_equals(hash_hmac('sha256', $t.'.'.$body, $secret), $v1);
```

### 9.4 Entrega, reintentos y pausa

- Éxito: respuesta 2xx en menos de 10 s. No se siguen redirecciones.
- Si falla: reintentos a **1 min, 5 min, 30 min, 2 h y 12 h** (6 intentos en total).
- Tras **15 fallos seguidos** la suscripción se **pausa** y los dueños reciben un correo. Se reactiva desde el panel.
- El registro de entregas (30 días) muestra cada intento con su código y duración; se puede **reenviar** cualquier entrega (mismo cuerpo, mismo `id`) y **probar** con `webhook.ping`.

## 10. Zapier, Make y n8n

- **Zapier y Make (REST hooks):** con un token con `webhooks:manage`, al activar el disparador hacen `POST /api/v1/webhooks` con `{ "url": "<su URL>", "events": ["lead.created"] }` (guardan el `secret` y el `id`) y al apagarlo `DELETE /api/v1/webhooks/{id}`. Para recibir datos personales, `"include_pii": true` y el token con `contacts:pii`.
- **n8n:** nodo *Webhook* como URL de una suscripción creada en el panel; verifica la firma en un nodo *Code* con el secreto. Para acciones, nodo *HTTP Request* con `Authorization: Bearer igr_…`.
- Acciones típicas: crear o actualizar contacto (`POST contacts`), crear lead (`POST leads`), mover etapa (`PATCH leads/{id}`), enviar evento (`POST events`).

## 11. Servidor MCP

- **URL:** `https://growth.imagina.cloud/api/mcp` (transporte HTTP «streamable»).
- **Token:** créalo en **API e integraciones → Servidor MCP** (tipo MCP). Necesita además los alcances de las herramientas que usará: `analytics:read` (`get_kpis`, `run_metric_query`, `list_insights`), `agent:read` (`get_agent_knowledge`), `agent:write` (`update_agent_knowledge`), `segments:read` (`list_segments`), `contacts:read` (+ `contacts:pii` para ver datos completos en `get_contact_summary`) y `campaigns:write` (`draft_campaign`, `draft_segment`). `get_setup_status` (cómo está configurado el negocio: web, canales y su tipo, anuncios, agenda, estrategias, lo que falta y señales de operación; `Workspaces\Queries\SetupStatus`) y `list_delivery_issues` (mensajes salientes fallidos, rebotados, negados o aplazados de los últimos 1 a 30 días, agrupados por canal, origen y motivo, sin destinatarios y con el detalle del proveedor sin correos ni teléfonos) no piden alcance extra: sirven para revisar la configuración de un cliente desde Claude. El plan debe incluir `mcp`.
- **Escrituras solo en borrador:** `draft_campaign` crea una campaña en borrador (se revisa y envía en Campañas); `draft_segment` valida la definición y deja una propuesta que alguien con permiso de marketing aprueba en **API e integraciones → Servidor MCP**. Ambas devuelven el enlace de aprobación.
- **El agente de ventas desde Claude (0.70.0):** `get_agent_knowledge` (alcance `agent:read`) lee lo que sabe el agente: la ficha del negocio, las instrucciones por secciones, los procedimientos, las preguntas frecuentes, los textos y las reglas, cada parte con su `ref` y su `version`. `update_agent_knowledge` (alcance `agent:write`) cambia o agrega hasta 20 partes de una vez con la `version` que leyó: si alguna cambió desde entonces, no se aplica nada y pide volver a leer. Si la persona de la conexión administra la bandeja (dueño o administrador), el cambio se aplica al instante; si no (otro rol, un token sin persona o `review: true`), queda en **Bandeja → Agente → Por revisar** para que alguien lo apruebe, con aviso al equipo. Claude debe mostrar el antes y el después y pedir confirmación antes de cambiar. Con OAuth, quien atiende la bandeja recibe estos alcances; **una conexión hecha antes de la 0.70.0 debe volver a conectarse** para tenerlos. Así el negocio ajusta su agente con el modelo y el plan de Claude que prefiera, sin gastar la IA de la plataforma.
- **Con OAuth, sin copiar tokens (0.34.0, A14):** en claude.ai, **Ajustes → Conectores → Agregar conector personalizado** con la URL del servidor. Claude se registra solo, la persona entra a Imagina Growth, elige el negocio en `/conectar-mcp` y aprueba; Claude vuelve con su token. Así funciona:
    - **Servidor de autorización:** Laravel Passport (OAuth 2.1, código de autorización con PKCE `S256` obligatorio, clientes públicos) y las rutas de `laravel/mcp`: metadatos del recurso (RFC 9728) en `/.well-known/oauth-protected-resource/api/mcp`, del servidor (RFC 8414) en `/.well-known/oauth-authorization-server`, registro dinámico de clientes (RFC 7591) en `POST /oauth/register` (desde la 0.67.0, 10 por minuto y 200 por día por red; los que no se usan en 7 días se borran con `igr:mcp:prune-clients`), `GET /oauth/authorize` y `POST /oauth/token`. El 401 de `/api/mcp` lleva `WWW-Authenticate: Bearer resource_metadata="…"` para que el cliente sepa por dónde empezar. Un solo alcance, `mcp:use`.
    - **A dónde puede volver un cliente:** solo a Claude (`https://claude.ai`, `https://claude.com`) y a clientes locales (`http://localhost`, `http://127.0.0.1`, para Claude Code y Claude Desktop). Se cambia con `IGR_MCP_REDIRECT_DOMAINS`.
    - **Atado a una persona y a un negocio:** al aprobar queda un cliente `mcp` en **API e integraciones → Tokens** que dice «OAuth · nombre de la persona», con una sola conexión por persona y cliente (aprobar otro negocio desconecta el anterior y sus tokens). Claude puede lo que el rol de la persona permite en ese negocio, calculado al aprobar y otra vez en cada llamada (`McpOAuthScopes`): `analytics:read` con acceso a los tableros (el mínimo para conectarlo; un agente de la bandeja no puede), `segments:read` y `contacts:read` con acceso a todos los contactos, `contacts:pii` solo quien puede exportar y `campaigns:write` (borradores) quien maneja el marketing. Si a la persona la sacan del equipo, el token deja de servir; si le cambian el rol, Claude se ajusta.
    - **Tokens:** de una hora, con renovación de 30 días; Claude los renueva solo. Con una conexión activa, volver a autorizar no pide aprobar otra vez. Revocar la conexión en Tokens revoca al instante el token, la renovación y los códigos.
    - **Solo el MCP:** el token OAuth no sirve en la API pública (`/api/v1`), que sigue con los tokens `igr_…`.
    - **Llaves:** el hub firma los tokens con un par RSA en `storage/oauth-*.key` (compartido entre versiones), que crea `php artisan igr:mcp:keys` solo si faltan; el actualizador lo corre en cada versión. También pueden venir en `PASSPORT_PRIVATE_KEY` y `PASSPORT_PUBLIC_KEY`.
- **Con el token del espacio de trabajo:** los clientes que dejan poner el token en la cabecera `Authorization: Bearer igr_…` (Claude Code, abajo, y Claude Desktop desde su archivo de configuración) siguen funcionando igual.
- **Claude Code:**

```bash
claude mcp add --transport http imagina-growth https://growth.imagina.cloud/api/mcp --header "Authorization: Bearer igr_…"
```

- Las cifras salen de la capa semántica (las mismas definiciones del tablero). El servidor le pide al agente no inventarlas.
