# Contrato de la API entre el connector y el hub

> Detalle «en el cable» de lo que resumen `hub/CLAUDE.md` §13 y `connector/CLAUDE.md` §4, §5, §7 y §8.
> Si cambias algo aquí, cambia el hub y el connector en el mismo commit y agrega una prueba de contrato en ambos.
> Versión del contrato: **1** (va junto con `schema_version` de `eventos.md`). Firma de las peticiones: **v2** desde el
> plugin 0.1.4, con la v1 aceptada por compatibilidad (§2).

---

## 1. Identificadores y formatos

| Dato | Formato | Ejemplo |
|---|---|---|
| ID de sitio | `st_` + ULID (26 caracteres Crockford) | `st_01JD3QG7Y2V8K6N4M5P9R0S1T2` |
| ID de espacio de trabajo | `ws_` + ULID | `ws_01JD3QF0A1B2C3D4E5F6G7H8J9` |
| Clave pública del sitio | `pk_` + 32 caracteres base32 en minúscula | `pk_7f3k...` |
| Secreto del sitio | `sk_` + 43 caracteres base64url (32 bytes) | `sk_Zm9v...` |
| Código de conexión | `IGR-XXXX-XXXX-XXXX` (Crockford base32, sin I, L, O, U) | `IGR-7K2Q-M9XD-4H8T` |

En la base de datos del hub los ULID se guardan sin prefijo (`CHAR(26)`); el prefijo solo existe en la API.

### 1.1 `event_id` deterministas

Los eventos ligados a un objeto usan **UUID v5** con el espacio de nombres `4a9293ae-2f42-5b83-905c-3b8de1f000cb` (= `uuid5(NAMESPACE_DNS, "growth.imagina.cloud")`) y el nombre `"{site_id}:{clave}"`. La importación histórica usa **las mismas claves** que los eventos en vivo, así un pedido que ya llegó en vivo no se cuenta dos veces.

| Evento | Clave |
|---|---|
| `order.created` | `order:{order_id}:created` |
| `order.paid` | `order:{order_id}:paid` |
| `order.status_changed` | `order:{order_id}:status:{from}:{to}:{modified_unix}` |
| `order.updated` | `order:{order_id}:updated:{huella}:{modified_unix}` (plugin 0.1.27: mientras un cambio espera en la cola, encontrarlo otra vez no lo repite) |
| `order.completed` / `.cancelled` / `.failed` | `order:{order_id}:{completed\|cancelled\|failed}` |
| `order.payment_pending` | `order:{order_id}:payment_pending` |
| `order.refunded` | `refund:{refund_id}` |
| `customer.registered` | `customer:{user_id}:registered` |
| `catalog.product_upserted` | `product:{product_id}:{hash}:{modified_unix}` (en la importación, y antes del plugin 0.1.27, sin la fecha) |
| `catalog.category_upserted` | `category:{category_id}:{hash}` |
| `review.submitted` | `review:{comment_id}:{status}` |
| `review.updated` | `review:{comment_id}:updated:{status}:{hora del cambio, UNIX}` (plugin 0.1.27) |
| `subscription.created` | `subscription:{subscription_id}:created` (también en la importación) |
| `subscription.renewed` / `.renewal_failed` | `subscription:{subscription_id}:{renewed\|renewal_failed}:order:{renewal_order_id}` (sin pedido de renovación, `…:{YYYY-MM-DD}` en UTC) |
| `subscription.cancelled` / `.expired` | `subscription:{subscription_id}:{cancelled\|expired}:{fecha de cancelación o de fin, UTC}` (sin fecha, `…:{YYYY-MM-DD}`) |
| `shipment.updated` | `order:{order_id}:shipment:{sha256(GUÍA EN MAYÚSCULAS\|estado\|detalle), 24 caracteres}` (plugin 0.1.17: la misma guía con el mismo estado no se repite) |

Los demás eventos usan **UUID v7**. `customer_ref` de WooCommerce es `wc:{user_id}`.

### 1.2 Qué pedidos cuentan

La importación y la conciliación (§5.3) incluyen los pedidos de tipo `shop_order` con `date_created ≥ from`, excepto los estados `checkout-draft`, `auto-draft` y `trash`. Los estados se envían sin el prefijo `wc-`. Los montos van con 2 decimales y punto (`number_format($v, 2, '.', '')`).

## 2. Firma de las peticiones

Toda petición del sitio al hub (salvo el canje del código, §3.3) y todo comando del hub al sitio (§6) va firmada con el
secreto del sitio. Hay dos versiones: la **v2** (plugin 0.1.4 en adelante) cubre el método, la ruta, la consulta, la
hora, un nonce y el cuerpo; la **v1** solo la hora y el cuerpo, y queda por compatibilidad (S14).

```
X-IGR-Site:      st_01JD3QG7Y2V8K6N4M5P9R0S1T2     (solo sitio → hub)
X-IGR-Signature: t=1763420700,n=9f1c2b7e4a6d8c0e1f3a5b7c9d0e2f41,v2=bf5316f7b8b6d3cf...     (v2)
X-IGR-Signature: t=1763420700,v1=5d41402abc4b2a76b9719d911017c592...                         (v1)
```

### 2.1 Versión 2

```
v2     = hex( HMAC-SHA256( secreto, cadena ) )
cadena = "IGR-HMAC-SHA256-V2" "\n"
         MÉTODO               "\n"      en mayúsculas: GET, POST, PUT
         RUTA                 "\n"      ruta canónica
         CONSULTA             "\n"      consulta canónica ("" si no hay)
         t                    "\n"      hora Unix del emisor
         n                    "\n"      nonce
         hex( SHA-256( cuerpo ) )
```

- **MÉTODO:** el de la petición, con el que la enruta quien la recibe.
- **RUTA canónica:** la ruta de la URL que se llama (sin esquema, host, puerto ni fragmento). Cada segmento entre `/`
  se decodifica (`%XX`) y se vuelve a codificar con RFC 3986 (`rawurlencode`: solo `A–Z a–z 0–9 - . _ ~` quedan
  igual): `%7e` y `~` son lo mismo, `%2F` dentro de un segmento sigue siendo `%2F` y un `+` es literal (`%2B`). Una
  ruta vacía es `/`. No se quitan barras finales ni se resuelven `.` o `..`.
- **CONSULTA canónica:** se separa por `&` y se descartan los pedazos vacíos; cada par se parte en el primer `=` (sin
  `=`, el valor es vacío); en el nombre y el valor `+` es un espacio, y se decodifican y vuelven a codificar como la
  ruta. Los pares se ordenan por nombre y luego por valor comparando bytes (`strcmp`: `n=10` va antes que `n=9`) y se
  unen con `&` como `nombre=valor`.
- **n:** de 16 a 64 caracteres `[A-Za-z0-9_-]` (el plugin y el hub usan 32 hexadecimales), uno por petición. Quien
  recibe lo guarda el doble de la ventana y rechaza el repetido: el hub en Redis (`ws:{id}:signonce:{sitio}:{n}`,
  10 min), el plugin en un transient de 10 min. En los comandos (§6) el hub pone el mismo nonce en la firma y en el
  cuerpo.
- **cuerpo:** como en v1, los bytes exactos que viajan.
- **Cabecera:** el orden de las claves no importa y las desconocidas se ignoran. Si trae `v2` se verifica solo la v2,
  aunque también traiga `v1`, y exige un `n` válido.
- Ejemplos: `GET https://growth.imagina.cloud/v1/s/catalog/hashes?type=product&cursor=&limit=1000` firma la ruta
  `/v1/s/catalog/hashes` y la consulta `cursor=&limit=1000&type=product`; el comando a un sitio sin enlaces
  permanentes, `POST https://tienda.co/index.php?rest_route=/imagina-growth/v1/commands`, la ruta `/index.php` y la
  consulta `rest_route=%2Fimagina-growth%2Fv1%2Fcommands`.
- **Vectores de prueba compartidos:** `hub/tests/fixtures/signature/vectors.json` (canonización, cadenas y cabeceras
  calculadas con una implementación independiente). Los corren `hub/tests/Contract/SignatureVectorsTest.php` y
  `connector/tests/Unit/SignatureVectorsTest.php`; si cambias el formato, cambia los dos lados y vuelve a generarlos.
- Implementación: `App\Support\Hmac\RequestSignature` en el hub e `ImaginaGrowth\Connector\Support\Hmac` en el
  plugin.

### 2.2 Versión 1 (compatibilidad)

- `v1 = hex( HMAC-SHA256( secreto, t + "." + cuerpo ) )`.
- No cubre el método, la ruta ni la consulta y no lleva nonce: dentro de la ventana, la firma de un `GET /v1/s/config`
  sirve para cualquier otro `GET` firmado, y la de un cuerpo, para otra ruta con el mismo cuerpo. Por eso se deja de
  aceptar cuando todos los sitios tengan la 0.1.4 (§2.3).
- La siguen usando los webhooks salientes del hub (`docs/api-publica.md` §9.3), que no son parte de este contrato.

### 2.3 Común a las dos y negociación

- `cuerpo` son **los bytes exactos que viajan** (si van comprimidos con gzip, los bytes comprimidos). En un `GET` el
  cuerpo es la cadena vacía. Así el hub verifica la firma **antes** de descomprimir.
- `t` es la hora Unix del emisor. Se rechaza si `|ahora − t| > 300 s`.
- El secreto completo (`sk_…`) es la clave del HMAC, tal cual, como texto.
- Comparación en tiempo constante (`hash_equals`).
- **Rotación:** durante 24 h después de rotar se aceptan el secreto nuevo y el anterior (§6, `secret.rotate`). En ese
  tiempo no se encadena otra rotación (0.67.0).
- **Qué versión se usa, sin cortar a nadie:**
  - El canje (§3.3) y `/v1/s/config` (§5.1) traen `"signature": {"versions": [1, 2]}` (o `[2]` con la v1 apagada).
    El plugin firma en v2 solo si el hub anunció la 2; un hub anterior no trae `signature` y recibe v1. Si el hub
    rechaza una v2 con `401` y su último anuncio incluía la 1, el plugin reintenta **una** vez con v1 (un hub que
    volvió a una versión anterior).
  - El hub firma los comandos en v2 solo si el plugin informó la 0.1.4 o una más nueva (`plugin_version` del canje,
    de `site.heartbeat` o de `GET /v1/s/config?plugin_version=`); si no, en v1. Con la v1 apagada, siempre en v2.
  - El hub acepta la v2 siempre y la v1 mientras «Aceptar la firma anterior del plugin» siga encendido (Plataforma →
    Ajustes → Registro y seguridad; de respaldo `IGR_SIGNATURE_ACCEPT_V1`, `true` por defecto). El plugin
    acepta la v2 siempre y la v1 salvo que el hub anuncie `[2]`.
- **Paso a v2 en producción:** (1) se actualiza el hub, que empieza a anunciar `[1, 2]`; (2) cada sitio instala la
  0.1.4: al cargar la versión nueva pide `/v1/s/config` en una tarea, el hub guarda su versión y desde ahí las dos
  direcciones van en v2; (3) Plataforma → Instalación (`data.signature`, también en `igr:doctor`) dice cuántos sitios
  siguen en v1; (4) cuando no queda ninguno, se apaga «Aceptar la firma anterior del plugin» en Plataforma → Ajustes
  (rige enseguida, sin reiniciar): el hub rechaza la v1, anuncia `[2]` y los plugins dejan de aceptar comandos en v1.
  Para volver atrás, se vuelve a encender.

Respuestas de error comunes: `401 {"error":"signature"}` (firma inválida, fuera de ventana, nonce repetido o v1 ya
no aceptada), `403 {"error":"site_disconnected"}`, `429` (límite), `5xx` (reintentar).

## 3. Conexión (handshake, M02)

### 3.1 Desde el plugin (flujo normal)

1. La persona pulsa **Conectar con Imagina Growth**. El plugin genera un `nonce` (32 hex), lo guarda 15 minutos en un transient y redirige el navegador a:

   ```
   {hub}/connect?site={home_url}&nonce={nonce}&return={admin_url}&platform=woocommerce&name={nombre del sitio}
   ```

2. En el hub la persona inicia sesión (con 2FA si aplica), elige o crea el espacio de trabajo y confirma. La SPA llama a `POST /api/w/{workspace}/sites/connect-codes` con `{site_url, nonce, return_url, platform, name}`. El hub exige que el host de `return_url` coincida con el de `site_url` y devuelve `{code, redirect_url}`.
   Si la dirección es nueva para el negocio y ya tiene otras tiendas (0.84.0, `GET /api/w/{workspace}/sites/connect-options?site_url=`), antes pregunta «¿Es una de estas con otra dirección?» y manda la respuesta en `same_as`: `"st_…"` (la misma tienda, que cambió de dirección) o `"new"`.
3. El navegador vuelve a `return_url` con `igr_code={code}&igr_nonce={nonce}`. El plugin comprueba que el nonce coincide con su transient y canjea el código (§3.3) **de servidor a servidor**.

### 3.2 Manual (alternativa)

En el hub, **Conexiones → Tu web → «Conectar una web»** (0.95.0: si la dirección es de un WordPress) genera un código ligado al espacio de trabajo, sin URL ni nonce (con otras tiendas en el negocio, primero pregunta si es una de ellas: `same_as`, §3.1). La persona lo pega en el plugin, que lo canjea igual (§3.3) sin `nonce`.

### 3.3 Canje del código

`POST {hub}/api/connect/exchange` (JSON, sin firma: el código es el secreto de un solo uso)

```jsonc
{
  "code": "IGR-7K2Q-M9XD-4H8T",
  "nonce": "9f1c...",                       // obligatorio si el código se creó con nonce
  "site_url": "https://tienda.co",
  "rest_url": "https://tienda.co/wp-json/imagina-growth/v1/",
  "platform": "woocommerce",                // o "wordpress" si no hay WooCommerce
  "name": "Pinturas La 14",
  "plugin_version": "0.1.0", "wp_version": "6.8.1", "wc_version": "9.5.0", "php_version": "8.3.6",
  "timezone": "America/Bogota", "currency": "COP", "locale": "es_CO",
  "capabilities": { "hpos": true, "checkout_blocks": true, "subscriptions": false, "cogs": false,
                    "forms": ["cf7"], "cookie_banner": "complianz", "cache": "litespeed",
                    "gateways": ["wompi", "cod", "bacs"], "imagina_search": false,
                    "order_statuses": { "processing": "Procesando", "empacado": "Empacado" },   // plugin 0.1.25: todos los de la tienda, con su nombre
                    "payment_methods": { "wompi": "Wompi", "cod": "Pagas al recibir" } }        // plugin 0.1.25: los métodos activos, con su nombre
}
```

El `rest_url` debe ser https y estar en el mismo dominio del sitio (sin `www.`); si no, `422` con `rest_url_invalid`.

Respuesta `200`:

```jsonc
{
  "site_id": "st_01JD...", "public_key": "pk_...", "secret": "sk_...",
  "workspace": { "id": "ws_01JD...", "name": "Pinturas La 14", "country": "CO", "timezone": "America/Bogota", "currency": "COP" },
  "endpoints": {
    "ingest_server": "https://growth.imagina.cloud/v1/s",
    "ingest_browser": "https://growth.imagina.cloud/v1/b",
    "api": "https://growth.imagina.cloud/"
  },
  "signature": { "versions": [1, 2] }       // versiones de la firma que acepta y usa el hub (§2.3)
}
```

Los endpoints salen de `IGR_INGEST_URL` y `IGR_APP_URL`; por defecto, todo en el dominio del panel. Si el host de
ingesta no existe en el DNS (`cURL error 6`), el plugin pasa al host de `api`, que atiende las mismas rutas, y lo
guarda (`Connection::use_hub_host_for_ingest()`).

Desde el plugin 0.1.23 (auditoría G11) los tres endpoints deben ser del hub (`Connection::is_hub_url()`): por `https`
(`http` solo con un hub de desarrollo: WordPress `local`/`development`, o `IGR_HUB_URL` en `localhost`, `*.test`,
`*.local` o una IP privada) y en el dominio de `IGR_HUB_URL`, un subdominio suyo o uno hermano (`in.growth.imagina.cloud`
junto a `growth.imagina.cloud`). Si no, el canje falla sin guardar nada. La misma regla vale para toda petición del
plugin al hub (`Support\Http`), el enlace de descarga del aviso de versión y el origen del tracker y los widgets.

Errores: `422 {"error":"invalid_code"}` (no existe, vencido o ya usado; mismo mensaje para no filtrar cuál), `422 {"error":"nonce_mismatch"}`, `422 {"error":"site_mismatch"}` (la URL no coincide con la del código). El código vence a los **10 minutos** y se borra al usarse. Se guarda con hash, nunca en claro.

Si la URL ya pertenece a un sitio del mismo espacio de trabajo, el canje **reconecta** ese sitio (nuevo secreto) en lugar de crear otro. Lo mismo si el código se creó con `same_as` (0.84.0): el sitio conserva su `site_id`, sus pedidos y sus clientes, y toma la dirección nueva. Así una tienda que cambió de dominio no se importa dos veces ni duplica sus ventas.

Si esa web estaba con la línea de código (§3.4), el canje también la reconoce: pasa a `install = plugin`, recibe su secreto y conserva lo suyo.

### 3.4 Una web sin el plugin (0.95.0)

No hay canje ni secreto: se pega una línea con la clave pública (`docs/diseno/en-cualquier-web.md` §2). Lo de esta parte es del panel, no del plugin; las rutas van bajo
`/api/w/{workspace}` y piden `manageSites`.

| Ruta | Qué hace |
|---|---|
| `POST sites/web/look {address}` | Mira la dirección y no conecta nada: `{web: {url, address, problem, where, suggestion, redirected_from, platform, reading, firewall, needs_domain, known, abilities}}`. `platform` va en `null` si no se reconoce; `reading` dice por qué no se pudo leer (`not_found`, `unreachable`, `timeout`, `blocked`, `password`, `too_large`, `http_error`); `known` es la que ya tiene este negocio, y nunca dice si la tiene otro |
| `POST sites/web {address, platform, via?}` | La crea o lleva a la que ya estaba: `{site, what}`, con `what` = `added` (201), `known`, `restored` (se había quitado o desconectado) o `switched` (tenía el plugin y ya no llega). `via` = `code` o `tag_manager` |
| `PUT sites/{site}/web {platform?, via?}` | Con qué está hecha o cómo se pone el código |
| `POST sites/{site}/web/check` | «Ya lo pegué»: `{check: {result, …, says: {tone, title, text, copy}}, site}`. Doce veces en diez minutos por web |
| `POST` y `DELETE sites/{site}/web/link` | Crea el enlace para quien maneja la web (30 días) o lo anula |
| `POST sites/{site}/web/addresses {address, main?}` | Suma otra dirección |
| `PUT` y `DELETE sites/{site}/web/addresses/{id}` | Contesta «¿Es tuya?» (`{answer: yes, no o main}`) o quita una |

`GET sites/{site}` trae en `web` el código (`code`), los pasos (`guides`), cómo está (`line.state`: `pending`, `ok`, `blocked`, `gone` u `off`), sus direcciones, el enlace y qué
funciona ahí. **`GET` y `POST /p/{public_key}/instalar/{firma}`** es la página de ese enlace: HTML sin sesión, cookies ni JavaScript obligatorio; el `POST` comprueba, con 10 intentos por red y
20 por web en diez minutos. Vencido contesta 410; anulado, cambiado o de una web quitada, 404.

## 4. Ingesta de eventos

### 4.1 Servidor: `POST {ingest_server}` (= `/v1/s`)

- Cabeceras: firma (§2), `Content-Type: application/json`, `Content-Encoding: gzip`.
- Cuerpo (antes de comprimir): `{"sent_at": "<ISO 8601>", "events": [<sobre>, ...]}` con hasta **500 eventos** y **1 MB comprimido**.
- Cada evento es un sobre completo de `eventos.md` §2 con `source.site_id` igual al `X-IGR-Site`.

Respuesta `202`:

```json
{ "accepted": 498, "rejected": [ { "event_id": "0193...", "reason": "envelope" } ] }
```

| `reason` | Significado | ¿Reintentar? |
|---|---|---|
| `envelope` | el sobre no cumple `_envelope.json` | no → `dead` |
| `too_large` | el evento supera 32 KB | no → `dead` |
| `unknown_event` | el nombre no está en el catálogo ni empieza por `custom.` | no → `dead` |
| `site_mismatch` | `source.site_id` distinto del sitio firmante | no → `dead` |
| `not_allowed` | solo en `/v1/b`: el evento no es de navegación (`docs/eventos.md` §3) | no |
| `stale` | solo en `/v1/b`: el evento es de hace más de 7 días | no |

- El hub responde `202` **después** de dejar el lote en la cola (Redis Stream). El esquema de `properties` se valida en el worker: esos rechazos van a `ingest_rejections` y se ven en el panel del sitio (y en el Diagnóstico del plugin con `site.diagnostics`).
- Los duplicados (mismo `event_id`) se aceptan y se descartan en silencio: el hub es idempotente.
- `413` si el lote supera el tamaño; `401`/`403` como en §2; `5xx` o *timeout* → reintento con la espera de `connector/CLAUDE.md` §5.
- Desde el plugin 0.1.30, una falla de la conexión (red, `401`, `403`, `404`, `408`, `429`, `5xx` o una respuesta que no es del hub) **no gasta los intentos de los eventos**: espera el envío entero (1, 2, 5, 10 y 15 minutos, o `Retry-After` hasta una hora) y, al volver, se rescata lo que había muerto sin que el hub lo rechazara. Solo cuentan intento un `400` o un `422` con `error` en JSON. Un `202` solo vale si trae `accepted`.
- `503 {"error":"busy"}` con `Retry-After` (0.67.0) si la cola de los eventos firmados está muy atrasada: no se escribió nada y el plugin reintenta como con cualquier `5xx`. Los eventos firmados y los del navegador van en streams distintos (`ingest:{shard}` e `ingest:b:{shard}`): una inundación de `/v1/b` nunca saca un pedido de la cola.

### 4.2 Navegador: `POST {ingest_browser}` (= `/v1/b`)

- Lo usa el tracker (Fase 1). Sin firma: clave pública + `Origin` contra `sites.domains`.
- `Content-Type: text/plain;charset=UTF-8` (así `sendBeacon` no exige *preflight*); el cuerpo es JSON: `{"k": "pk_...", "events": [...]}`, hasta **20 eventos**.
- `source.type` debe ser `browser`. Los eventos de navegador **nunca** traen correo ni teléfono (lo hace cumplir `_envelope.json`).
- Solo entran eventos de navegación (§4.1 de `docs/eventos.md` y `custom.*`); pedidos, clientes, formularios, reseñas y catálogo se rechazan con `not_allowed`.
- Misma respuesta que §4.1. Límite por red (IPv4, o IPv6 por su /64), contado antes de buscar el sitio, y por sitio; `429` con `Retry-After` también si la cola del navegador está muy atrasada (0.67.0). El tracker no reintenta un `429`.
- Un user agent de robot evidente (vacío, curl, un navegador sin pantalla, un rastreador) recibe la misma respuesta, pero sus eventos no entran (0.67.0).

### 4.3 Datos desde otra dirección (0.84.0)

Una copia de la tienda hecha con el mismo `wp-config.php` trae sus claves y firma igual que la original. Para no mezclarlas, el hub compara la dirección que el plugin manda en cada petición firmada, en el `User-Agent` (`ImaginaGrowthConnector/0.1.30; https://tienda.co`; desde la 0.1.30, con `; staging`, `; development` o `; local` al final si WordPress dice que no es producción), con la del sitio:

- **Es la misma** con o sin `www`, `http` o `https`, en otro idioma (`en.tienda.co`, `tienda.co/en`) o en cualquiera de `sites.domains`. Sin dirección en la petición (un proxy o cortafuegos que la borra) se acepta como siempre.
- **Es otra:** no se aplica nada. El lote se guarda aparte, cifrado, hasta 30 días (100 MB por tienda) y el dueño recibe una sola vez la pregunta. La respuesta del hub depende de cómo vaya:

| Respuesta | Cuándo | Qué hace el plugin |
|---|---|---|
| `202 {"accepted", "rejected", "address": "pending"}` en `/v1/s` | se guardó aparte | lo da por entregado |
| `503 {"error": "address_pending"}` con `Retry-After` | en `/v1/s`, no cabe más o hay diez direcciones sin responder; en los demás endpoints firmados, siempre (salvo `/v1/s/config`) | reintenta después, sin gastar intentos |
| `403 {"error": "site_copy"}` | el dueño dijo que es una copia de prueba | desde la 0.1.30, deja de registrar y de enviar en esa dirección |

- **La respuesta del dueño** (`PUT /api/w/{workspace}/sites/{site}/addresses/{address}` `{"answer"}`):
  - `copy`: se borra lo guardado y esa dirección recibe `403 site_copy`.
  - `moved`: es la misma tienda. Cambian `sites.url`, `domains` y `rest_url`, y lo guardado se aplica en su orden, sin importar la historia otra vez. Si lo guardado ya había vencido, se le vuelve a pedir a la tienda.
  - `both`: esa dirección también es la tienda (otro idioma u otro dominio). Se suma a `domains` y se aplica lo guardado.
- **Se resuelve sola cuando es seguro.** Una tienda que ya se había mudado no puede quedar con sus automatizaciones detenidas hasta que alguien vea la pregunta. El hub anota cuándo llegó la última petición firmada desde la dirección confirmada (`sites.address_seen_at`; en los sitios que ya existían empieza el día de la actualización) y pasa a `moved` sin preguntar si se cumple todo esto:
  - la otra dirección envía hoy, es la única que lo hace y no parece de prueba: ni por su nombre (`staging.`, `dev.`, `test.`, `.local`, `localhost`, los dominios temporales de los hostings), ni por lo que dice WordPress (`; staging`, `; development`, `; local`);
  - desde la confirmada no llega nada y se sabe por qué: su portada lleva a la otra dirección (enseguida), se cortaron las visitas que tenía casi todos los días (a las 2 horas) o, sin ningún dato de antes, pasó un día entero sin peticiones ni visitas;
  - y el plugin tampoco contesta en la confirmada: antes de decidir se le manda `config.refresh`. Uno que solo estaba callado responde, y ahí no se cambia nada.

  Después de una caída del hub se espera medio día, porque el silencio no dice nada de la tienda. El dueño recibe un aviso y un correo con lo que se hizo, por qué y cómo devolverlo; `sites.address_auto` lo recuerda hasta que lo confirme (`moved`) o diga que era una copia (`copy`), y mientras tanto el navegador de la dirección de antes sigue valiendo. **Si la de antes vuelve a enviar, el cambio se deshace solo**, la otra vuelve a preguntarse y ya no puede pasar sola. Al volver, el hub le pide a la tienda sus pedidos y productos desde el día en que apareció la otra (`backfill.start`), así que se corrige lo que haya cambiado una copia. Lo revisan la primera petición desde la otra dirección y `igr:sites:settle-addresses`, cada diez minutos.
- Los comandos del hub (§6) van siempre a la dirección confirmada: una copia no los recibe.
- **En WordPress** (0.1.30): mientras falta la respuesta, el Escritorio, Plugins y la página de Imagina Growth la piden con el enlace `address.answer_url` de `/v1/s/config` (el plugin vuelve a leerla cuando un `202` empieza o deja de traer `address`). Una copia no registra, no envía y no carga popups ni chat; conserva las claves y pregunta cada hora si la respuesta cambió. La marca se guarda con su dirección: si la copia se publica encima de la tienda, no viaja con la base de datos.
- Lo que se aplica tarde cuenta en las cifras, pero ya no dispara automatizaciones ni conversiones que perdieron sentido.

## 5. Otros endpoints del sitio (firmados)

### 5.1 `GET /v1/s/config?plugin_version=0.1.4`

Configuración que el plugin guarda en caché un día. Desde el hub 0.78.0, si algo de lo que viaja aquí cambia (el programa,
un nivel, una recompensa, el módulo, los pixeles…), el hub lo nota cada 2 minutos y manda `config.refresh` una vez (§6): la
tienda lo toma en minutos. Desde la 0.1.4 el plugin la pide con su versión en la consulta
(firmada con la v2) y también justo después de actualizarse: el hub la guarda en el momento (sin esperar al latido)
y desde ahí le firma los comandos en v2 (§2.3).

Es el único endpoint firmado que también responde a una dirección que no es la del sitio (§4.3): `address.status` dice si es la suya (`ok`), si el dueño todavía no responde (`pending`) o si es una copia de prueba (`copy`). `url` es la dirección confirmada y `answer_url`, dónde se responde.

```jsonc
{
  "site_id": "st_...",
  "address": { "status": "ok|pending|copy", "url": "https://tienda.co", "answer_url": "https://growth.imagina.cloud/w/ws_…/sitios/st_…" },   // 0.84.0
  "workspace": { "id": "ws_...", "name": "...", "country": "CO", "timezone": "America/Bogota", "currency": "COP", "locale": "es-CO" },
  "settings": {
    "paid_statuses": ["processing", "completed", "shipped", "delivered"], // los que eligió el dueño en «Ventas y pagos» (eventos.md §5)
    "cod_gateways": ["cod"],                       // contraentrega: cuenta como venta solo en cod_paid_statuses
    "cod_paid_statuses": ["completed"],
    "offline_gateways": ["bacs", "cheque", "cod"],
    "excluded_roles": ["administrator", "shop_manager"],
    "backfill_months": 24,
    "early_capture": false                         // captura temprana del checkout: la decide el espacio de trabajo (cumplimiento.md §3.2)
  },
  "consent": {
    "mode": "auto",                                // auto | strict | informed, elegido en el panel (cumplimiento.md §3.3)
    "privacy_policy_url": "https://tienda.co/privacidad",
    "texts": [                                     // casillas del checkout y formularios, sin marcar (cumplimiento.md §3.1)
      { "kind": "marketing_consent", "channel": "whatsapp", "version": "v1", "label": "Quiero recibir ofertas por WhatsApp…" },
      { "kind": "marketing_consent", "channel": "email",    "version": "v1", "label": "Quiero recibir ofertas por correo…" }
    ]
  },
  "measurement": {                                // M06: solo destinos activos en modo «completo»
    "mode": "full",                                // server_only | with_pixel | full
    "pixels": { "meta": "123456789012345", "tiktok": "C9ABCDEF12345", "google": "G-ABC123" }
  },
  "onsite": {                                     // Fase 3: módulos que el plugin pinta en la tienda
    "loyalty": true,                               // programa de fidelización activo: «Gana N puntos» y «Mis recompensas»
    "wallet": true,                                // «Usar saldo» en el checkout (el saldo es parte del programa)
    "product_watch": true,                         // «Avísame cuando vuelva» / «si baja de precio» (M16)
    "reco_product": false,                         // 0.34.0 (plugin 0.1.12): «Se compran juntos» con «Llévalos juntos» solo en la ficha
    "reco_cart": false,                            // 0.34.0 (plugin 0.1.12): «Completa tu compra» solo en el carrito
    "points_checkout": true,                       // 0.56.0 (plugin 0.1.19): canjear puntos en el checkout (programa activo y una recompensa que no sea `wallet`)
    "affiliate_codes": false,                      // 0.56.0 (plugin 0.1.19): `igr-aff.js` pide el código único de la visita con `?ref=` (algún afiliado activo con códigos únicos)
    "product_qa": true,                            // 0.56.0 (plugin 0.1.19): «Preguntas frecuentes» en la ficha (el plugin lo guarda como `qa`)
    "push": false                                  // 0.57.0 (plugin 0.1.20): avisos del navegador a compradores (el plugin lo guarda como `ps`)
  },
  "loyalty": {
    "free_shipping_tiers": ["tr_01JF…"]            // 0.78.0 (plugin 0.1.27): niveles con «Envío gratis» que el negocio confirmó en Niveles (los de antes de la 0.78.0 no van hasta entonces); quien tenga uno en `igr_tier` recibe gratis la entrega más económica
  },
  "push": {                                       // 0.57.0: lo que necesita el service worker, o null con los avisos apagados
    "public_key": "BNc…",                          // llave pública VAPID del sitio (base64url)
    "sw_version": 1                                // el navegador vuelve a registrar el service worker cuando cambia
  },
  "help": {                                       // 0.91.0 (plugin 0.1.32): la página de ayuda y el formulario de casos en la tienda (§7.3)
    "page": { "title": "Ayuda de Velas del Sur", "topics": [{ "key": "envios", "name": "Envíos" }] },  // null: apagada o sin nada publicado
    "form": { "name": "Peticiones, quejas y reclamos" }                                                // null: apagado
  },
  "min_plugin_version": "0.1.0",
  "plugin": {                                     // versiones que conoce el hub (connector/CLAUDE.md §15)
    "min_version": "0.1.0",                        // la mínima compatible
    "latest_version": "0.1.4",                     // la que trae este paquete del hub en public/downloads
    "download_url": "https://growth.imagina.cloud/downloads/imagina-growth-connector.zip",
    "status": "current"                            // current | update_available | outdated, según la última versión informada
  },
  "signature": { "versions": [1, 2] },            // versiones de la firma que acepta y usa el hub (§2.3); [2] con la v1 apagada
  "events": { "schema_version": 24 }              // 0.75.0: la última versión del contrato de eventos que acepta el hub (eventos.md §8)
}
```

`events.schema_version` (0.75.0): el plugin (0.1.25) manda sus eventos con la menor entre su versión y esta, y lo que agregó una
versión nueva (las `answers` de un formulario, por ejemplo) solo si el hub ya la conoce. Un hub que no manda el dato recibe la 16.

- **`early_capture`:** con `true`, el plugin envía `checkout.contact_captured` (v6, `eventos.md` §4.2) cuando un
  invitado escribe un correo o un teléfono válido en el checkout, y muestra el aviso junto al campo. El hub vuelve a
  revisar la opción en cada evento: con la opción apagada lo rechaza (`not_allowed`) aunque el plugin tenga la
  configuración vieja.
- **`plugin`:** el plugin compara su propia versión con `min_version` y `latest_version` y muestra el aviso en el admin
  de WordPress con el enlace de descarga, sin pedir nada más al hub (la configuración ya está en caché).

- **`onsite`:** sin `loyalty` el plugin no reserva espacio para puntos ni recompensas, y sin `wallet` no muestra «Usar saldo». Cada elemento también tiene su interruptor local en la pestaña «En el sitio» del plugin (`connector/CLAUDE.md` §10).
  - **0.56.0 (plugin 0.1.19), todas `bool`:** `points_checkout` es `true` con el programa de puntos activo y al menos una recompensa activa que no sea de saldo (`wallet`): el checkout muestra «Tienes N puntos» y las recompensas alcanzables con «Canjear» (usa `/p/{public_key}/me` y `/me/redeem`, §8.3). `affiliate_codes` es `true` si al menos un afiliado `active` tiene encendido «Un código distinto por cada visita»: el plugin encola `igr-aff.js`, que pide `POST /p/{public_key}/affiliate/code` (§8.3). El plugin las guarda en `ons` como `pc` y `aff` (y `qa` para `product_qa`); uno anterior las ignora.
- **`onsite.product_qa`** (0.56.0): `true` si el módulo de reseñas está en el plan y «Preguntas frecuentes en la ficha» está encendido en Reseñas → Ajustes (lo está de fábrica). Con `false` el plugin no muestra la pestaña «Preguntas frecuentes» ni `[igr_preguntas]`, aunque tenga una lista guardada (`product.qa.set`, §6).
- **`onsite.push` y `push`** (0.57.0, plugin 0.1.20; modulos.md M07, cumplimiento.md §10.8): `onsite.push` es `true` si el sitio es una tienda WooCommerce conectada, el plan trae el módulo `onsite` y el negocio encendió «Avisos del navegador» (`ShopperPush::enabledFor`; apagado de fábrica). El plugin lo guarda en `ons` como `ps` (con su interruptor local) y solo entonces sirve el service worker y encola `igr-push.js`. La raíz `push` trae la llave pública VAPID **del sitio** (cada sitio tiene la suya; la privada nunca sale del hub) y `sw_version`, o `null` con los avisos apagados; el plugin la guarda solo para mostrar el estado. El service worker (`GET /?igr_sw=1`, scope `/igr-push/`) y los paquetes del navegador están en `connector/CLAUDE.md` y `tracker/CLAUDE.md`; lo que el navegador manda al hub, en §8.3.

- **`help`** (0.91.0, plugin 0.1.32; `HelpLinks::forStore`): lo que el plugin necesita para poner la ayuda y el formulario de peticiones, quejas y reclamos en la tienda. `page` solo viene si la página está publicada **y muestra al menos una respuesta**; `topics`, los temas que tienen algo, en su orden. `form.name` es el nombre que tiene en el país del negocio (o el que escribió). Con `null` el plugin no pinta nada: nunca un enlace que no abre. La dirección la arma el plugin (`{hub}/p/{public_key}/ayuda` y `/pqr`). Un cambio llega en minutos (`config.refresh`) y el plugin limpia entonces la caché de las páginas donde están.

- **`measurement.mode = full`:** el connector pasa `pixels` a `igrConfig.pixels` y el tracker carga los píxeles (solo con consentimiento de marketing) y dispara los eventos estándar con `eventID` igual al `event_id` del evento de Imagina Growth (en la compra, `igrOrder.eventId`). La conversión desde el servidor usa el mismo `event_id`: así Meta y TikTok descartan el repetido. GA4 solo lo hace con las compras (`transaction_id`): las vistas (`page_view` y `view_item`) que ya mandó el píxel no salen también desde el servidor (0.76.0).
- **`with_pixel`:** ya hay otro píxel (p. ej. PixelYourSite); solo se deduplica la compra si ese plugin usa `igrOrder.eventId`. **`server_only`:** sin píxel.

### 5.2 `GET /v1/s/catalog/hashes?type=product|category&cursor=&limit=1000`

Conciliación nocturna (`connector/CLAUDE.md` §7): `{"items": [{"id": "88", "hash": "9f2c..."}], "next_cursor": "..."|null}`. El plugin reenvía los productos cuyo hash difiere o que faltan, y emite `catalog.product_deleted` para los que el hub tiene y el sitio ya no.

### 5.3 `PUT /v1/s/backfill`

Estado y progreso de la importación histórica. El plugin lo envía al empezar, cada lote (como máximo cada 10 s) y al terminar. El hub lo guarda en `sites.backfill_state` y lo muestra.

```jsonc
{
  "status": "running",                           // queued | running | paused | completed | failed
  "from": "2024-11-18",                          // fecha inicial (24 meses por defecto)
  "started_at": "2026-11-18T10:00:00Z", "finished_at": null,
  "phase": "orders",                             // products → categories → customers → orders → refunds → reviews → subscriptions
  "entities": {
    "products":   { "total": 340,   "sent": 340 },
    "categories": { "total": 25,    "sent": 25 },
    "customers":  { "total": 2000,  "sent": 2000 },
    "orders":     { "total": 10000, "sent": 4200 },
    "refunds":    { "total": 61,    "sent": 0 }
  },
  "reconciliation": {                           // calculado en WooCommerce sobre el mismo rango de fechas
    "currency": "COP",
    "generated_at": "2026-11-18T10:00:00Z",
    "orders_by_status": { "completed": { "count": 8120, "total": "1532000000.00" }, "processing": { "count": 950, "total": "..." } },
    "refunds": { "count": 61, "total": "..." }
  },
  "error": null
}
```

El hub compara `reconciliation` con su tabla `orders` (por estado: número de pedidos y suma de `total`) y muestra la conciliación. Es la prueba del criterio de la Fase 0: **los conteos y la venta total coinciden al 100%**.

**Sin WooCommerce** (un sitio corporativo o de servicios), `entities` solo trae `customers` (los usuarios registrados), `phase` empieza en `customers` y `reconciliation` va en `null`, aunque queden productos o pedidos de un WooCommerce que se quitó (plugin 0.1.5, `connector/CLAUDE.md` §1). Una importación con `failed` se reintenta desde el mismo `from` al actualizar el plugin.

### 5.4 `POST /v1/s/privacy/requests`

Lo llaman los *exporters* y *erasers* de WordPress (`connector/CLAUDE.md` §11) para crear la solicitud equivalente en el hub (`cumplimiento.md` §9):

```json
{ "kind": "access", "email": "ana@ejemplo.com", "wp_request_id": 42 }
```

`kind`: `access` o `delete`. Respuesta `202 {"request_id": "dr_…", "status": "pending", "due_at": "…"}`. El hub busca al contacto por índice ciego y no confirma si existe.

### 5.5 `POST /v1/s/wallet/redeem` (Fase 3)

La **única llamada síncrona** del plugin al hub, y la inicia la persona: el botón «Usar saldo» del checkout (M13). Va firmada (§2) y tiene un *timeout* de 3 s; si el hub no responde, el checkout sigue igual y muestra «No pudimos usar tu saldo ahora».

```json
{ "customer_ref": "wc:77", "cart_total": "270000.00", "currency": "COP", "cart_token": "a3f9c2e1b7d84f0e9c1a2b3c4d5e6f70" }
```

- **`cart_total`:** lo que un cupón puede rebajar: los productos después de los otros cupones, **sin envío** (plugin 0.1.25; antes iba con envío), y con impuestos solo si la tienda muestra los precios con impuestos. Al pagarse el pedido, el hub confirma lo que el cupón rebajó de verdad (`order.coupon_discounts`) y devuelve el resto al saldo.

- **`cart_token`:** el token de carrito del plugin (hexadecimal, el mismo de `order.cart_token`), opcional. El mismo carrito que lo pide otra vez recibe el mismo cupón.
- **Respuesta `200`:** `{"coupon": {"code": "SALDO-7K2Q9XAB", "amount": "35000.00", "expires_at": "2026-11-19T15:04:05+00:00"}, "balance": "35000.00"}`. El hub crea un cupón de un solo uso (`coupon.create`, `source_type: wallet`) por `min(saldo, cart_total)` y lo deja como débito **pendiente**. El cupón **ya existe en el sitio** cuando el hub responde (el `coupon.create` corre dentro de la misma llamada), así que el plugin solo lo aplica al carrito.
- **Respuesta `409`:** `{"ok": false, "error": {"code": "no_balance" | "busy" | "currency_mismatch"}}`: sin saldo, otro canje del mismo cliente en curso, o un carrito en otra moneda que no se puede convertir. El plugin muestra un mensaje distinto para cada uno.
- **`422 invalid_args`** con datos incompletos y **`502 coupon_failed`** si el sitio no pudo crear el cupón (el saldo no se toca).
- **Con otros cupones (plugin 0.1.27):** el saldo es dinero del cliente, así que se suma a los cupones que creó Imagina Growth aunque sean de uso individual, en cualquier orden. Los de uso individual del dueño se respetan: el plugin lo dice **antes** de llamar al hub («El cupón X no se puede juntar con otros…») y no aparta nada.
- **Si el cupón no entra al carrito (hub 0.78.0, plugin 0.1.27):** el plugin lo apaga en la tienda y avisa con `POST /v1/s/wallet/release` (firmada, 3 s), que devuelve el saldo en esa misma llamada en vez de esperar 24 horas. No lo hace si un pedido ya tiene el cupón.
  - `{"code": "SALDO-7K2Q9XAB"}` (el cupón **ya está apagado** en la tienda) → `200 {"ok": true, "released": true}`; `409 {"error": {"code": "in_use" | "busy"}}` si un pedido lo usa o hay otro canje en curso; `404 not_found`.
  - `{"customer_ref": "wc:77", "cart_token": "…"}` (el plugin no alcanzó a recibir la respuesta de `redeem`; lo manda a los 5 minutos si no hubo otro clic) → `202 {"ok": true, "released": false}`: el hub busca el cupón de ese carrito, lo apaga con `coupon.disable` y devuelve el saldo.
  - `422 invalid_args` sin ninguna de las dos formas. Repetirlo no devuelve dos veces. Con `busy`, `401`, `429`, `5xx` o sin respuesta el plugin reintenta (1, 5, 30 min, 2 h y 6 h); con un hub anterior (`404`) no insiste y el saldo vuelve a las 24 horas, como antes.
- **Confirmación:** el débito se confirma cuando llega un `order.paid` que usa ese cupón. Se devuelve el saldo si el pedido se cancela o reembolsa, o si el cupón vence sin usarse (24 h).

## 6. Comandos del hub al sitio

`POST {rest_url}commands` (`/wp-json/imagina-growth/v1/commands`, o `/index.php?rest_route=/imagina-growth/v1/commands`
sin enlaces permanentes), firmado con §2 (sin `X-IGR-Site`): en v2 si el plugin informó la 0.1.4 o más nueva, con la
ruta y la consulta de esa URL y el mismo nonce del cuerpo; en v1 si no. El plugin verifica la v2 contra el
`REQUEST_URI` con el que llegó la petición y contra su `rest_url()` (el que informó al conectar; sirve si un proxy
reescribe la ruta). El hub solo manda comandos por https: una dirección `http://` de un sitio público se sube a https
antes de firmar (en local y pruebas se permite http). La rotación del secreto va por ese mismo camino.

```json
{ "command": "site.diagnostics", "args": {}, "request_id": "01JD...", "nonce": "b7e2...", "issued_at": "2026-11-18T10:00:00Z" }
```

- **Respondió un firewall y no el plugin (0.85.0):** un 403, 406 o 429 sin `error.code`, el reto de Cloudflare o la página de Wordfence, aunque
  responda 200. El hub lo anota en `sites.alerts.blocked` con el firewall y la IP con la que llegó, y la salud del sitio dice qué permitir
  (`requests_blocked`). La primera orden que pasa lo borra. Un 403 con `error.code` es del plugin y no cuenta como bloqueo.
- El plugin rechaza un `nonce` ya visto en los últimos 10 minutos, el del cuerpo o el de la firma v2
  (`409 {"ok":false,"error":{"code":"replay"}}`). Desde el plugin 0.1.23 (auditoría G10) el nonce se reserva de forma
  atómica (`INSERT IGNORE` en `wp_options`, o `wp_cache_add` con caché de objetos): de dos copias que llegan a la vez,
  solo una pasa.
- Idempotencia: la respuesta se guarda 24 h por `request_id`; si se repite, devuelve la misma respuesta sin ejecutar otra vez.
  Mientras un `request_id` se ejecuta, otra copia con otro nonce recibe `409 {"ok":false,"error":{"code":"in_progress"}}`
  (plugin 0.1.23; el hub nunca repite un `request_id`, así que no lo ve en uso normal).
- Respuesta: `200 {"ok": true, "data": {...}}` o `{"ok": false, "error": {"code": "...", "message": "..."}}` con 4xx.
- **Topes del sitio (plugin 0.1.23, auditoría G5):** el dueño puede apagar comandos con la constante
  `IGR_DISABLED_COMMANDS` en `wp-config.php` (lista separada por comas, p. ej. `'order.mark_paid,coupon.create'`) o el
  filtro `igr_disabled_commands`; esos comandos responden `403 {"ok":false,"error":{"code":"command_disabled"}}` sin
  ejecutarse (queda un aviso en el registro de Diagnóstico y la lista sale en `site.diagnostics` como
  `disabled_cmds`). El hub no los reintenta y, en los pedidos desde el chat, el aviso al equipo dice que la tienda apagó
  esa acción. Cada nota de pedido que deja un comando guarda su `request_id` en la meta `igr_request_id` del comentario
  (el texto de la nota no cambia) y cada cupón de `coupon.create`, en la meta `igr_request_id` del cupón.

| Comando (Fase 0) | `args` | `data` |
|---|---|---|
| `site.diagnostics` | — | versiones, capacidades, conexión (desde la 0.1.30 con `address`: `ok`, `pending` o `copy`, §4.3, y `environment`, vacío en producción), outbox (`pending`, `sending`, `dead`, el más antiguo), Action Scheduler (atrasadas), últimos errores enmascarados, estado del backfill |
| `catalog.resync` | — | `{"queued": true}` |
| `config.refresh` (0.75.0, plugin 0.1.25) | — | `{"refreshed": bool}`: vuelve a pedir `/v1/s/config` ya, cuando cambia algo de esa configuración (0.75.0: qué cuenta como venta; 0.78.0: todo lo demás, `igr:sites:push-config`). Con `refreshed: false` el hub reintenta. Un plugin anterior responde `unknown_command` y toma el cambio en su revisión diaria |
| `outbox.retry` (0.84.0, plugin 0.1.30) | — | `{"retried": n, "pending": n, "dead": n}`: vuelve a poner en la cola los datos que no se pudieron enviar (los `dead`, que siguen guardados 30 días en el sitio) y adelanta el envío. Lo pide una persona desde la salud del sitio («Volver a enviarlos»); reimportar el historial no servía, porque no trae formularios ni suscripciones. A un plugin anterior no se le manda: el panel dice dónde está el botón en WordPress |
| `backfill.start` | `{"from": "YYYY-MM-DD"?, "restart": bool}` | `{"queued": true}` |
| `secret.rotate` | `{"secret_box": "…"}` (plugin 0.1.23+) o `{"secret": "sk_..."}` (anteriores) | `{"rotated": true}`. El plugin guarda el nuevo como actual y el anterior 24 h. El hub firma este comando con el secreto **anterior**. Desde la 0.67.0 (auditoría G3): el secreto nuevo va cifrado en `secret_box` = base64url sin relleno de `nonce (24 bytes) ‖ crypto_secretbox(secreto, nonce, HKDF-SHA256(secreto que firma, 32, info "igr-secret-rotate-v1"))` (vectores en `hub/tests/fixtures/signature/secret-box.json`); el plugin 0.1.23 sigue aceptando `secret` de un hub anterior. Mientras el anterior siga vigente, otra rotación devuelve `409 rotation_in_progress`, salvo que repita el mismo secreto (el hub reintenta con el mismo si no supo la respuesta: `200` sin cambios). El hub guarda el secreto nuevo antes de enviarlo (`pending_secret`) y, mientras no sabe si el sitio lo aplicó, acepta también ese en lo que firma el sitio |

| Comando (Fase 2) | `args` | `data` |
|---|---|---|
| `coupon.create` | `{"code": "VUELVE-7K2Q", "kind": "percent\|fixed_cart\|fixed_product\|free_shipping", "amount": "10.00", "expires_at": "YYYY-MM-DD"?, "usage_limit": 1, "email_restrictions": ["ana@…"]?, "individual_use": true, "minimum_amount": "100000.00"?, "product_ids": ["88"]?, "category_ids": ["12"]?, "free_shipping": false, "first_purchase_only": true?, "description": "Flujo «Carrito abandonado»"}`. `first_purchase_only` (0.78.0, plugin 0.1.27; solo viaja en `true`): la tienda rechaza el cupón si la cuenta o el correo de facturación ya tiene otro pedido pagado; un plugin anterior lo ignora | `{"coupon_id": "991", "code": "VUELVE-7K2Q"}`. Si el código ya existe con los mismos datos, devuelve el mismo (idempotente); si existe distinto o es un cupón del dueño, `409 coupon_exists`. Vale hasta el final del día de `expires_at` en la hora de la tienda (el hub guarda ese mismo instante en `coupons_issued.expires_at`, 0.85.0), con `usage_limit_per_user = 1`. `free_shipping` se guarda como `fixed_cart` de monto 0 con envío gratis. Desde el plugin 0.1.23 (G5), un cupón `percent` de varios usos (`usage_limit` > 1) sin `email_restrictions` (el de un afiliado) no pasa del 50 % (`IGR_MAX_SHARED_COUPON_PERCENT` o el filtro `igr_max_shared_coupon_percent` lo cambian): `422 invalid_args`. Los de un solo uso o con el correo del cliente no tienen ese tope |
| `coupon.disable` | `{"code": "VUELVE-7K2Q"}` | `{"disabled": true}` (queda en borrador). Solo los que creó Imagina Growth: con uno del dueño, `409 coupon_not_managed` |
| `order.add_note` | `{"order_id": "1234", "note": "Pedido recuperado por Imagina Growth", "customer_note": false}` | `{"note_id": "77"}` |
| `product.lookup` | `{"ids": ["88"]?, "search": "pintura"?, "limit": 10}` | `{"products": [{"id", "name", "sku", "price", "regular_price", "sale_price", "stock_status", "stock_qty", "url", "image", "needs_shipping", "variations": []}]}` con stock y precio **en vivo**. `needs_shipping` (0.75.0, plugin 0.1.25; también en cada variación): si se envía. El hub solo usa `order.create_payment_link` cuando todo dice `false`; sin el dato, lo trata como físico. Desde la 0.95.0, si los productos de esa web salen del archivo de la tienda, contesta el hub (`Feed\Support\FeedLookup`) sin llamar a nadie: la misma forma, más `currency` en cada producto, `url` en cada variación y `as_of` (de cuándo es el dato); `stock_status` en `null` es «no se sabe» |
| `order.status` | `{"number": "1234", "email": "…"? , "phone": "…"?}` (debe coincidir uno) | `{"status", "status_label", "total", "currency", "created_at", "tracking"?}`. Desde el plugin 0.1.17, `tracking` trae las guías de cualquiera de los plugins de seguimiento que lee el connector (`[{provider, number, url, status}]`, hasta 5; antes, solo WooCommerce Shipment Tracking). Si no coincide, responde igual que un pedido inexistente: `404 not_found`. Sin correo ni teléfono, `422 invalid_args` |

El resto de comandos de `connector/CLAUDE.md` §8 se agregan en su fase.

| Comando (Fase 3) | `args` | `data` |
|---|---|---|
| `review.publish` | `{"review_id": "rv_…", "product_id": "88", "rating": 5, "title": "…"?, "body": "…", "author_name": "Ana R.", "author_email": "…"?, "verified": true, "media": [{"url": "https://…", "type": "image\|video", "thumb": "…"?}], "created_at": "…", "order_id": "1234"?}` | `{"comment_id": "551"}`. Crea la reseña nativa (comentario `review` aprobado, meta `rating`, `verified`, `igr_review_id` y `igr_media`). Idempotente por `review_id` |
| `review.reply` | `{"comment_id": "551", "body": "…", "author_name": "Pinturas La 14"}` | `{"comment_id": "552"}` (respuesta del dueño como comentario hijo). Con `"reply_id": "552"` cambia la que ya está y, sin `body`, la quita (`comment_id: null`): solo con el plugin 0.1.27 o posterior (`PluginRelease::REVIEW_REPLY_EDIT`); con uno anterior el hub no lo manda y la reseña dice que hay que actualizarlo |
| `review.unpublish` | `{"comment_id": "551"}` | `{"ok": true}` (la deja pendiente; la moderación la rechazó después de publicada) |
| `customer.set_tier` | `{"customer_ref": "wc:77", "tier_key": "tr_plata", "tier_name": "Plata", "role": "cliente_plata"?}` | `{"ok": true}`. Guarda la meta `igr_tier` y, si viene `role`, se lo agrega al usuario sin quitarle sus otros roles; el rol anterior de un nivel lo quita. Sin `tier_key` borra el nivel y su rol: el hub lo manda así cuando la persona se queda sin ninguno (0.78.0). Nunca asigna roles del sistema ni uno que dé más que `read`: `422 role_not_allowed`. Desde el plugin 0.1.23 (auditoría G15): si `role` ya existe (de un plugin de precios o de una versión anterior) se usa tal cual; si no existe, se crea solo con `read`, con el nombre visible del nivel y con el prefijo `igr_` (`cliente_plata` → `igr_cliente_plata`; uno que ya empieza por `igr_` no cambia), para que otro plugin que se instale después no le agregue permisos a un rol con su nombre. Como mucho 20 roles creados por el plugin (anotados en `igr_roles` y borrados al desinstalar); el 21 responde `422 role_not_allowed` |

| Comando (envío en el enlace de pago, plugin 0.1.28, hub 0.80.0) | `args` | `data` |
|---|---|---|
| `shipping.quote` | `{"items": [{"product_id", "variation_id"?, "qty"}], "address"?: {"country"?, "state"?, "city"?, "postcode"?, "address_1"?, "address_2"?}}` | `{"needs_shipping", "currency", "country", "state", "countries": [{"code", "name"}], "states": [{"code", "name"}], "fields": {"state"?, "city"?, "postcode"?: {"label", "required"}}, "missing": ["state"], "rates": [{"id", "label", "cost", "total"}]}`. Las calcula el carrito de WooCommerce en memoria (zonas, transportadoras, envío gratis, impuestos), sin sesión, sin pedido y sin eventos. `cost` va con impuestos y `total` es el del pedido completo |
| `order.create_payment_link` con envío | además de `items`, `billing`, `customer_ref` y `coupon`: `"shipping": {"address": {…}, "rate_id": "flat_rate:3", "total": "162000.00"}` | además de `order_id`, `number`, `url`, `total` y `currency`: `items_total`, `shipping_total` y `shipping_label`. Se vuelve a calcular: `409 shipping_unavailable` si esa tarifa ya no está, `409 total_changed` si el total no es el que se vio (más de 1), `409 multiple_packages` si la tienda reparte el pedido en varios envíos, `422 invalid_args` sin dirección completa; en todos, sin crear el pedido |

Un plugin anterior ignora `shipping` y crearía el pedido sin cobrarlo: el hub solo lo manda desde `PluginRelease::SHIPPING_QUOTE`.

| Comando (plugin 0.1.11, hub 0.32.0) | `args` | `data` |
|---|---|---|
| `order.mark_paid` | `{"order_id": "1234", "note": "Pago confirmado desde el chat por Laura · comprobante: $ 85.000 · Bancolombia · ref. M123", "transaction_id": "…"?}` | `{"order_id": "1234", "number": "1234", "status": "processing", "status_label": "Procesando", "paid_at": "2026-12-10T15:00:00+00:00", "already": false}`. «Confirmar pago» desde el chat (revisión de módulos C4): solo un pedido `on-hold` o `pending` de ese sitio pasa por `payment_complete()` (el estado que WooCommerce da a un pago: `processing`, o `completed` si todo es virtual y descargable), con la nota privada (hasta 2.000 caracteres) y la meta `igr_paid_from_chat`. Idempotente: un pedido ya pagado responde `already: true` sin cambiar nada ni repetir la nota; **nunca** mueve atrás un pedido pagado. Otro estado (cancelado, fallido, reembolsado, borrador): `409 not_payable` con el estado en palabras; no existe: `404 not_found`; sin WooCommerce: `409 woocommerce_missing`; si WooCommerce no lo guarda: `500 save_failed`. El `order.paid` sale por el outbox como cualquier pago. El hub solo lo manda a sitios con el plugin `PluginRelease::CHAT_PAYMENTS` (0.1.11) o más nuevo |

| Comando (plugin 0.1.15, hub 0.45.0) | `args` | `data` |
|---|---|---|
| `privacy.erase_local` | `{"emails": ["ana@correo.co"]?, "phones": ["+573001234567"]?, "customer_refs": ["wc:77"]?}` (hasta 10 de cada uno; al menos uno) | `{"outbox_removed": 2, "customers_cleared": 1}`. El último paso del borrado de una persona (cumplimiento.md §9): borra del outbox los eventos que aún no salieron y mencionan ese correo o ese teléfono, y quita el nivel VIP que el hub le puso a esa cuenta (como `customer.set_tier` sin `tier_key`). No toca pedidos, cuentas ni datos de WooCommerce, que son del negocio. Idempotente. Sin nada válido: `422 invalid_args`. El hub lo manda cifrado en la cola (`EraseSiteLocalData`, 5 intentos con espera creciente) y solo a sitios activos con el plugin `PluginRelease::ERASE_LOCAL` (0.1.15) o más nuevo |

| Comando (plugin 0.1.16, hub 0.48.0) | `args` | `data` |
|---|---|---|
| `order.prepay_offer` | `{"order_id": "1234", "discount_type": "percent\|fixed\|none", "discount_value": "5"?, "label": "Descuento por pago anticipado"?, "note": "…"?}`. `discount_value` es obligatorio salvo con `none`: `percent` mayor que 0 y hasta 30 (sobre el total del pedido; en una moneda sin decimales se redondea a la unidad), `fixed` mayor que 0 y menor que el total. `label` hasta 80 caracteres, `note` hasta 500 | `{"order_id": "1234", "number": "1234", "status": "pending", "url": "https://tienda.co/finalizar-compra/order-pay/1234/?pay_for_order=true&key=wc_order_…", "total": "296400.00", "discount": "15600.00", "currency": "COP", "already": false}`. «Paga ahora y ahorra»: un pedido contraentrega (`cod` o los `cod_gateways` del hub, ampliable con el filtro `igr_cod_payment_methods`) pasa a «Pendiente de pago» sin método de pago, con el descuento como un cargo negativo sin impuestos (`WC_Order_Item_Fee`, salvo `none`) y `calculate_totals( false )` (sin recalcular impuestos). **El stock no vuelve al inventario** (se quita un momento `wc_maybe_increase_stock_levels` de `woocommerce_order_status_pending`); al pagar o al revertir, WooCommerce ve que ya estaba descontado. La meta `igr_prepay` (JSON) guarda el estado, el método y su título, el cargo, el descuento y la hora; la fecha de pago se borra (y se guarda) para que diga cuándo pagó de verdad. Nota privada con el enlace. Mientras la oferta está abierta, la página de pago de ese pedido no ofrece la contraentrega (`woocommerce_available_payment_gateways`) y WooCommerce no lo cancela por «pedido sin pagar» al vencer la reserva del stock (`woocommerce_cancel_unpaid_order`); al pagarse, la oferta queda cerrada con `paid_at`. Con la oferta abierta y el pedido aún por pagar (`pending` o `failed`), la misma respuesta con `already: true` sin repetir nada. Errores: no es contraentrega `409 not_cod`; ya se cobró `409 paid` (en la contraentrega cuentan `order.mark_paid`, una transacción registrada o un estado cobrado del hub, no la fecha de pago, que WooCommerce puede poner sin cobro); regla común (abajo); argumentos `422 invalid_args`; no existe `404 not_found`; sin WooCommerce `409 woocommerce_missing` |
| `order.prepay_revert` | `{"order_id": "1234"}` | `{"order_id": "1234", "number": "1234", "status": "processing", "total": "312000.00", "reverted": true, "already_paid": false}`. El cliente sigue con la contraentrega: con el pedido aún `pending` quita el cargo, le devuelve el método y su título, lo regresa a su estado anterior (el stock no se descuenta otra vez) con su fecha de pago de antes, `calculate_totals( false )`, nota privada y la oferta cerrada con `reverted_at`; WooCommerce no repite los correos de «pedido nuevo», «procesando» ni «en espera». Ya pagado: `already_paid: true` sin tocarlo. En otro estado (cancelado, fallido): cierra la oferta y responde el estado con `reverted: false`, sin cambiar nada. Sin una oferta abierta (nunca la tuvo o ya se revirtió): `409 not_open` |
| `order.cancel` | `{"order_id": "1234", "reason": "Ya no lo necesita"?}` (`reason` hasta 200) | `{"order_id": "1234", "number": "1234", "status": "cancelled", "status_label": "Cancelado", "already": false}`. `update_status( 'cancelled', nota )`: WooCommerce devuelve el stock y manda sus correos como siempre. Ya cancelado: `already: true` sin otra nota. Pagado (fuera de la contraentrega, con fecha de pago; en la contraentrega, cobrado como arriba): `409 paid` («ya está pagado: cancélalo y devuelve el dinero desde WooCommerce»). Regla común |
| `order.update_address` | `{"order_id": "1234", "address": {"address_1": "Carrera 23 # 65-10", "address_2": "Apto 301"?, "city": "Manizales", "state": "CO-CAL"?, "postcode": "170001"?, "country": "CO"?, "first_name": "Ana"?, "last_name": "Ruiz"?, "phone": "300 765 4321"?}, "note": "…"?}`. `address_1` (hasta 200) y `city` (hasta 100) obligatorios; `postcode` hasta 20, `country` de 2 letras (un país de WooCommerce), `phone` hasta 30; todo saneado. `state` acepta el código o el nombre («Caldas», sin importar tildes) y se guarda el código | `{"order_id": "1234", "number": "1234", "address": "Carrera 23 # 65-10, Apto 301, Manizales, Caldas", "changed": true}`. Cambia la dirección de **envío** (la de facturación no se toca). Lo que no viene se conserva, salvo `address_2` y `postcode`, que eran de la dirección anterior; sin nombre ni país de envío toma los de facturación. Nota privada con la dirección anterior y «El costo del envío no se recalculó». La misma dirección: `changed: false` sin nota. Regla común |

**Regla común de los cuatro** (`Commands\OrderGuard`, `Support\Shipping`): solo se cambian pedidos `pending`, `on-hold` o
`processing` que no se despacharon. Despachado: el estado es `completed` o uno de `igr_shipped_statuses` (por defecto
`completed`, `shipped`, `delivered`, `in-transit`, `partial-shipped`), o el pedido tiene una guía en
`_wc_shipment_tracking_items`, `_aftership_tracking_items`, `_aftership_tracking_number`, `ywot_tracking_code` o
`_tracking_number` (filtro `igr_tracking_meta_keys`; una meta vacía no cuenta) → `409 shipped`. Otro estado → `409 not_allowed`
con el estado en palabras (`wc_get_order_status_name`). Todo con la API de `WC_Order` (HPOS). El hub manda estos comandos
siempre después de que el cliente confirmó en el chat, y solo a sitios con el plugin `PluginRelease::ORDER_ACTIONS` (0.1.16)
o más nuevo; la idempotencia por `request_id` la da el controlador.

`order.add_note` (Fase 2) también lo usa el hub desde la 0.45.0: un pedido pagado que se atribuye a un mensaje, un flujo o una campaña recibe una nota privada («Venta atribuida a Imagina Growth: …»), una sola vez por pedido (`NoteAttributedOrder`).

| Comando (plugin 0.1.19, hub 0.56.0) | `args` | `data` |
|---|---|---|
| `product.qa.set` | `{"product_id": "88", "items": [{"id": "pq_…", "q": "¿Sirve para exteriores?", "a": "Sí, resiste lluvia y sol."}]}`: la lista **completa** de preguntas publicadas del producto, en su orden. `items: []` borra la que había. Hasta 30 elementos; `q` hasta 300 caracteres, `a` hasta 1.000, texto plano; `id` hasta 40 | `{"product_id": "88", "count": 1}`. El plugin la guarda en la meta `_igr_qa` del producto y la muestra en la pestaña «Preguntas frecuentes» de la ficha y con `[igr_preguntas]` (si `onsite.product_qa`, §5.1). Producto que no existe: `404 not_found`; sin WooCommerce: `409 woocommerce_missing`; `args` que no cumplen: `422 invalid_args` |

El hub manda `product.qa.set` con `Reviews\Jobs\SyncProductQaToSite` cada vez que cambia la lista publicada de un producto (publicar, ocultar, editar una publicada, reordenar o borrar): uno por producto (`ShouldBeUniqueUntilProcessing`; varios cambios seguidos se juntan), con 5 reintentos (1, 5, 15, 60 y 180 minutos). Solo a sitios WooCommerce activos con el plugin `PluginRelease::PRODUCT_QA` (0.1.19) o más nuevo; cuando un sitio informa esa versión por primera vez, se le mandan todos los productos con preguntas publicadas. Un `404`, `409` o `422` no se reintenta (queda en el log, sin el texto). Como siempre es la lista completa, repetirlo no cambia nada.

### 6.1 Enlace de carrito restaurable (Fase 2)

El hub arma `https://tienda.co/?igr_cart=<payload>.<firma>` con el formato de los tokens de §7.1: `payload` es base64url de un JSON y la firma es `hex(HMAC-SHA256(secreto_del_sitio, payload))`.

```json
{ "typ": "cart", "site": "st_…", "cart": "crt_…", "items": [{"product_id": "88", "variation_id": null, "qty": 2}], "coupon": "VUELVE-7K2Q", "mode": "replace", "exp": 1795000000 }
```

`typ: "cart"` llega desde el hub 0.67.0 (§7.1); el plugin anterior lo ignora y el plugin 0.1.23 acepta también el enlace sin `typ` de un hub anterior, siempre que traiga `items` y no traiga `ref` ni `order`.

En `template_redirect`, el plugin:
1. Si el navegador pide el enlace como imagen, script, marco o `fetch` (`Sec-Fetch-Dest` presente y distinto de `document`; plugin 0.1.23), redirige al inicio sin tocar el carrito. Verifica la firma con el secreto actual o el anterior, el sitio, el vencimiento y que sea un token de carrito. Si algo falla, o no queda ningún producto, redirige al inicio (`home_url('/')`, conservando `_igr` y `utm_*`) sin error visible y sin tocar el carrito.
2. Vacía el carrito (`replace`) o le suma los ítems (`merge`). Omite los productos que ya no existen o no tienen stock, y limita la cantidad al stock disponible.
   - **La sesión ya tiene otro carrito** (plugin 0.1.23, 0.67.0 G13): si el carrito no está vacío y no viene de este mismo enlace, el plugin **suma** aunque el modo sea `replace`, no cambia la cantidad de lo que ya estaba y **no guarda `restored_from`**. Así, abrir el enlace de otra persona no borra el carrito ni cambia la atribución. Si es la misma persona con su carrito de siempre, el pedido igual llega con su `order.cart_token` y el hub marca el carrito como recuperado.
   - **Producto variable sin `variation_id`** (plugin 0.1.7): usa la opción de los atributos por defecto del producto o, si solo una opción se puede comprar, esa. Si hay varias, no la adivina: lo omite y, si nada más entró al carrito, redirige a la **página del producto** (con `_igr` y `utm_*`) para que la persona elija, en lugar del inicio. Una variación con un atributo «cualquiera» toma el valor por defecto del producto o su primera opción.
3. Aplica el cupón si lo hay.
4. Redirige al checkout (302, sin caché) conservando `_igr` y los `utm_*` de la URL.

El hub manda la opción siempre que la conoce (0.24.2): la bandeja la pide al armar el carrito y el agente con IA la pregunta antes de crear el enlace; con una sola opción disponible, la completa él.

**No hace ninguna llamada al hub** en esa petición, y el nuevo carrito guarda `cart` (el ID del hub) en la sesión para enviarlo como `restored_from` en `cart.updated`.

El pedido que sale de ese checkout lleva `order.cart_token` (v3), con lo que el hub marca el carrito como recuperado.

## 7. Datos en la página (connector → tracker)

**Modo de consentimiento efectivo** (`cumplimiento.md` §3.3): manda `consent.mode`, que se elige en el panel. Con `auto` (por defecto) el plugin decide según el sitio: **estricto** si hay un banner de cookies (la lista está abajo, o el banner propio) e **informado** si no hay ninguno. Con `strict` y sin banner, el plugin muestra el suyo. Con `informed`, `igrConfig.consent` trae analítica aceptada por defecto, aunque haya banner, y se respeta el rechazo; salvo con un banner cuya respuesta no se puede leer, que siempre es estricto (no se sabría quién dijo que no). El hub aplica el mismo criterio a cada evento con su `context.consent.source`: en `auto`, `none` es informado y cualquier banner (o la falta de señal) es estricto.

**Avisos que se reconocen** (0.84.0; los nuevos, desde el plugin 0.1.30). Antes, uno que no estaba en la lista se tomaba por «sin aviso» y se medía también a quien había dicho que no:

| Aviso | `capabilities.cookie_banner` | Cómo se lee la respuesta |
|---|---|---|
| Cookie Notice, GDPR Cookie Compliance (Moove), Borlabs Cookie, iubenda, WP Cookie Consent, CookieYes (también el de antes de la 3.0) | `cookie_notice`, `moove`, `borlabs`, `iubenda`, `wp_cookie_consent`, `cookieyes` | por su cookie, con la fila de patrones de `igrConfig.consentCookies`. Va antes que la WP Consent API, que dice «sí» a todo cuando el aviso no la usa |
| WP Consent API | `wp-consent-api` | `wp_has_consent()` |
| Complianz, Cookiebot | `complianz`, `cookiebot` | por su cookie, que ya conoce el script |
| Real Cookie Banner | `real_cookie_banner` | solo por la WP Consent API. Sin ella no se puede leer: no se mide a nadie, y el plugin (Datos), Consentimiento y la salud del sitio lo dicen |
| El de Imagina Growth | `igr_banner` (0.1.30) | `_igr_consent` |

Otro aviso se le enseña al plugin con el filtro `igr_consent_cookies` (`[nombre, respondió, aceptó analítica, aceptó marketing]`; un patrón que no compila se descarta). Los casos reales están en `connector/tests/fixtures/consent-banners.json` y los corren el plugin y el script, para que lean lo mismo. Los errores del tracker llegan como `custom.tracker_error` en una muestra del 1%.

Nunca dependen del visitante en páginas cacheables (`connector/CLAUDE.md` §9).

| Variable | Dónde | Contenido |
|---|---|---|
| `window.igrConfig` | todas | `{ siteKey: "pk_…", siteId: "st_…", platform: "woocommerce", currency: "COP", endpoint: "<ingest_browser>", consentMode: "strict", consent: {analytics, marketing, source}, consentCookies: [[nombre, respondió, analítica, marketing]], country: "CO", cookieDomain, pingUrl: "/?igr_ping=1", waRef: {enabled, format: "{text} (ref: {token})", numbers: ["573001234567"], widgets}, widgetsUrl: "<hub>/p/pk_…/widgets.json", widgetsJs, pixelsJs, pixels: {meta, tiktok, google}, banner, account: {url, rewards, register, ajax}, pushSw }`. `siteId` y `platform` llenan `source` de cada evento; `consentCookies` (0.1.30) solo viene si el aviso de cookies activo se lee así, y trae solo ese; `country` (0.1.30) es el país de la tienda, para escribir los precios como allá; `widgetsJs`, `pixelsJs` y `banner` son los paquetes que se cargan solo cuando hacen falta. `account` (plugin 0.1.10, solo con «Mis recompensas» encendido y WooCommerce) dice dónde está Mi cuenta (`url`), «Mis recompensas» (`rewards`), si la tienda deja crear cuentas (`register`) y la URL de `admin-ajax.php` (`ajax`) para pedir el token de la sesión (§7.1); `pushSw` (plugin 0.1.20, solo con los avisos del navegador encendidos) es la URL del service worker (§7.2); es igual para todos |
| `window.igrPage` | todas | `{ type: "product", objectId: "88", product: {id, sku, name, price, currency, categories: ["12"], inStock} }` |
| `window.igrUser` | **solo** páginas no cacheables (Mi cuenta, checkout, gracias) con sesión | `{ ref: "wc:77", token }` |
| `window.igrOrder` | página de gracias | `{ eventId, orderId: "1234", value: "282000.00", currency: "COP", paid: true, token }`. El píxel de compra del navegador solo se dispara con `paid: true`; un pedido pendiente (PSE, contraentrega) lo cuenta después el servidor al pagarse |

**Espacios (slots) de la Fase 3** (`connector/CLAUDE.md` §10): el plugin los imprime con su espacio reservado (sin CLS) desde bloques, *shortcodes* y widgets de Elementor, y el tracker los llena:

| `data-igr-slot` | `data-igr-ctx` | Dónde |
|---|---|---|
| `form` | `{"widgetId": "wg_…"}` | formulario incrustado (bloque, *shortcode* `[igr_form id=""]`) |
| `quiz` | `{"widgetId": "wg_…"}` | quiz incrustado (`[igr_quiz id=""]`) |
| `reco` | `{"kind": "para_ti\|bought_together\|recently_viewed\|best_sellers_category\|trending\|complete_cart", "productId"?, "categoryId"?, "limit": 4, "main"?}` | recomendaciones (`[igr_reco type=""]`). `main` (plugin 0.1.12, con `bundle="1"` o el automático de la ficha): `{"id", "name", "price", "image"}` del producto de la ficha, solo si es simple, publicado, comprable y con stock; con él, `bought_together` pinta «Llévalos juntos» |
| `reviews` | `{"productId"?, "layout": "carousel\|gallery\|list\|badge"}` | reseñas (`[igr_reviews]`) |
| `bis` | `{"productId": "88", "kind": "back_in_stock\|price_drop", "options"?: "wait\|any"}` | ficha del producto: agotado (automático) o «Avísame si baja». En otra parte, `[igr_avisame]` y el widget de Elementor «Avísame cuando vuelva» (plugin 0.1.27). `options` (0.1.27, productos con tallas o colores): el navegador espera a que se elija una opción agotada (`wait`) o muestra el del producto y cambia con la opción (`any`), y pide el aviso de esa |
| `points` | `{"productId"?, "price"?, "cartTotal"?}` | ficha y carrito: «Gana N puntos»; en otra parte, `[igr_puntos]` y su widget de Elementor (plugin 0.1.27) |
| `loyalty` | `{}` | Mi cuenta → «Mis recompensas» (usa `igrUser.token`) y `[igr_loyalty]` en cualquier página (0.1.10: el token por `admin-ajax.php`, §7.1; sin sesión, el programa con «Crear mi cuenta» e «Iniciar sesión») |
| `program` | `{}` | la página del programa de puntos (0.1.10, `[igr_program]`, bloque `imagina-growth/program`, widget de Elementor «Programa de recompensas»; reserva 420 px): `/program` con los botones de la cuenta; se recoge si el programa no está activo |
| `banner` | `{"placement": "top\|account"}` | banner personalizado por segmento |
| `wallet` | `{}` | checkout: «Usar saldo» (el clic llama al plugin, que llama a §5.5) y, desde el plugin 0.1.19, el canje de puntos: el slot trae `data-points-ajax` y `data-points-nonce`, el navegador canjea con `POST /p/{clave}/me/redeem` (§8.3) y el plugin solo aplica el cupón (abajo) |
| `quote` | `{"calculatorId": "qc_…"}` | cotizador (Fase 5, `[igr_quote id=""]`, bloque `imagina-growth/quote`, widget de Elementor «Cotizador»; reserva 420 px) |

`data-igr-auto="1"` (plugin 0.1.27) marca los espacios que el plugin puso solo en la ficha: si la página ya tiene a la vista uno puesto a mano para lo mismo, el navegador recoge el automático y no sale dos veces.

`window.igrUser` (§7.1) también se imprime en Mi cuenta → «Mis recompensas» para que el tracker pida los datos del programa.

**Aplicar el cupón de un canje de puntos** (plugin 0.1.19, hub 0.56.0): `POST <data-points-ajax>` (`?wc-ajax=igr_points_apply`, mismo origen, con la cookie de sesión) con `security=<data-points-nonce>&code=<coupon.code>`. Solo con sesión y nonce válido (si no, `403 {"ok": false, "message"}`); **no llama al hub**: aplica al carrito de la sesión un cupón que ya existe y tiene la meta `igr_coupon=1` (lo creó `coupon.create` dentro de `/me/redeem`). `200 {"ok": true, "message": "Listo: aplicamos tu cupón.", "code"}` (también si ya estaba aplicado); un cupón del dueño, uno que no existe o uno que WooCommerce rechaza (el monto mínimo, por ejemplo) responden `422 {"ok": false, "message"}` con el motivo en palabras, y el navegador muestra el código para escribirlo a mano.

**El token en páginas en caché** (plugin 0.1.10, hub 0.30.0): `GET <account.ajax>?action=igr_token` (mismo origen, con la cookie de sesión de WordPress) responde `{"token": "<igrUser.token>"|null}` con `Cache-Control: no-store` y sin llamar al hub. El tracker lo pide una vez por página y solo cuando lo necesita (el botón de recompensas al abrirse, o un slot `loyalty`/`program` sin `igrUser`). El token es el mismo de `igrUser` (1 hora).

`waRef.widgets` es el interruptor de atribución de WhatsApp del plugin: con él, el widget `wa_widget` del hub agrega la referencia corta aunque su número no esté en la lista local `numbers`.

### 7.1 Tokens firmados

`token = <payload> "." <firma>` con `payload = base64url(JSON)` sin relleno y `firma = hex(HMAC-SHA256(secreto_del_sitio, payload))`.

| Token | JSON del payload | Vence |
|---|---|---|
| `igrUser.token` | `{"typ":"user","ref":"wc:77","site":"st_…","exp":<unix>}` | 1 hora |
| `igrOrder.token` | `{"typ":"order","order":"1234","site":"st_…","exp":<unix>}` | 24 horas |
| «Tengo un problema con este pedido» (0.91.0, plugin 0.1.32, §7.3) | `{"typ":"order_help","site":"st_…","order_ref":"1234","customer_ref":"wc:77","exp":<unix>}` | 24 horas |

- **`typ`** (plugin 0.1.23 y hub 0.67.0, G12): dice para qué es el token (`user`, `order` o `cart`, el enlace de §6.1). Quien verifica con un tipo rechaza el token de otro propósito aunque la firma sea buena. Un token sin `typ` (de un plugin o un hub anteriores) se reconoce por su forma: el campo de su tipo (`ref`, `order` o `items`) y ninguno de los otros. El hub ya acepta campos de más, así que un hub anterior sigue leyendo estos tokens.

- El tracker envía `igrUser.token` en un evento `identify` (`properties: {method: "login", token}`); el hub lo verifica (firma con el secreto actual o el anterior durante la rotación, `site` y `exp`) y entonces vincula el `anonymous_id` con el cliente.
- `igrOrder.eventId` es el `event_id` de `order.paid` (o de `order.created` si el pedido aún no se paga): el píxel del navegador lo usa como `eventID` para la deduplicación con la conversión desde el servidor (`eventos.md` §7).
- `igrOrder.token` autoriza la respuesta a la encuesta de la página de gracias (§8).

### 7.2 Avisos del navegador (plugin 0.1.20, hub 0.57.0)

Lo que pone el plugin en la tienda para el push web a compradores. Los endpoints del hub (`/push/subscribe`, `/push/off`, `push_token` en `/watch` y `push` de `widgets.json`) están en §8.3; `onsite.push` y `push` de `/v1/s/config`, en §5.1.

- **Interruptor:** `ps` en `igr_state['trk']['ons']` = `onsite.push` del hub **y** «Avisos del navegador» en la pestaña «En el sitio» del plugin (encendido de fábrica). Un hub anterior no manda `onsite.push` y queda apagado. `push.public_key` de `/v1/s/config` solo se lee para el estado de la pestaña; el navegador recibe la llave en `push.key` de `widgets.json`.
- **Service worker:** `GET /?igr_sw=1` en el dominio de la tienda (`home_url('/?igr_sw=1')`), atendido en `init` con prioridad 0 siempre que el sitio esté conectado (también con `ps` apagado, para los navegadores ya suscritos). `200` con `Content-Type: application/javascript; charset=utf-8`, `Cache-Control: public, max-age=3600`, `X-Content-Type-Options: nosniff` y `X-Robots-Tag: noindex`. El cuerpo es igual para todos:

  ```js
  self.IGR={h:"https://in.growth.imagina.cloud",k:"pk_…"};
  /* assets/igr-push-sw.js */
  ```

  `h` es el origen de `endpoints.ingest_browser` (el mismo de `widgets.json`) y `k`, la clave pública del sitio. La caché de página no lo guarda (`DONOTCACHEPAGE`); sin conexión, la petición sigue como una página normal.
- **Scope `/igr-push/`:** una ruta sin páginas. El service worker nunca controla la tienda (no escucha `fetch`), no choca con otro del sitio (una PWA u OneSignal en `/`) y no toca la caché. Eventos: `push` (siempre muestra un aviso con `{t, b, u, i, m, g, o}`), `notificationclick` (`off` → `POST o`; si no, abre `u`) y `pushsubscriptionchange` (vuelve a suscribir con la misma llave y manda `subscribe` con `source: "prompt"` y `old_endpoint`; el hub actualiza esa suscripción en su lugar).
- **`window.igrConfig.pushSw`:** la URL del service worker, solo con `ps` encendido.
- **`igr-push.js`** (con `ps`, `defer`, después de `igr-tracker`) expone `window.igrPush = {available(source), subscribe(source, text) → Promise<{id, token}|null>}` y pinta la tarjeta del carrito y del pago (`ask.cart`, textos de `prompt`). Pide el permiso solo dentro de un toque de la persona, nunca al cargar, y no hace nada en iPhone o iPad fuera del modo app, con el permiso negado o si `widgets.json` no trae `push` (`tracker/CLAUDE.md` §8).
- **«Avísame en este navegador»** en el formulario del slot `bis` (con `ask.watch`): `subscribe('watch', …)` y `POST watch` con `push_token` en vez de correo o teléfono.

### 7.3 La ayuda y los casos desde la tienda (plugin 0.1.32, hub 0.91.0)

Todo son enlaces y un formulario `GET` a las páginas del hub (`docs/diseno/casos-pqr-ayuda.md` §5 y §6): HTML del servidor igual para todos (compatible con la caché de página), sin JavaScript, sin llamar al hub al pintar y sin depender del tracker. Con el sitio desconectado, en una copia de prueba o con `help` en `null` (§5.1), no se pinta nada.

| Qué | Cómo se pone | A dónde lleva |
|---|---|---|
| **Ayuda** | bloque `imagina-growth/help`, `[igr_ayuda style="search\|button\|link" label="" topics="1\|0" new_tab="0\|1"]` o el widget de Elementor «Ayuda del negocio» | el buscador manda `q` a `/p/{clave}/ayuda`; cada tema, a `/p/{clave}/ayuda/tema/{key}` |
| **Formulario** | bloque `imagina-growth/case-form`, `[igr_pqr style="button\|link" label="" new_tab="0\|1"]` o el widget de Elementor «Peticiones, quejas y reclamos» | `/p/{clave}/pqr` |
| **«Tengo un problema con este pedido»** | casilla `order_help` de «En el sitio», apagada de fábrica; sale en Mi cuenta → Pedidos («Tengo un problema», que nombra el pedido al lector de pantalla) y debajo de la tabla dentro de cada pedido | `/p/{clave}/pqr?tipo=claim&pedido={número}&firma={token}` |
| **Abrir el chat** | cualquier enlace que termine en `#igr-chat` | la página donde está; el chat de la web se abre al llegar, una vez (la dirección queda limpia) |

**La firma del pedido.** El botón solo sale en los pedidos de la cuenta que tiene la sesión abierta (nunca en uno de invitado ni en la página de gracias). `pedido` es el número que ve el cliente; `firma`, el token de §7.1 con `order_ref` (el ID del pedido en WooCommerce, `orders.external_id`) y `customer_ref`, por un día. **El hub nunca cree en `pedido`**: con la firma, `Cases\Support\OrderProof::read($site, $token)` comprueba el secreto del sitio, el `typ`, que no haya vencido y que ese pedido sea de esa persona (por su `customer_ref` o por el contacto que ya tiene esa cuenta), y devuelve el pedido, su número y su contacto. Cambiar el número en la dirección no cambia nada, y sin una firma buena el formulario se abre igual, con el número como un dato escrito a mano y sin enlazarlo. Quien tenga la dirección completa puede abrir un caso de ese pedido durante un día, pero no ve ningún dato de la persona. Los campos se llaman distinto a los de los otros tokens (`ref`, `order`, `items`) a propósito: los demás endpoints aceptan cualquier token bien firmado que traiga el suyo.

**Versiones.** Un plugin anterior ignora `help`; un hub anterior no lo manda y el plugin nuevo no pinta nada. El hub usa `PluginRelease::HELP_PAGE` para decir en el panel qué sitio falta por actualizar y para no ofrecer «Abrir el chat» en una tienda que no sabe abrirlo.

## 8. Endpoints públicos de widgets (tracker → hub)

Sin firma; identifican al sitio por la clave pública. CORS abierto a los dominios del sitio.

### 8.1 `GET /p/{public_key}/widgets.json?page_type=thankyou`

Configuración de los widgets activos para ese tipo de página. Cacheable en CDN 5 minutos (`Cache-Control: public, max-age=300`). En la Fase 1 solo existe la encuesta «¿cómo nos conociste?» en la página de gracias:

```jsonc
{
  "widgets": [{
    "id": "sv_01JD…", "kind": "hdyhau_survey", "slot": "thankyou",
    "title": "Una pregunta rápida", "question": "¿Cómo nos conociste?",
    "options": [ { "key": "instagram", "label": "Instagram" }, { "key": "google", "label": "Google" }, { "key": "recomendacion", "label": "Me lo recomendaron" }, … ],
    "allow_other": true, "other_label": "Otro", "thanks": "¡Gracias por contarnos!"
  }]
}
```

### 8.2 `POST /p/{public_key}/surveys/{survey_id}/answers`

`Content-Type: text/plain;charset=UTF-8` (para `sendBeacon`) con cuerpo JSON:

```json
{ "order_token": "<igrOrder.token>", "answer": "instagram", "other": null, "anonymous_id": "c3b0f4a2-…" }
```

`answer` es la clave de una opción, o `"otro"` (con `other`, texto libre de hasta 300 caracteres) si la encuesta permite «Otro». Respuesta `202 {"ok": true}`. `422` si el token no es válido o la opción no existe; `409` si ese pedido ya respondió. El hub guarda la respuesta, la asocia al pedido y al contacto, llena `contacts.hdyhau` y emite `survey.answered`.

### 8.3 Fase 3: captación, fidelización, reseñas y comercio en el sitio

Todos van sin firma, identifican al sitio por la clave pública y aceptan CORS de los dominios del sitio. Los `POST` usan `Content-Type: text/plain;charset=UTF-8` con cuerpo JSON (§8.2), tienen límite por IP con hash y por `anonymous_id` (`429`), y **nunca devuelven datos personales** salvo con un `igrUser.token` válido.

Errores comunes: `404` con una clave pública desconocida o un sitio desconectado; `429` con `{"error": "rate_limited"}` (o `{"ok": false, "error": …}`). La forma exacta de cada respuesta la fija la prueba de contrato `hub/tests/Contract/PublicEndpointsContractTest.php`, y el hub simulado del plugin (`connector/tests/fixtures/mock-hub.php`) responde igual.

#### `GET /p/{public_key}/widgets.json?page_type=&path=` (amplía §8.1)
Público, en caché de CDN 5 min, y el mismo para todos los visitantes. Trae los widgets activos para ese tipo de página y ruta (filtrados también en el hub; nunca en el checkout), la encuesta de la Fase 1 en la página de gracias y los textos legales vigentes:

```jsonc
{ "widgets": [{
    "id": "wg_01JD…",                               // wg_ + ULID
    "kind": "popup|embedded_form|bar|spin_wheel|teaser|two_step|quiz|wa_widget|referral_welcome|store_bar|sticky_buy|cart_suggest|popularity",
    "slot": null,                                   // "form" (embedded_form) o "quiz" (quiz incrustado); null = flotante
    "priority": 100,
    "gives_coupon": true,
    "variants": [{ "key": "a", "weight": 50, "design": {…}, "content": {…} }, { "key": "b", … }],
    "design": {…}, "content": {…},                  // los de la primera variante
    "targeting": {
      "trigger": { "type": "exit_intent|time|scroll|immediate|click", "value": 8 },   // click: value = selector CSS o null
      "pages": { "include": ["/", "/tienda/*"], "exclude": ["/carrito*"] }, "page_types": ["home", "product"],
      "devices": ["mobile", "desktop"], "new_visitors": null, "utm": { "source": "instagram" }, "referral": false,
      "countries": ["CO"], "cities": ["cali", "medellin"], "segments": ["sg_…"], "cart_value_min": "100000.00",   // cities desde la 0.55.0
      "hide_for_subscribers": true, "frequency": { "max_views": 2, "cooldown_days": 7 }
    },
    "quiz": { "questions": [{ "id": "q1", "text": "…", "options": [{ "key": "a", "label": "…", "next": "q2", "image": "https://…" }] }] },   // solo quiz; image desde la 0.34.0
    "wa": { "number": "573001234567", "text": "Hola, quiero información", "position": "right",                    // solo wa_widget
            "bg": "#13803A", "fg": "#FFFFFF", "hours": { "tz": "America/Bogota", "days": [1,2,3,4,5,6], "start": 480, "end": 1080,
            "week": [[480,1080],[480,1080],[480,1080],[480,1080],[480,1080],[540,780],null], "off": ["2026-12-08"], "open": "Te respondemos en minutos", "closed": ["Te respondemos hoy a las 8:00", "…mañana…", "…el {d}…"] },
            "product": "Hola, me interesa {producto}: {url}",
            "call": { "url": "https://wa.me/call/573001234567", "label": "Llamar por WhatsApp" } | null }      // call desde la 0.36.0
  }],
  "consents": [{ "channel": "whatsapp", "label": "Quiero recibir ofertas por WhatsApp…", "version": "v3" },
               { "channel": "email", "label": "…", "version": "v2" }] }
```

- **Según lo que puede cada web** (0.95.0, `WidgetSites`, `docs/diseno/en-cualquier-web.md` §3): el hub no manda lo que ahí no puede funcionar, y el navegador no se entera. Con el plugin nada cambia: manda su versión, como siempre. En una web con la línea de código (§8.5) salen el chat, el botón de WhatsApp, formularios, popups, barras, ruleta y quiz; no salen `store_bar`, `sticky_buy`, `cart_suggest` ni `popularity` (necesitan los pedidos), `referral_welcome` (los referidos), ni `push`, `rewards` y `referral` de primer nivel. Un widget que **promete un cupón** solo sale donde alguien lo puede crear (`CouponStore`): en la propia web, o en la tienda del negocio si la web es una página que no vende; en una tienda de otra plataforma no sale, porque un cupón de otra tienda ahí no sirve.
- **`design`:** `layout` (`center`, `corner` o `fullscreen` en los popups; `null` si no es popup), `position` (el borde o lado: `top`/`bottom` en la barra, `left`/`right` en el teaser, el botón de WhatsApp y la esquina), `display` (solo quiz: `popup` o `embedded`), colores planos `bg`, `text`, `accent` y `accent_text` (`#RRGGBB`; desde la 0.26.1 `text` y `accent_text` llegan legibles sobre `bg` y `accent`, contraste de 4,5:1: si el tema no lo cumple, el hub manda casi negro o blanco, `ReadableColor`), `image` (URL o `null`) e `image_layout` (`text_only`, `image_top` o `image_left`). Desde la 0.34.0 (revisión de módulos W11, plugin 0.1.12), con un estilo de diseño elegido, `vars`: un mapa de variables CSS (`--r` radio del cuadro, `--br` del botón, `--ir` de los campos, `--sh` sombra, `--bt` franja de arriba, `--tt` mayúsculas del botón, `--fw` grosor del botón) con valores fijos del hub (`WidgetSchema::styleVars`); el navegador solo copia las que empiezan con `--` al estilo del cuadro y la hoja de los formularios las lee con su valor de siempre por defecto. Sin estilo (el clásico) la llave no va. `image` puede ser una imagen subida al hub (`/p/wi/{widget}/{nombre}`). Desde la 0.59.0 (plugin 0.1.21) `vars` sale de `WidgetSchema::lookVars` (el estilo más los ajustes finos de `design.look`) y puede sumar `--ov` (fondo de la página detrás del diálogo), `--w` y `--wi` (ancho máximo del cuadro, sin y con imagen al lado), `--ff` (familia de letra) y `--ta` (alineación del título): un plugin anterior los ignora. `targeting.hours` (días y horas) no va en `widgets.json`: el hub solo publica el widget dentro de su franja.
- **`content`:** `title`, `body`, `fields` (`[{key, type, required, label}]` con `key` en `email`, `phone`, `first_name`, `last_name`; `type` `email`, `tel` o `text`), `consents` (`[{channel, label, version}]`: las casillas del widget con el texto legal vigente, sin marcar), `cta`, `success` (puede llevar `{{codigo}}` y `{{premio}}`; el hub ya lo resuelve en `message`) y `footer` (letra pequeña debajo del formulario). Según el tipo:
  - `two_step`: `steps` (2 pasos, cada uno con `title`, `body`, `fields`, `consents` (la de correo con el correo; las de WhatsApp y SMS con el celular), `cta` y `success`; el segundo trae `no`, el botón para saltárselo, que muestra el resultado del primero).
  - `spin_wheel`: `slices` (`[{key, label}]`, **sin probabilidades**) y `lose`.
  - `bar`: `url` (sin campos, el botón lleva ahí). `teaser`: `teaser` (texto de la pestaña).
  - `quiz`: `start` y `contact_optional` (con `true`, los campos llegan con `required: false` y la persona puede ver su resultado sin dejar datos). Desde la 0.34.0 (revisión de módulos W12) cada opción de `quiz.questions[].options` puede traer `image` (https o la imagen subida al hub, `/p/wi/…`; sin foto no viene la llave): con alguna foto en la pregunta, el plugin 0.1.12 pinta las respuestas como tarjetas con su foto; uno anterior la ignora y muestra la lista de siempre.
  - **Popup al nivel de Privy** (0.30.0, plugin 0.1.10): `decline` en `popup`, `two_step`, `referral_welcome`, `spin_wheel` y `teaser` (el texto de «No, gracias», que cierra como la X y respeta la frecuencia; vacío = sin el enlace; un widget guardado antes lo recibe con su valor de fábrica) y `claim` en `popup`, `teaser` y `spin_wheel` (`{"number": "573000000000", "label": "Recíbelo por WhatsApp", "text": "Hola, quiero mi cupón"}`: solo si el widget da cupón o premio, el comerciante lo dejó encendido y el espacio de trabajo tiene un WhatsApp conectado, el que recibe los mensajes en el hub; `number` en dígitos). La configuración interna (`whatsapp_claim`) nunca viaja.
- **`consents` de primer nivel:** los textos vigentes de cada canal con la misma forma que las casillas de los widgets. Los usan los formularios que no son widgets, como «avísame» (M16).
- **`theme` de primer nivel** (0.30.0, opcional): `{"accent": "#7A1F1F", "accent_text": "#FFFFFF"}`, el color de la marca del negocio y el texto que se lee encima (4,5:1). Solo viene si el negocio tiene color de marca. Lo usan los espacios de la tienda (`reco`, `bis`, `banner` y `loyalty`) para sus botones, enlaces y el banner de estilo `brand`; sin él, el navegador toma el color del tema del sitio.
- **`rewards` de primer nivel** (0.30.0, opcional): `{"position": "left|right", "label": "Mis recompensas", "currency_name": "Puntos Pintor"}`, el botón flotante de recompensas. Solo viene con el programa de puntos activo y el botón encendido en el panel. Con el plugin 0.1.10 el navegador lo pinta en todas las páginas (salvo el checkout) y abre un panel con «Mis recompensas» (con sesión) o el programa con «Crear cuenta» e «Iniciar sesión» (sin ella).
- **`referral` de primer nivel** (0.34.0, revisión de módulos W7, opcional): `{"friend_reward": "10% en su primera compra", "referrer_reward": "$ 20.000 de saldo a favor"}`, solo en la página de gracias (`page_type=thankyou`), con el programa de referidos activo y «Invitar a referir en la página de gracias» encendido (`rules.invite_on_thanks`, de fábrica). Es igual para todos: el enlace de la persona lo pide el navegador con el token del pedido (`GET /p/{public_key}/referral/order`, §8.3). Con el plugin 0.1.12 el paquete de la encuesta (`igr-w-survey.js`) pinta «¿Le cuentas a un amigo?» en el slot `thankyou`, con o sin encuesta; con uno anterior no sale.
- **`push` de primer nivel** (0.57.0, plugin 0.1.20, opcional; modulos.md M07): `{"key": "<llave pública VAPID del sitio>", "ask": {"cart": true, "watch": true}, "prompt": {"title": "¿Te avisamos?", "body": "…", "accept": "Sí, avísame", "dismiss": "Ahora no"}, "subscribe": "<ingesta>/p/{public_key}/push/subscribe"}`. Viene en **todos** los tipos de página (también `checkout`, para la tarjeta del carrito), solo con los avisos del navegador encendidos (`ShopperPush::enabledFor`) y el plugin 0.1.20 o más nuevo. `ask.watch` además exige los avisos de producto encendidos y con `push` entre sus canales (M16). Es igual para todos (sin datos de nadie) y se renueva al guardar los ajustes (`WidgetsCache`).
- **`targeting.trigger` de clic** (`type: click`): `value` es el selector CSS del elemento de la tienda que abre el widget (hasta 200 caracteres) o `null`. Con el plugin **0.1.9** el navegador escucha los clics en ese selector (un solo oyente por carga, sin frecuencia: lo pidió la persona); un enlace que solo abre el widget (`#`, vacío o `javascript:`) no navega y un botón de la tienda sigue haciendo lo suyo. Sin selector ni un elemento con `data-igr-open="wg_…"` en la página (el «Quiz de productos» de fábrica), pinta un botón flotante con `content.teaser` o el título, mientras la frecuencia lo permita. Con un plugin anterior, solo `data-igr-open` abre el widget.
- **`wa` (botón de WhatsApp con contexto, 0.30.0, plugin 0.1.10):** `number`, `text` y `position` como siempre, más `bg` y `fg` (el verde de WhatsApp `#13803A` o el color del kit de marca, con el texto ya legible, `ReadableColor`), `hours` y `product`. `hours` (`null` con el saludo apagado) es el horario de atención del negocio (Tu negocio; sin guardar, lunes a viernes de 8:00 a 18:00) para que el navegador decida en la hora del negocio, no en la del visitante: `tz`, `days` (1 = lunes … 7 = domingo, los que abre), `start` y `end` en minutos del día (desde la 0.34.0, con un horario por día, la apertura más temprana y el cierre más tarde de la semana), `week` (0.34.0: la franja `[inicio, fin]` en minutos de cada día de lunes a domingo, `null` si cierra; el plugin de hoy no la lee y usa `start`/`end`), `off` (los festivos del país del negocio de los próximos 60 días, `Y-m-d`; vacío si el negocio atiende los festivos), `open` (dentro del horario) y `closed` (tres textos: abre hoy, mañana u otro día, este con `{d}` para el nombre del día). `widgets.json` es igual para todos y va en caché: por eso no dice si está abierto ahora. `product` (`null` apagado) es el texto prellenado en la ficha de un producto, con `{producto}` y `{url}` que el navegador llena con `igrPage.product.name` y la dirección sin la consulta; en otras páginas va `text`. El texto del botón es `content.title` (antes `cta`). Con un plugin anterior el botón sale verde y sin saludo ni producto. **`call` (0.36.0, plugin 0.1.13, docs/diseno/llamadas-whatsapp.md §3.2):** `{url, label}` de «Llamar por WhatsApp» (el enlace `https://wa.me/call/<número>` y su texto) o `null`. El hub lo decide: solo con la opción encendida en el botón (`content.wa.call`), el número del botón igual a un número oficial (Meta Cloud) de ese espacio de trabajo con las llamadas activas y el interruptor de la plataforma prendido; el navegador solo pinta el enlace (un segundo botón redondo encima del de WhatsApp, en otra pestaña). Con un plugin anterior no sale.
- **`targeting.no_buyers`** (0.78.0, solo si el cupón del widget es «solo para la primera compra»): `true` esconde el widget a quien ya compró, con `buyer` de `visitor.json`. A quien no se conoce se le muestra; la tienda revisa el cupón al usarlo.
- **`targeting.referral`:** `true` exige un código de referido en la visita; `false` o `null` es «sin condición». `referral_welcome` siempre lo exige y además que el visitante no sea conocido (`visitor.json`).
- **`targeting.cities`** (0.55.0, todos los tipos): hasta 30 ciudades, en minúsculas, sin tildes y con un solo espacio (`WidgetSchema::city`), o `[]` (sin condición). El navegador compara con `city` de `visitor.json` normalizada igual; sin ciudad, un widget con ciudades no sale.
- **Conversión en la tienda** (0.55.0, plugin 0.1.18, `OnsiteWidget::CONVERSION_KINDS`, modulos.md M12): `store_bar`, `sticky_buy`, `cart_suggest` y `popularity`. Flotantes (`slot: null`), sin campos ni casillas (`content.consents: []`), `gives_coupon: false` y `trigger` siempre `immediate`. El hub **no los manda** a un sitio que informó un plugin anterior a la 0.1.18 (no tendría `igr-w-store.js`). `design` es el plano de siempre (`bg`, `text`, `accent`, `accent_text`; `position` solo en `store_bar`).
  - `store_bar`: `content` `{mode: "free_shipping|ships_today|countdown", text, done_text, amount: "150000.00"|null, cutoff: "14:00", ship_days: [1,2,3,4,5], cta, url}` (`ship_days` 1 = lunes … 7 = domingo; `amount` solo en `free_shipping`; `url` https o una ruta que empieza con `/`, o vacía). Variables del texto: `{faltan}` y `{minimo}` (envío gratis, con el formato de la moneda), `{tiempo}` («2 h 15 min» o «2 d 03:15:20») y `{dia}` («mañana», «el lunes»). Además, solo en este tipo, **`store`** `{tz: "America/Bogota", off: ["2026-12-25", …], ends: "2026-12-20T05:00:00Z"|null}`: la zona del negocio, sus festivos de los próximos 60 días (no hay despacho) y el fin del widget en UTC, hasta donde cuenta la cuenta regresiva (sin `ends` no sale).
  - `sticky_buy`: `content` `{cta, show_price}`; `targeting.page_types` siempre `["product"]`.
  - `cart_suggest`: `content` `{title, cta, limit: 1..4}`; los productos los pide el navegador a `reco?kind=bought_together` (abajo) con el producto que se acaba de agregar.
  - `popularity`: `content` `{metric: "sold_30d|sold_7d|views_30d", min: 3..1000, text}` (`text` con `{n}`); `targeting.page_types` siempre `["product"]`. La cifra la pide el navegador a `popularity` (abajo).

El tracker elige la variante de forma determinista con el `anonymous_id`, evalúa en el navegador el disparador, la página, el dispositivo, las UTM, el valor del carrito y la frecuencia, y pide `visitor.json` solo si algún widget usa país, ciudad (0.55.0), segmento, `hide_for_subscribers`, `new_visitors`, `no_buyers` (0.78.0) o es `referral_welcome`. **Nunca se muestra un widget durante el checkout.**

#### `GET /p/{public_key}/visitor.json?aid=<anonymous_id>`
Privado (`Cache-Control: private, no-store`). Responde siempre `{"known": false, "returning": true, "subscribed": {"email": false, "whatsapp": true}, "country": "CO", "segments": ["sg_…"]}`. Desde la 0.55.0 suma `"city": "cali"` **solo si** algún widget activo del sitio usa ciudades: la del contacto conocido o, si no, la cabecera `CF-IPCity` de Cloudflare («Add visitor location headers» en la zona; sin ella, `null`), en minúsculas y sin tildes. La ciudad de la visita no se guarda. Desde la 0.78.0 suma `"buyer": true|false` (el contacto unido a ese `aid` ya tiene un pedido pagado; `false` si el navegador no está unido a nadie) **solo si** algún widget activo es para la primera compra. A un navegador que dejó los datos de un contacto que ya existía, sin quedar unido a él, se le responde con lo que él mismo marcó, como a alguien nuevo. En `segments` solo vienen los que usa algún widget activo. No trae nombres, correos ni teléfonos. Sin consentimiento de analítica el tracker lo pide **sin `aid`**: entonces `known`, `returning` y `subscribed` van en `false` y solo `country` sale de la petición (cabecera de país de Cloudflare; la IP no se guarda).

#### `POST /p/{public_key}/widgets/{widget_id}/submit`
```json
{ "anonymous_id": "…", "variant": "a", "page_url": "https://…", "step": 1,
  "fields": { "phone": "300 123 4567", "email": "…", "first_name": "Ana" },
  "consents": { "whatsapp": true, "email": false }, "answers": { "q1": "a" }, "referral_code": "ANA7K2" }
```
- **`page_url`** (y el de los demás envíos de los widgets: popups, cotizador, chat): desde el plugin 0.1.23 (0.67.0, G7) pasa por la misma limpieza del tracker (`cleanUrl`): sin la clave del pedido, tokens, contraseñas, firmas ni correos en la consulta; sin consentimiento de analítica, sin la consulta.
- **`200`:** `{"ok": true, "message": "…", "coupon": {"code", "description", "expires_at": "2026-12-01", "expires_in": 604800}?, "referral_coupon": {…}?, "prize": {"key", "label"}?, "products": [tarjetas como /reco]?, "double_opt_in": false, "next_step": 2?}`.
  - El hub crea o une el contacto (`CaptureContact`) y registra cada consentimiento marcado con su evidencia (`widget:<id>`).
  - Crea el cupón único (`coupon.create`, `source_type: widget`) si el widget lo da. El premio de la ruleta lo decide el hub. `expires_at` es la fecha (sin hora) en la zona de la tienda y `expires_in` (0.30.0) los segundos que le quedan (`null` sin vencimiento): con 48 horas o menos el popup muestra una cuenta regresiva.
  - Guarda las respuestas del quiz como atributos y responde con los productos del resultado.
  - Con `referral_code`, da el regalo del amigo (M14). Si el widget ya da su propio cupón, el del amigo llega aparte en `referral_coupon`.
  - Con doble opt-in, `message` ya pide confirmar el correo. En dos pasos, el primero responde `next_step: 2` y el segundo no repite el cupón.
- **`422`:** `{"ok": false, "message": "…", "errors": {"phone": ["…"]}}`.
- **`409`:** `{"ok": false, "error": "already_claimed|already_played", "message": "…"}`: el cupón o el premio que ese contacto ya había recibido se usó o venció, y el navegador (`anonymous_id`) ya era de ese contacto antes del envío. Mientras sirva, repetir el envío responde `200` con el **mismo** código (0.78.0): cada persona tiene uno solo por widget. Desde un navegador que no estaba unido a ese contacto, la respuesta es la de alguien nuevo (código, campos y texto), con un cupón `first_purchase_only`: así el formulario no revela que un correo o un WhatsApp ya compró, ya usó su cupón o ya está suscrito.
- **`404`:** `{"ok": false, "error": "unknown_widget", "message": "…"}`.
- **`403`** (0.67.0): `{"ok": false, "error": "forbidden"}` si el user agent es de un robot evidente o el `Origin` no es de `sites.domains` (lo mismo en `POST /p/{key}/watch`). Con el campo trampa `website` lleno (opcional; un tracker que lo mande), `200 {"ok": true}` sin guardar nada.
- **`429`** (0.67.0): `{"ok": false, "error": "rate_limited", "message": "…"}` con `Retry-After`: por red y navegador, o el mismo correo o WhatsApp más de 5 veces al día en los formularios del sitio. Pasado el tope de cupones (300 por widget al día, 30 por sitio por minuto), el cupón queda `pending` (0.84.0) y se crea después; con más de 1.000 así en un día para el mismo widget, `200` sin `coupon` ni `pending`, con `"retry": true` y el mensaje de «no pudimos generar tu cupón»: la captura queda, el widget le vuelve a salir a esa persona y lo puede pedir otra vez.
- **La tienda no alcanzó a crear el cupón** (0.84.0): la visita espera 3 segundos como máximo (`SiteLine`). Si no alcanza, `200` sin `coupon` y con `"pending": {"coupon": "cpn_…", "sent_by": "whatsapp" | "email" | null}`; `message` ya dice por dónde le llega («Estamos creando tu cupón. Te lo enviamos por WhatsApp apenas esté listo.») o, con `sent_by: null`, que vuelva en unos minutos. El premio de la ruleta viene igual en `prize`. El hub lo termina en la cola con el mismo código durante tres días (`FinishCoupon`) y se lo manda una sola vez (`SendAskedCoupon`, cumplimiento.md §4.1). Repetir el envío mientras tanto responde lo mismo, sin crear otro. Un navegador anterior solo muestra `message`.

#### `GET /p/{public_key}/coupons/{coupon_id}` (0.84.0)
El navegador pregunta por el cupón de `pending` unos segundos más, por si la tienda alcanza a crearlo con la persona todavía ahí. `private, no-store`, CORS solo para los dominios del sitio y 60 por minuto por red.
- **`200`:** `{"status": "pending"}`; `{"status": "failed"}` (ya no se va a poder); o `{"status": "ready", "message": "…", "coupon": {"code", "description", "expires_at", "expires_in"}}`, con el texto de éxito del widget. Con `ready` se da por visto: ya no se manda el mensaje.
- **`404`:** `{"error": "unknown_coupon"}` si no existe, es de otra tienda o se pidió hace más de una hora; `{"error": "unknown_site"}`. **`429`** con `Retry-After`.

#### `POST /p/{public_key}/widgets/{widget_id}/whatsapp` (0.30.0, «Recíbelo por WhatsApp»)
```json
{ "code": "WACDEF34", "anonymous_id": "…", "variant": "a", "page_url": "https://…", "referral_code": "ANA7K2" }
```
El navegador avisa del toque al botón `content.claim` sin esperar la respuesta (`keepalive`) y abre `wa.me/{number}?text={text} (ref: {code})`. `code` es `W` + 7 caracteres de `ACDEFGHJKMNPQRTUVWXY34679` (los del widget de WhatsApp; nunca coincide con los de 7 de los QR). Límite de 30 por minuto por IP con hash y 10 por navegador.
- **`202`:** `{"ok": true}`: queda el toque (`widget_wa_claims`, `pending`). El mismo código del mismo widget otra vez no cambia nada. Tocar el botón no es quedar capturado (0.84.0): en el navegador cuenta como un cierre y el widget vuelve según su frecuencia, hasta que la persona escriba y quede suscrita.
- **`409`:** `{"ok": false, "error": "code_taken"}` (el código ya es de otro widget); **`422`:** `{"ok": false, "error": "invalid_code|invalid_body"}`; **`404`:** `{"ok": false, "error": "unknown_widget|unknown_site"}` (widget pausado, de otro sitio o sin el botón).
- Nada de esto da el cupón: lo entrega el hub en el chat cuando la persona escribe al WhatsApp del negocio con ese código (`WidgetClaimInbound`, modulos.md M12): el mismo cupón, premio y registro del formulario, uno por persona; un mensaje de servicio dentro de la ventana que abrió la persona, con la pregunta de novedades y el texto legal vigente si no tiene consentimiento (botones o, en un WhatsApp sin botones, opciones numeradas). El consentimiento solo con «Sí, quiero» (cumplimiento.md §3.1).

#### `GET /p/{public_key}/reco?kind=&product_id=&category_id=&cart=88,91&aid=&limit=4`
Recomendaciones (M16): `{"kind": "…", "products": [{"id", "name", "price", "regular_price", "sale_price", "plus_tax", "currency", "image", "url", "rating_avg", "rating_count", "quick_add"}], "fallback": false}`. `plus_tax` (0.98.0, plugin 0.1.33): el negocio marcó que ese producto lleva IVA y el precio se muestra con «+ IVA» al final; el valor es el mismo. También viene en los productos del quiz y en las tarjetas del chat (`cards`), y la calculadora lo trae en `definition.plus_tax`; quien no lo conoce lo ignora. `quick_add` (0.34.0, W8): el producto es simple, con stock (no bajo pedido) y con precio, así que la tarjeta lo agrega al carrito con la Store API de WooCommerce; los que tienen opciones llevan a su ficha. `fallback: true` cuando no hubo señal y se respondió con los más vendidos. Solo productos publicados y con stock. Los tipos que no dependen de la persona (`bought_together`, `best_sellers_category`, `trending`) van en caché pública 60 s; `para_ti`, `recently_viewed` y `complete_cart` con `aid`, en caché privada 60 s. El plugin manda `cart` solo con `complete_cart` en el carrito. Un `kind` desconocido responde `422`.

#### `GET /p/{public_key}/popularity?product_id=88` (0.55.0)
Para el widget `popularity`: `{"sold_7d": 4, "sold_30d": 14, "views_30d": 230}`. `sold_*` son **unidades** de pedidos pagados en 7 o 30 días y `views_30d` las vistas de la ficha en 30 días (`products.purchases_7d`, `purchases_30d` y `views_30d`, que calcula `igr:reco:build --stats-only` cada 3 horas). Un valor menor que 3 sale `null`, y también los tres de un producto que no existe, está borrado o es de otro sitio. Público y agregado (no dice nada de nadie): `Cache-Control: public, max-age=600` y CORS. Límite por IP con hash como `reco` (`429`). `product_id` que no es un ID válido: `422 {"error": "invalid_product"}`; clave desconocida: `404`.

#### `POST /p/{public_key}/watch`
`{"anonymous_id", "product_id": "88", "kind": "back_in_stock|price_drop", "email"?, "phone"?, "consents": {"email": true}, "consent_version": "v2"?, "push_token"?}`:
- **`product_id`** puede ser el ID de una variación (0.78.0): se avisa cuando vuelve esa talla o ese color, no otro.
- **`200`:** `{"ok": true, "message": "Listo. Te avisaremos cuando vuelva."}`, o `{"ok": true, "available": true, "message": "…"}` si el producto ya está disponible (no suscribe). Crea `product_watches` y emite `product_watch.created`.
- **`422`:** `{"error": "invalid", "message": "Escribe un correo o un WhatsApp válido.", "errors": {"email": ["…"]}}`.

`consent_version` es la versión del texto que vio la persona (`consents` de primer nivel de `widgets.json`); el hub registra la vigente.

**Por el navegador (0.57.0):** `push_token` es el `token` de `POST /push/subscribe` y reemplaza al correo o el teléfono: va sin casillas (`consents: {}`) y sin `consent_version`, porque el permiso del navegador es el consentimiento. Con un token válido, de ese sitio y de una suscripción activa, el aviso queda en esa suscripción (`channel = push`) con el contacto del navegador o sin contacto, y el mensaje es «Listo. Te avisaremos en este navegador cuando vuelva.» (o «… si baja de precio.»). Un token que no sirve, los avisos del navegador apagados o `push` fuera de los canales de los avisos: `422` con `errors.push_token`. Si llegan también un correo o un teléfono, se capturan como siempre.

#### `POST /p/{public_key}/push/subscribe` (0.57.0, plugin 0.1.20)
La suscripción del navegador a los avisos de la tienda (modulos.md M07, cumplimiento.md §10.8). Lo llama `igr-push.js` justo después de que la persona aceptó el permiso **dentro de un toque**, y el service worker en `pushsubscriptionchange`. `Content-Type` `application/json` o `text/plain` (sin preflight), CORS de los dominios del sitio, `Cache-Control: private, no-store` y hasta 20 por minuto por IP con hash.

```json
{ "endpoint": "https://fcm.googleapis.com/fcm/send/…", "keys": { "p256dh": "BOr…", "auth": "k8J…" },
  "aid": "c3b0f4a2-…", "source": "cart|watch|prompt", "page_url": "https://tienda.co/carrito/", "old_endpoint": "https://…"?, "text": "¿Te avisamos? …"? }
```

- **`201`:** `{"id": "sps_…", "token": "<token>"}`. El `token` (HMAC del sitio, no vence) sirve para `push_token` en `/watch` y para la baja.
- **`404`:** `{"ok": false, "error": {"code": "unknown_site"}}` con una clave desconocida; `{"code": "not_available"}` con los avisos apagados o un sitio que no es una tienda WooCommerce conectada.
- **`422`:** `{"code": "invalid_request"}`: el endpoint (o `old_endpoint`) no es **https** de un servicio de push de los navegadores (`fcm.googleapis.com`, `updates.push.services.mozilla.com`, `*.notify.windows.com`, `web.push.apple.com`, `*.push.apple.com`; sin usuario ni otro puerto), las llaves no son base64url de 65 y 16 bytes, o `source` no es una de las tres.
- **`429`:** `{"code": "rate_limited"}`.

Una suscripción por navegador y sitio: el mismo endpoint la reactiva (llaves, `aid`, fuente y la prueba nuevas). Con `old_endpoint` (el navegador renovó la suscripción) se actualiza **esa** suscripción con el endpoint y las llaves nuevas y conserva su contacto, su `aid`, su fuente, la prueba del permiso y sus «avísame»; si estaba de baja, sigue de baja. Un `aid` ausente nunca borra el que había. `page_url` se guarda sin la consulta ni el ancla; `text` (hasta 500 caracteres, sin etiquetas) es el texto que vio la persona. El user agent no se guarda: solo la familia del navegador y del sistema. Cada navegador (`aid`) tiene hasta 5 activas por sitio.

#### `POST /p/{public_key}/push/off?t=<token>` (0.57.0)
La baja desde el aviso («No más avisos», el service worker la llama con `POST` y `keepalive`, sin cuerpo). `t` también puede ir en el cuerpo (`{"t": "…"}`, `text/plain`). Responde **`204` siempre** (no dice si la suscripción existía), con CORS de los dominios del sitio. Con un token válido de ese sitio, la suscripción pasa a `unsubscribed` y, si a la persona no le queda otra activa, se revoca su consentimiento `push` (fuente `push:off`; solo ese canal).

Los avisos que llegan al navegador van cifrados (`aes128gcm`) con las llaves VAPID del sitio y traen `{t, b, u, i, m, g, o}` (título, texto, enlace rastreado `/c/{code}`, logo, imagen del producto, tema y la URL de baja de arriba); el clic se cuenta en `/c/{code}` como en los demás canales. Lo que hace el service worker con ellos está en `tracker/CLAUDE.md`.

#### `GET /p/{public_key}/me?token=<igrUser.token>`
Mis recompensas (M13 y M14). Privado, sin caché y **solo con un token válido**; si no, `401 {"ok": false, "error": {"code": "invalid_token"}}` sin ningún dato:

```json
{ "program": { "active": true, "currency_name": "Puntos Pintor", "currency_singular": "Punto Pintor" },
  "points": { "balance": 1532, "pending": 282, "currency_name": "Puntos Pintor", "currency_singular": "Punto Pintor", "expiring": { "points": 120, "at": "2026-12-31" } },
  "tier": { "name": "Plata", "next_name": "Oro", "progress_pct": 64, "missing": "Te faltan $180.000 en compras para llegar a Oro.", "benefits": ["Envío gratis"] },
  "wallet": { "balance": "35000.00", "currency": "COP" },
  "rewards": [{ "id": "rw_…", "name": "$20.000 de descuento", "points": 500, "kind": "coupon_fixed|coupon_percent|free_shipping|free_product|wallet", "needed": 500, "affordable": true, "label": "$20.000 de descuento", "min_order": "$80.000" }],
  "coupons": [{ "id": "cpn_…", "code": "PUNTOS-7K2Q9XWB", "description": "$20.000 de descuento", "expires_at": "2027-01-31", "status": "ready|pending", "reward_id": "rw_…" }],
  "history": [{ "date": "2026-12-08", "points": 282, "label": "Tu compra", "state": "pending|confirmed|reversed|expired" }],
  "ways_to_earn": ["Gana 1 Punto Pintor por cada $1.000 en tus compras.", "Deja una reseña: 50 Puntos Pintor."],
  "referral": { "code": "ANA7K2", "link": "https://tienda.co/?ref=ANA7K2", "share_text": "Te regalo 10% en Pinturas La 14: https://tienda.co/?ref=ANA7K2", "friend_reward": "10% en tu primera compra", "referrer_reward": "$20.000 de saldo" } }
```

`expiring` y `tier` pueden ser `null`. `history` (0.30.0) son los últimos 10 movimientos de puntos, del más nuevo al más viejo, con la fecha en la zona de la tienda y qué fue en palabras; una compra pendiente y su confirmación son una sola línea. `ways_to_earn` (0.30.0) son las frases de «Cómo ganar» de la página del programa (vacío con el programa inactivo). `referral` solo viene con el programa de referidos activo (lo aporta M14 con `MeSection`). `share_text` ya trae el enlace cuando el texto del programa usa `{enlace}`; si no, el tracker lo agrega al final. En cada recompensa (0.56.0, para el canje en el checkout), `label` es lo que da en palabras y en la moneda del espacio de trabajo («$10.000 de descuento», «10 % de descuento», «Envío gratis», «Camiseta gratis» o «$20.000 de saldo a favor») y `min_order` la compra mínima del cupón como texto de dinero, o `null` si no tiene. `coupons` (0.84.0) son los cupones que la persona tiene sin usar en esa tienda, vengan de un canje, un formulario, un referido, un flujo, una campaña o el chat: hasta 10, primero el que vence antes, con `expires_at` en la zona de la tienda (`null` si no vence) y `reward_id` si es de un canje. `status: pending` y `code: null` mientras la tienda lo crea. No trae los de saldo, los códigos de creadores ni los de primera compra si ya compró; vienen también con el programa en pausa. `needed` (0.78.0) son los puntos que hay que tener para canjearla: lo que cuesta o el mínimo del programa, lo que sea mayor; `affordable` y «Te faltan N» salen de ahí.

**Singular y dinero (0.59.0):** `currency_singular` (en `program` y en `points`) es el nombre con 1: el que dio el negocio o, si no dio ninguno, el que sugiere el hub («Puntos» → «Punto», «Corazones» → «Corazón»; `Loyalty\Support\PointsName`). El navegador lo usa con 1 o −1 y el plural con cualquier otra cifra; si no llega (un hub anterior), usa `currency_name`. Todos los textos con cifras que arma el hub (`ways_to_earn`, `label` de `/points`, el explicador de `/program`) ya traen el nombre correcto. El dinero de esos textos va como en la pantalla del panel: el símbolo pegado a la cifra («$20.000», «-$5.000», «US$20.000,00») y los códigos con un espacio («MXN 20.000,00»), redondeando la mitad hacia arriba (`MoneyText`).

- `POST /p/{public_key}/me/redeem` `{"token", "reward_id"}`:
  - **`200`** con cupón: `{"ok": true, "balance": 1032, "again": false, "coupon": {"code", "description", "expires_at": "2027-01-31"}}`; con una recompensa de saldo: `{"ok": true, "balance": 1032, "again": false, "wallet": {"balance": "45000.00", "currency": "COP"}}`.
  - **`again: true`** (0.84.0): ya tenía sin usar el cupón de esa recompensa. Es ese mismo y no se gastaron más puntos.
  - **Si la tienda no alcanza a crearlo en 3 segundos** (0.84.0): `{"ok": true, "balance": 1032, "again": false, "pending": {"coupon": "cpn_…"}, "message": "Estamos creando tu cupón…"}`. Aparece en `coupons` de `me` cuando esté; si en 24 horas no se pudo, los puntos vuelven solos. Si la tienda lo rechaza, `422` y los puntos vuelven en el momento.
  - **`401`** `{"ok": false, "error": {"code": "invalid_token"}}`; **`422`** `{"ok": false, "error": {"code": "unknown_reward|insufficient_points|not_redeemed", "message": "…"}}`.
- `POST /p/{public_key}/me/share` `{"token", "channel": "whatsapp"}` → `202 {"ok": true}` (emite `referral.shared`); `401 {"error": "invalid_token"}`; `404 {"error": "program_inactive"}`.
- **Invitar a referir en la página de gracias** (0.34.0, W7): `GET /p/{public_key}/referral/order?t=<igrOrder.token>` → `200 {"code", "link", "share_text", "friend_reward", "referrer_reward"}` (el código del comprador del pedido, se crea la primera vez); `202 {"pending": true}` si el pedido o su contacto aún no llegan al hub (el outbox envía cada minuto: el navegador vuelve a preguntar con espera creciente, unos 3 minutos en total, y si no llega quita la tarjeta); `401 {"error": "invalid_token"}` (token adulterado, vencido o de otro sitio); `404 {"error": "program_inactive"}` (programa apagado o invitación apagada) o `{"error": "unknown_site"}`; `429`. `POST` a la misma ruta `{"t", "channel": "whatsapp|copy"}` → `202 {"ok": true}` (emite `referral.shared` y guarda el hash de la IP para el antifraude). Respuestas `no-store, private`. En la página de gracias de una reseña (`/r/{token}/gracias`) el hub pinta la misma invitación y el clic va a `POST /r/{token}/compartir {"channel"}` (`202`, `404` sin programa).

#### `POST /p/{public_key}/affiliate/code` (0.56.0, plugin 0.1.19)
Código de un solo uso por visita para afiliados (M14). Lo pide `igr-aff.js` cuando la URL trae `?ref=` y `onsite.affiliate_codes` está encendido. Cuerpo `{"ref": "ANA10", "aid": "<anonymous_id>"}`; respuestas `private, no-store`:
- **`200`** `{"code": "ANA10-7K2Q9XWB", "label": "10 % de descuento", "name": "Ana", "expires_at": "2027-01-07"}`: `ref` es el `link_code` de un afiliado `active` con «Un código distinto por cada visita» encendido. El hub crea en la tienda un cupón de un solo uso (`CouponIssuer`, `source_type: affiliate`, `source_id` = el afiliado, prefijo = su `link_code`, sin restricción de correo) con el descuento y los días del afiliado. El mismo `aid` con el mismo afiliado y el mismo sitio recibe el mismo código mientras siga activo, vigente y sin usar (el `aid` se guarda solo como HMAC en `coupons_issued.visitor_hash`). `name` es solo el nombre de pila del afiliado y `expires_at`, la fecha de vencimiento en la zona de la tienda.
- **`404`** `{"ok": false, "error": {"code": "not_available"}}`: el código no existe, el afiliado no está activo o no tiene códigos únicos. `{"code": "unknown_site"}` si la clave no es de un sitio activo.
- **`422`** `{"ok": false, "error": {"code": "invalid_request"}}`: falta `ref` o `aid`, o no tienen el formato válido.
- **`429`** `rate_limited`: topes para códigos nuevos (`UniqueCodes`): 10 por hora por IP (con hash, nunca la IP completa), 500 por día por afiliado y 60 por minuto por sitio. Un `ref` que no da código también cuenta en el tope por IP. Devolver el código que ya tenía no cuenta.
- **`502`** `{"ok": false, "error": {"code": "coupon_failed"}}`: la tienda no alcanzó a crear el cupón en 3 segundos. Desde la 0.84.0 lo termina la cola y la siguiente página de esa visita recibe ese mismo código.

Un `order.paid` que usa uno de estos cupones cuenta para ese afiliado (`affiliate_conversions.via = coupon`), con la misma comisión que sus códigos fijos.

#### `GET /p/{public_key}/reviews?product_id=&page=1&per_page=10&with_media=0&rating=&sort=recent|rating&scope=all`
Público, caché 5 min:
- `summary`: `{"avg", "count", "distribution": {"5": 40, …}, "with_media"}` (`avg` es `null` sin reseñas; `with_media`, desde la 0.34.0, cuántas publicadas tienen fotos o video). El resumen cuenta todas, aunque la lista vaya filtrada.
- `reviews`: cada una con `id`, `product_id`, `rating`, `title`, `body`, `author` («Ana R.»), `verified`, `media` (`[{url, type: "image|video", thumb}]`), `created_at` y `reply` (texto o `null`). `title`, `body` y `reply` son **texto plano**: el tracker los escapa. Con `with_media=1` solo las que tienen fotos o video y con `rating` (1 a 5, 0.34.0) solo las de esas estrellas; otro valor se ignora.
- `next_page` (`null` en la última).
- `ai_summary` (0.34.0, W10): «Lo que dicen los clientes» `{"text", "positives": [], "negatives": [], "count", "updated_at"}` o `null`. Solo con `product_id`, en la primera página, con «Resumen con IA en la ficha» encendido y el resumen ya escrito (el endpoint nunca llama a la IA). Texto plano.
- `write_url` (0.34.0, W10): el formulario «Escribir reseña» del hub (`{hub}/r/escribir/{public_key}?p={product_id}`, sin `p` para la tienda) o `null` con el botón apagado.

**«Escribir reseña»** (0.34.0, W10): `GET /r/escribir/{public_key}?p=&nota=` pinta el formulario con la marca del negocio (`404` si el sitio no está activo, el botón está apagado o el producto no es un producto publicado del catálogo de ese sitio); `POST` (multipart: `rating`, `title`, `body`, `author_name`, `media[]`, la marca `t` y el campo trampa `website`) guarda la reseña **pendiente**, sin verificar y sin contacto (`source: widget`, emite `review.collected`) y redirige con `303` a `/r/escribir/{public_key}/gracias?p=`. Un robot (campo trampa lleno, marca adulterada, ya usada —desde la 0.67.0 la marca es de un solo uso— o de menos de 3 s) recibe la misma redirección sin guardar; una marca de más de 6 horas responde `422` con el formulario, y más de 30 envíos por hora al mismo sitio desde la misma red, `429` (0.84.0; antes eran 5 por red para todos los sitios). Respuestas `no-store, private`, `noindex`.

Sin `product_id` responde las reseñas de la tienda; con `scope=all`, todas (para una página de «todas las reseñas»). `GET /p/{public_key}/reviews/badges?product_ids=88,91` → `{"88": {"avg": 4.8, "count": 23}}` (solo los que tienen reseñas).

#### `GET /p/{public_key}/points?product_id=&price=&cart_total=`
Público, caché 5 min: `{"points": 150, "label": "Gana 150 Puntos Pintor"}`, con la regla base sin el multiplicador del nivel (`label` es `null` con 0 puntos o sin programa activo).

#### `GET /p/{public_key}/program`
Público, caché 5 min: la página explicativa del programa: `{"active": true, "currency_name", "currency_singular", "explainer", "tiers": [{"name", "benefits"}], "rewards": [{"id", "name", "points", "kind"}]}`, o `{"active": false}`.

#### `GET /p/{public_key}/banner?placement=top|account&aid=&token=`
Privado y sin caché: `{"banner": {"id", "text", "cta", "url", "style": "brand|info|success|warning"} | null}`. `brand` (y un estilo que el navegador no conoce) va con el color de la tienda y el texto que se lee sobre él: desde el plugin 0.1.10, el de la marca del negocio (`theme` de `widgets.json`) y, sin él, el del tema del sitio (las variables del tema o `theme-color`; plugin 0.1.9; antes, el índigo de siempre). `info`, `success` y `warning` van sólidos (azul, verde y ámbar oscuros) con texto blanco. Los datos sensibles, como los puntos o el nombre, solo aparecen con `token`; sin él se usa el texto público del banner. Al cerrarlo, el navegador no lo muestra por una semana (plugin 0.1.27); vuelve antes si cambia su texto o es otro banner.

#### `GET /p/{public_key}/quotes/{calculator_id}` (Fase 5)
Público, en caché de CDN 5 min. Solo calculadoras `active` (y del sitio, si tienen uno). Sin notas internas; si el precio se da a cambio del contacto (`capture.required`), tampoco trae precios ni multiplicadores:

```jsonc
{ "ok": true, "calculator": { "id": "qc_…", "name": "Pintura de interiores", "kind": "service|area|package", "currency": "COP",
    "definition": { "fields": [{ "key": "area", "label": "…", "type": "number|select|checkbox", "required": true, "help": null,
                                 "icon": "📐", "unit": "m²", "min": 5, "max": 2000, "step": 1, "default": null,
                                 "options": [{ "value": "vinilo", "label": "Vinilo", "icon": "🏠", "description": "Interiores" }] }],
                    "packages": [{ "key": "basico", "label": "Básico", "description": null, "icon": "🚀" }],
                    "intro": "Tres preguntas y ves tu precio.", "note": "Incluye materiales." },
    "capture": { "required": true, "fields": ["first_name", "phone", "email"], "require": "phone|email|phone_or_email",
                 "consents": [{ "channel": "whatsapp", "label": "…", "version": "v3" }], "title": "…", "cta": "Ver mi cotización" } } }
```
`icon` (un emoji) y la `description` de una opción solo vienen si el negocio los puso (lote 0.3.0); el widget los pinta en las tarjetas, una pregunta por paso. `404` `{"ok": false, "error": {"code": "unknown_calculator"}}`.

#### `POST /p/{public_key}/quotes/{calculator_id}/estimate` (Fase 5)
```json
{ "anonymous_id": "…", "page_url": "https://…", "answers": { "area": 40, "tipo": "esmalte", "extras": ["techo"], "package": "basico" },
  "fields": { "first_name": "Ana", "phone": "300 123 4567", "email": "…" }, "consents": { "whatsapp": true }, "utm": { "utm_source": "google", "gclid": "…" } }
```
- **`200`:** `{"ok": true, "quote_id": "qt_…", "estimate": {"min": "686000.00", "max": "839000.00", "currency": "COP", "text": "$686.000 – $839.000 COP"}, "lines": [{"label", "amount"}], "note", "message", "whatsapp": "https://wa.me/…" | null}`. Sin datos personales.
- **`422`:** `{"ok": false, "message": "…", "errors": {"answers.area": ["…"], "fields.phone": ["…"]}}`: respuesta fuera de rango u opción que no existe, o falta el contacto cuando se pide.
- **`429`:** 20 por minuto por IP (con hash) y 10 por `anonymous_id`.

#### Página del cotizador (lote 0.3.0, página del hub)
Sin tracker ni CORS: página Blade del hub para compartir el cotizador por enlace o QR sin WordPress. La clave es la del sitio del cotizador o el ID del espacio de trabajo (`ws_…`).
- `GET /p/{key}/cotizar/{qc_…}` (una pregunta por paso con JavaScript; sin él, un formulario normal) y `POST /p/{key}/cotizar/{qc_…}` (`a[campo]`, `a[campo][]`, `a[package]`, `c[first_name|last_name|phone|email]`, `consent[canal]=1`, `utm[…]` y el campo trampa `website`): `303` al resultado firmado, `422` con los errores junto a cada pregunta. 10 envíos por minuto por IP.
- `GET /p/{key}/cotizar/{qc_…}/r/{qt_…}/{firma}`: el rango, lo que incluye, la nota y «Hablar por WhatsApp» con la referencia; la firma es un HMAC de la cotización con la llave de la app y el enlace vale 30 días.

#### Agenda de citas (Fase 5, páginas del hub)
Sin tracker ni CORS: páginas Blade del hub, enlazadas desde el sitio con `[igr_booking service=""]` (bloque `imagina-growth/booking`, widget de Elementor «Botón de reservas»), que pinta `<a class="igr-booking igr-booking-button" data-igr-cta="booking" href="{hub}/p/{public_key}/reservar/{servicio}">`. La clave también puede ser el ID del espacio de trabajo (`ws_…`). Al hacer clic, el tracker agrega `aid`, las UTM y los click IDs del último contacto; desde el plugin 0.1.23 (0.67.0, G14) solo si el enlace va al origen de `widgetsUrl` (un enlace marcado hacia otro dominio queda igual).
- `GET /p/{key}/reservar` (servicios), `GET /p/{key}/reservar/{servicio}?desde=&dia=&persona=` (días y horarios), `POST /p/{key}/reservar/{servicio}` (formulario: `start` ISO UTC, `persona`, `name`, `phone`, `email`, `notes`, `consent[canal]`, UTM y `aid`): `303` a la gestión de la cita, `422` con errores, `409` si el horario se ocupó. 10 envíos por minuto por IP. Desde la 0.67.0 el formulario lleva el campo trampa `website` y el sello firmado `t` (`FormStamp`): con la trampa llena o un envío de menos de 2 s, `303` al calendario sin reservar; sin sello válido (o de más de 6 horas), `422`. Como mucho 3 citas por venir por persona (`422`) y 10 citas nuevas por red al día en un negocio (`429` con `Retry-After`).
- **Reglas y enlace personal (0.79.0, `docs/diseno/acciones-chat-citas-pago.md` §8.9):** un servicio para algunas personas, solo del chat o que no se puede cobrar responde el mismo `404` que uno que no existe. `GET|POST /p/{key}/reservar/mi-enlace` (`email`, `website`, `t`) pide el enlace personal: siempre `303` a la misma página, tenga o no acceso (5 por minuto y 20 al día por red: `429`). `GET /p/{key}/reservar/mi/{token}` y `GET|POST /p/{key}/reservar/mi/{token}/{servicio}` son la página de esa persona (sin `name`, `phone`, `email` ni `consent`); vencido, anulado o de otro negocio, el mismo `404`. En un servicio que se paga antes, el `303` lleva a la hora apartada (`/p/{key}/cita/{token}`); `503` si el pago no se pudo abrir.
- `GET /p/{key}/cita/{token}` (40 caracteres), `POST /p/{key}/cita/{token}/confirmar|reprogramar|cancelar` y `GET /p/{key}/cita/{token}/calendario.ics`.
- **Lo que falta de una cita con anticipo (0.82.0):** `POST /p/{key}/cita/{token}/saldo` responde `303` al enlace de la pasarela (el mismo si se repite) o la página de la cita con el motivo: `409` (no debe nada, ya hay un pago en proceso, pasaron 30 días o la cita se está cambiando), `429` (10 por minuto por red y 6 por cita) y `503` (la pasarela no respondió). En una cita con anticipo, `GET /p/{key}/cita/{token}/estado` suma `balance` (`due`, `processing`, `closed`, `paid` o null); con `?volvio=1` le pregunta a la pasarela, cada 20 segundos como mucho.
- **Página de una cotización (0.92.0, `docs/diseno/venta-en-el-chat.md` §2.3):** `GET /p/{key}/cotizacion/{token}` (la clave del sitio o `ws_…`; el token lleva la cotización y su firma, `QuoteLink`, y sirve para todas sus versiones). Sin sesión ni CSRF, con CSP de nonce y `noindex`; un enlace alterado, de otro negocio o de una que no se ha mandado, el mismo `404`. Todo formulario responde `303` a la misma página y funciona sin JavaScript:
  - `GET …/total?v=&con[]=` (lo que suma con esos opcionales) y `GET …/estado` (`pulse`: cambia si hay algo nuevo; con `?volvio=1` le pregunta a la pasarela), JSON;
  - `POST …/abierta` (`_t`, `como`: `toque`, `raton`, `tecla` o `lectura`; `celular`, `robot`): `204` siempre, cuente o no;
  - `POST …/aceptar` (`v`: la versión que vio, `con[]`, `nombre`, `modo`: `dedo` o `nombre`, `firma`: PNG en base64, `website`, `_t`): `303`, `422` si falta algo y `409` si la cotización cambió, con los cambios a la vista. Si el negocio pide un código, `303` a `?codigo={paso}` sin aceptarla;
  - `POST …/codigo` (`intento`: ese paso, y `codigo` u `otro`: `whatsapp` o `email`): `303` si quedó aceptada o salió otro, `422` si no es y `429` si hay que esperar. `?corregir={paso}` devuelve lo que había firmado;
  - `POST …/pagar`: `303` a la pasarela con lo que toca (el mismo enlace si se repite), o `503` si no respondió;
  - `POST …/pregunta` (`303` al WhatsApp del negocio), `…/ahora-no` (`motivo`) y `…/actualizar` (vencida: pide que la renueven).
- `GET /p/_google/calendar/callback`: vuelta del consentimiento de Google Calendar de una persona con el cliente propio de la agenda. Va con la sesión del panel (grupo `web`): el `state` es de un solo uso, vence en 10 minutos y solo lo acepta quien empezó la conexión, que debe seguir pudiendo manejar la agenda (0.42.0).

#### Páginas que sirve el hub (no pasan por el tracker)
- `/r/{token}`: formulario de reseña de 1 toque, con fotos y video y sin iniciar sesión. El token va firmado por pedido y contacto.
- `/p/{public_key}/confirmar/{token}`: doble opt-in por correo (bajo `/p/` porque la SPA atiende las demás rutas del hub; el token va firmado con la clave de la app, por contacto y widget, y vence a los 7 días). Desde la 0.67.0 el `GET` solo muestra el botón «Confirmar mi suscripción» y la confirmación es el `POST` del botón (los escáneres de enlaces de los correos abren el `GET` solos); los dos con tope por red.
- `/creadores/{token}`: panel del creador (afiliados), con enlace mágico.
- `/p/{slug}` (páginas de captura, modulos.md M12, captación sin tienda): `GET` la página (UTM, `ref`, identificadores
  de clic y `aid` en la URL; `utm_source=qr` la marca como del QR) y `POST` el formulario (`f[campo]`, `consent[canal]`,
  el token firmado `t`, el campo trampa `website` y los mismos campos de atribución): `303` a `/p/{slug}/gracias` o a la
  redirección https de la página, `422` con los errores junto a cada campo, `429` por el límite. `/p/{slug}/i/{nombre}`
  sirve su logo o su imagen. El slug es único en la plataforma y no lleva la clave del sitio.
- `/p/w/{código}` (chats de WhatsApp con atribución): cuenta el escaneo o el clic y redirige (`302`) a
  `wa.me/{número}?text={mensaje} (ref: CÓDIGO)`.

- `/p/{public_key}/ayuda` (0.91.0, `docs/diseno/casos-pqr-ayuda.md` §6): la página de ayuda del negocio. `GET …/ayuda?q=` (inicio y buscador), `…/ayuda/tema/{key}?pagina=`, `…/ayuda/{slug}` y `POST …/ayuda/{slug}/sirvio` (`r=si|no`, o `falta` con lo que buscaba): responde `303` a la misma respuesta. Sin sesión, cookies ni JavaScript; `noindex` salvo que el negocio la quiera en Google. Apagada, `404` sin contenido; una respuesta que ya no se muestra, `404` con el buscador. La clave es la pública del sitio o el ID público del espacio de trabajo, y el enlace sigue sirviendo aunque el sitio se desconecte.

#### Referidos y afiliados en el sitio
El enlace es `https://tienda.co/?ref=CODIGO` (3 a 32 caracteres `[A-Za-z0-9_-]`). El tracker guarda el código en `_igr_src` (`referral_code` en el primer y el último contacto, v4) y lo manda en `context.referral_code` del evento de aterrizaje, también sin consentimiento de analítica: identifica a quien invita, no al visitante. El parámetro `?ref=` se queda en la URL (no es un dato personal y otros plugins de afiliados también lo leen). El plugin lo pasa en `last_touch` del pedido. Si la persona no está identificada, un widget `referral_welcome` le ofrece el regalo del amigo a cambio de su correo o WhatsApp.


### 8.4 Chat en la web (0.21.0; rediseñado en la 0.26.0)

El chat con el agente dentro del sitio (`docs/diseno/chat-web.md`). Las mismas reglas de §8.3: sin firma, por la clave pública, CORS solo de los dominios del sitio, `POST` en `text/plain;charset=UTF-8` con JSON, `404 {"error": "unknown_site"}` con una clave desconocida o un sitio desconectado y `429 {"error": "rate_limited"}`. Todas responden `Cache-Control: no-store, private`. La forma exacta la fija `PublicEndpointsContractTest` y el hub simulado del plugin sirve las mismas formas.

#### `widgets.json`: el tipo `web_chat`
Flotante (`slot: null`), siempre con `trigger.type = immediate` (las páginas, los dispositivos y los visitantes sí aplican). Solo sale para un sitio con el plugin **0.1.6** o más nuevo (la versión que informa el sitio: el paquete `igr-w-chat.js` llega con esa versión; el chat rediseñado, con la **0.1.8**). Si el chat ofrece WhatsApp y hay número, el `wa_widget` no sale (una sola burbuja). `chat.whatsapp_call` (0.36.0, plugin 0.1.13) es el enlace `https://wa.me/call/<número>` de «Llamar por WhatsApp» en el menú del chat, o `null`: solo con WhatsApp en el chat, la opción `content.whatsapp_call` encendida y ese número con las llamadas activas (la misma regla del botón flotante, §8.3); el navegador acepta solo esa forma de enlace. `chat.cases_url` y `chat.cases_label` (0.91.0, plugin 0.1.32, `docs/diseno/casos-pqr-ayuda.md` §5) son la página de peticiones, quejas y reclamos del negocio y el nombre que le puso: salen juntos, solo con esa página prendida y «Un enlace al final del chat de tu web» marcado; si no, no vienen. Un plugin anterior los ignora. En una web con la línea de código (0.95.0, §8.5) sale siempre, con el paquete de la versión del hub.

```jsonc
{ "kind": "web_chat",
  "design": { …, "accent": "#4F46E5", "color": "#4F46E5", "position": "right|left",     // las llaves de siempre más `color`
              "mode": "light|dark|auto", "launcher": "icon|label", "avatar": "https://…" | null,
              "offset_bottom": 20, "offset_side": 20 },                                     // desde la 0.26.0
  "content": { "title": "Chatea con nosotros", "subtitle": "…", "greeting": "¡Hola! ¿En qué te ayudo?", "placeholder": "Escribe tu mensaje…",
               "whatsapp": true, "proactive": { "enabled": true, "delay": 30, "page_types": ["product", "cart"], "text": "¿Te ayudo a elegir?" },
               "launcher_text": "¿Te ayudamos?", "suggestions": ["…"], "contact": "handoff|early|off",
               "rating": true, "sound": true },                                             // desde la 0.26.0
  "chat": { "agent_name": "Sofía", "whatsapp_number": "573001234567" | null,
            "whatsapp_call": "https://wa.me/call/573001234567" | null,                       // desde la 0.36.0 (plugin 0.1.13)
            "privacy_url": "https://…" | null,
            "cases_url": "https://…/p/pk_…/pqr", "cases_label": "Peticiones, quejas y reclamos",  // desde la 0.91.0 (plugin 0.1.32), solo si aplica
            "consent": { "email": { "label": "…", "version": "v2" } | null, "whatsapp": { "label": "…", "version": "v3" } | null } } }
```
**A la medida (0.59.0, plugin 0.1.21, `docs/diseno/chat-web.md` §8):** el `design` del `web_chat` y del `wa_widget` suma, **solo si cambian** respecto a lo de fábrica (`LauncherStyle::publish`; un widget sin cambios publica lo mismo de antes), `vars` (variables CSS: `--bs` tamaño del botón, `--br` su radio, `--lb`/`--lf` sus colores, `--sh` sombra, `--obm`/`--osm` separación en el celular; en el chat `--pw`/`--ph`/`--pr` la ventana, `--ff` la letra, `--hb`/`--hf` la cabecera, `--vb`/`--vf` y `--ab`/`--af` las burbujas; en WhatsApp `--ob`/`--os`), `animation: {kind: "pulse|bounce|shake", delay}`, `appear: {mode: "time|scroll", value}`, `mobile_position: "left|right"` y, en el chat, `icon` (trazo SVG de 24×24 de una lista del hub), `launcher_image` (https), `badge: false`, `header_always: true` y `auto_open: {mode, value}`; en WhatsApp, `launcher: "icon|rounded"` (sin el texto). `content` del chat puede traer `agent_name`, `offline_text`, `whatsapp_title|body`, `contact_title|body` y `rating_title|body`, y con `status_hours` `chat.hours` trae el horario del negocio (la forma de `wa.hours`, con el subtítulo como `open`). `wa.color = "custom"` publica en `wa.bg`/`wa.fg` el color elegido. El navegador solo copia las variables `--…` y sus hojas usan el valor de siempre por defecto: un plugin anterior ignora todo esto.

#### `POST /p/{public_key}/chat/messages`
`{"aid", "widget_id": "wg_…", "chat_token": null, "user_token": null, "client_id": "8 a 64 [A-Za-z0-9_-]", "text": "1 a 1.000 caracteres", "page": {"url", "title", "type", "product_id"}, "human"?}`.
- **`201`:** `{"chat_token": "…", "message": {"id": "msg_…", "from": "visitor", "text", "at", "client_id"}, "cursor": "msg_…"}`. El `chat_token` (HMAC del hub con una clave por sitio, `{cnv, site, aid, exp}`, 30 días) se renueva con cada mensaje y es lo único que deja leer la conversación.
- El contacto sale, en orden, del `user_token` (`igrUser.token`), de la conversación del `chat_token`, del `aid` conocido o de un visitante nuevo con la identidad de su navegador. El hub guarda la URL de `page` sin consulta ni fragmento y, desde la 0.95.0, la huella que dice qué producto es (`ProductPage::key`), calculada antes de quitarle la consulta: hay webs que ponen ahí el producto (`producto.php?id=88`). `page.product_id` puede tener letras (`[A-Za-z0-9_.:-]`, hasta 64): cada plataforma numera a su manera. Si esa web trae sus productos de un archivo, manda el producto de esa dirección (`ProductPage::viewed`).
- El mismo `client_id` devuelve el mismo mensaje (reintento) a quien lo escribió; usado por otro navegador, **`409`** `{"error": "client_id_conflict"}`.
- **`401`** `{"error": "chat_expired"}` con un `chat_token` vencido, alterado, de otro sitio o de una conversación borrada; **`404`** `{"error": "unknown_widget"}` si `widget_id` no es un `web_chat` activo del sitio; **`422`** `{"error": "invalid_request", "message"}`.
- Límites: 20 por minuto por IP (con hash), 8 por navegador y 300 mensajes del visitante por conversación en 24 horas.
- **`"v": 5` en el cuerpo** (el chat del plugin 0.1.31, hub 0.90.0): la respuesta trae `check`, el paso en el que va «Comprobar quién es» o null (abajo). Si la persona escribió su código en el mensaje, `message.text` llega con él tapado (`••••••`) y, si era, `chat_token` es el nuevo. En un chat que espera que lo compruebe otra vez, `401 {"error": "chat_expired", "check"}`: el navegador guarda lo escrito y muestra la tarjeta.
- **Chats nuevos desde una misma red (0.84.0):** 100 al día por sitio (antes 20: los operadores móviles y las oficinas comparten la dirección, y a la persona 21 se le cerraba el chat hasta el día siguiente). Pasado el tope, el **`429`** trae `verify`, un sello firmado: el navegador (plugin 0.1.30) le pide a la persona un toque y repite el mensaje con `human` = ese sello, que vale una vez, para esa red y sitio, y nunca antes de un segundo. Confirmando entran hasta 300 más; después `verify` llega en null. Un chat anterior muestra lo de siempre («Espera un momento y toca para reintentar»). Mientras tanto, si el chat ofrece WhatsApp, el botón queda a la vista.

#### `GET /p/{public_key}/chat/messages?t=<chat_token>&after=<cursor>&seen=1&page_url=&page_title=&v=5&live=1`
`{"messages": [{"id", "from": "visitor|agent|person", "name", "text", "at", "options"?, "cards"?, "media"?}], "cursor", "typing", "status": "open|closed", "agent": {"name", "kind": "ai|person"}, "poll_ms", "rated", "known"}`.
- **`v=2`** (el chat de la 0.26.0, `docs/diseno/chat-web.md` §7.3): un saliente con opciones trae el texto sin la lista numerada y `options: [{n, title}]`; los enlaces a productos del catálogo o el enlace para comprar o pagar traen `cards` (`{kind: "product", url, title, image?, price, regular_price?, currency?, out_of_stock?}` o `{kind: "cart"|"payment", url}`, hasta 3, con la misma URL rastreada del texto). Sin `v=2`, el texto completo y sin `options` ni `cards`, como en la 0.21.0.
- **`v=3`** (el chat del plugin 0.1.11, hub 0.32.0; incluye todo lo de `v=2`): cada mensaje trae `media`, null o `{type: "image"|"document", url, name}` (`name` solo en un documento): la foto o el PDF que mandó el negocio. La `url` es https y firmada; se renueva en cada consulta, así un chat que se abre días después sigue mostrando el archivo. La foto de un producto que ya va en su tarjeta llega en `media: null`. Con `v=2` o sin versión, el enlace al archivo va al final de `text` («Foto: url» o «nombre.pdf: url»).
- **`v=4`** (el chat del plugin 0.1.24, hub 0.72.0; incluye lo de `v=3`): trae `live`, null o la dirección de la conexión abierta (`//<mismo dominio>/.well-known/mercure?topic=urn:igr:chat:cnv_…&authorization=<permiso>`, EventSource de solo lectura para esa conversación, 1 hora). Cada aviso llega sin datos y solo dice que hay que volver a consultar. Con la conexión abierta el navegador manda `live=1`: `poll_ms` pasa a 60.000 (15.000 mientras espera respuesta, 5.000 con `typing`) y `live` va en null (`docs/diseno/chat-web.md` §9).
- **`v=5`** (el chat del plugin 0.1.31, hub 0.90.0; incluye lo de `v=4`): trae `check`, el paso en el que va «Comprobar quién es» o null. Si lo que se comprobó ya venció (`check.locked`), `messages` llega vacío y `status` en `open`; un chat anterior recibe `401`. Un hub anterior a la 0.90.0 no manda `check`.
- `rated` (cerrado y ya calificado desde el último cierre) y `known` (ya hay cómo escribirle) desde la 0.26.0.
- Sin `after`, los últimos 50; con `after`, los posteriores y lo que el equipo envió y todavía no había llegado. Solo los mensajes del visitante y los enviados a él: nunca notas, eventos, instrucciones para la IA ni mensajes fallidos.
- Lo recibido pasa a `delivered`, y a `read` con `seen=1` (el chat abierto y a la vista).
- `poll_ms`: 2.000 mientras se espera una respuesta, 8.000 con el chat a la vista, 30.000 si no.
- `page_url` y `page_title` (opcionales): la página en la que sigue el visitante, para «En la web ahora» de la bandeja (por CORS el `Referer` solo trae el origen). En una web que cambia de página sin recargar (0.95.0) el chat sigue abierto y la siguiente consulta ya trae la nueva.
- **`401`** `{"error": "chat_expired"}`. Límites: 120 por minuto por IP y 40 por navegador.

#### `POST /p/{public_key}/chat/contact`
`{"chat_token", "aid", "name", "email", "phone", "consents": {"email": true, "whatsapp": false}}` → **`200`** `{"ok": true}`.
- `CaptureContact` con origen `web_chat:wg_…` y la prueba de cada casilla. El correo o el teléfono se unen al contacto de la conversación **solo si no son de otro contacto**; si lo son, el dato y el consentimiento quedan en ese contacto y no se fusiona nada (la fusión la decide el equipo).
- **`422`** `{"ok": false, "error": "invalid_request", "message"}` sin ningún dato o con uno inválido (teléfono en E.164 del país del negocio); **`401`** `{"ok": false, "error": "chat_expired"}`. Límites: 30 por minuto por IP y 8 por navegador.

#### `POST /p/{public_key}/chat/rating` (0.26.0)
`{"chat_token", "aid", "score": 1..5}` → **`200`** `{"ok": true}`. «¿Cómo te atendimos?» al cerrar el chat (`docs/diseno/chat-web.md` §7.4): una por cierre (calificar otra vez el mismo cierre cambia el puntaje) y queda como el evento `visitor_rating` de la conversación.
- **`409`** `{"ok": false, "error": "not_closed"}` si el chat no está cerrado; **`422`** `{"ok": false, "error": "invalid_request", "message"}` fuera de 1 a 5; **`401`** `{"ok": false, "error": "chat_expired"}`. Límites: 30 por minuto por IP y 8 por navegador.

#### Comprobar quién es (0.90.0, plugin 0.1.31, `docs/diseno/chat-web.md` §10)
Tres `POST` con las reglas de arriba. Con el interruptor apagado `check` siempre llega en null: el navegador no los llama ni baja `igr-w-verify.js`. `widgets.json` no dice si está prendido. **Ninguna respuesta dice si ese correo o ese número es de alguien.**

`check`, lo que la tarjeta muestra ahora (null: nada):
```jsonc
{ "step": "to",     "via": ["email", "whatsapp"], "locked"?: true }                       // que escriba su correo o su WhatsApp; `via`, por dónde puede llegar
{ "step": "code",   "via": […], "channel": "email|whatsapp", "to": "a•••@correo.co",      // que escriba el código
                    "left": 5, "expires_in": 600, "resend_in": 30, "locked"?: true }        // intentos y segundos; en 0, ese código ya no sirve
{ "step": "done",   "channel": "email", "to": "a•••@correo.co", "until": "2027-11-22T15:42:00+00:00" }
{ "step": "locked", "via": […], "channel": "email", "to": "a•••@correo.co", "locked": true }   // pasaron las 24 horas: `again` manda otro al mismo
```
`error` (texto) puede venir en el `check` de `chat/messages`, cuando lo que escribió en el mensaje no sirvió.

- **`POST /p/{public_key}/chat/check`** `{"chat_token", "aid", "to": "ana@correo.co"}`, o `"again": true` para otro código al mismo → **`200`** `{"ok": true, "check"}`.
  - **`422`** `{"error": "invalid_address", "message"}`: no es un correo ni un número, o por ahí no se puede mandar. **`409`** `{"error": "not_asked", "message", "check"}`: nadie se lo pidió (el chat no manda códigos por su cuenta). **`429`** `{"error": "rate_limited", "message", "retry_after", "check"}`: ya pidió los que se pueden. Límites: 30 por minuto por IP y 8 por navegador.
- **`POST /p/{public_key}/chat/check/code`** `{"chat_token", "aid", "code": "482913", "client_id"}` → **`200`** `{"ok": true, "chat_token": "…", "check": {"step": "done", …}}`. El `chat_token` es otro: el de antes ya no abre ese chat. El mismo `client_id`, dentro de 5 minutos, recibe la misma respuesta (el código sirve una vez y la respuesta se pudo perder).
  - **`422`** `{"error": "invalid_code"}` (no son seis números) o `{"error": "wrong_code"}`, con `message` y `check`; **`429`** como arriba. Límites: 30 por minuto por IP y 12 por navegador.
- **`POST /p/{public_key}/chat/check/end`** `{"chat_token", "aid"}` («Ahora no»: se cierra la tarjeta y la conversación sigue) o con `"leave": true` («Salir»: ese navegador empieza otro chat) → **`200`** `{"ok": true, "check"}`. Límites: 30 por minuto por IP y 8 por navegador.
- Los tres: **`401`** `{"ok": false, "error": "chat_expired"}` con un `chat_token` que ya no abre ese chat y **`403`** `{"ok": false, "error": "forbidden"}` a un robot o desde otro dominio.

### 8.5 La línea de código para cualquier web (0.95.0)

Una web sin nuestro plugin (`sites.install = script`: Shopify, Tiendanube, Wix, Webflow, Squarespace o hecha a la medida) carga lo mismo con una línea que se pega una vez (`docs/diseno/en-cualquier-web.md` §2):

```html
<script src="https://growth.imagina.cloud/p/pk_…/web.js" async></script>
```

Con la marca de la agencia, desde su dominio (`WebLine::origin`). No lleva versión, ID ni configuración: lo que se cambia en la app se ve sin volver a pegarla. **Nada va firmado y no hay secreto:** lo que llega por aquí son visitas, formularios y chats, nunca una venta; ningún comando del §6 sale hacia estas webs.

#### `GET /p/{public_key}/web.js`
La línea (`WebLineFile` sobre la plantilla `igr-line.js`): igual para todos los visitantes, menos de 2 KB comprimida. Espera a que el HTML termine de llegar y, si la dirección es de esa web, deja la configuración en `window.igrConfig` y carga `igr-web.js`. **No hace nada** si ya corrió (pegada dos veces, o ejecutada otra vez en cada página), si en la página está el plugin (manda el plugin) o si el dominio no es uno de `sites.domains` (el nombre exacto: con y sin `www` son dos, y la app guarda las dos).

- **La configuración** son las llaves del §7 que tienen sentido fuera de WordPress: `siteId`, `siteKey`, `endpoint`, `platform: "web"`, `consentMode`, `country`, `currency`, `waRef` (los números conectados a la bandeja), `widgetsUrl`, `widgetsJs`, `pixels` y `pixelsJs` (si hay píxeles). Suma `web` (con qué está hecha: `shopify`, `tiendanube`, `wix`, `webflow`, `squarespace` u `other`) y `banner` (los textos de nuestro aviso de cookies, si va). Sale de `SiteConfig::shared()`, lo mismo que lee el plugin en `/v1/s/config`: un ajuste nuevo obliga a decidir si va aquí (`WebLineFileTest`).
- **Caché:** `Cache-Control: public, max-age=300, stale-while-revalidate=1800, stale-if-error=604800` y `ETag`. Un cambio en la app se ve a los pocos minutos (el hub guarda además el archivo un minuto). Mientras llega el nuevo, el navegador usa el que tenía; si nuestro servidor no responde, el CDN puede entregar el de la última semana.
- **Nunca responde un error:** una clave que no existe, una web desconectada o quitada y una que ya tiene el plugin reciben `200` con el archivo vacío, porque el código se queda pegado en webs que ya no usan la app. Por encima de 240 peticiones por minuto de una misma red, vacío y con `no-store`.

#### `GET /p/js/{version}/{file}`
Los archivos que carga: `igr-web.js`, `igr-widgets.js`, `igr-w-….js`, `igr-pixels.js` e `igr-banner.js`, compilados desde `tracker/` en `hub/resources/web-bundles` (`tracker/CLAUDE.md`). `{version}` cambia si cambia cualquiera (12 caracteres): se guardan un año (`immutable`); con la versión de antes responde el archivo de hoy por cinco minutos. No traen los de Mi cuenta, las reseñas de la ficha, el carrito ni los avisos del navegador: ahí no hay dónde pintarlos.

Las dos rutas van sin sesión ni cookies, las atienden las réplicas de ingesta (`@ingest` del Caddyfile) y llevan `Cross-Origin-Resource-Policy: cross-origin`.

#### Qué hace `igr-web.js` además del script de siempre
- **Qué página es**, sin nadie que se lo diga (en WordPress, `window.igrPage`): por la forma de la dirección en cada plataforma y lo que la web publica para Google (`ld+json`, `og:type`, `product:price:*`). En una duda, `other`. Un precio que no se entiende no se manda. En el pago no se muestra nada nuestro.
- **Webs que cambian de página sin recargar:** cada una cuenta cuando la web la terminó de pintar (hasta 3 segundos), también con atrás y adelante. El chat sigue abierto con lo escrito y los demás widgets siguen sus reglas de página.
- **El permiso de las cookies** (`docs/cumplimiento.md` §3.3): se le pregunta a Shopify, a Wix o a Webflow por su API, o al aviso que lo guardó. Lo que pasa mientras no se sabe espera hasta 15 segundos y sale con la respuesta; si no llega, se cuenta sin identificador.
- **La dirección que se manda** (`context.page.url`) lleva solo lo que se entiende: los UTM y los identificadores de anuncios, lo que se buscó y el ID del producto. Lo demás de la consulta se quita: en una web que no conocemos puede traer datos de una persona.
- **Dentro de una página:** `<div data-igr-slot="form" data-igr-ctx='{"widgetId":"wg_…"}'></div>` (o `quiz`; `quote` con `calculatorId`), lo que en WordPress escribe `[igr_form]`. El panel da la etiqueta lista para copiar. Se vuelve a buscar unos segundos después de cada página, por si la web la pinta tarde.
