# Contrato de eventos y datos que se recogen

> Fuente de verdad del dato. El hub valida cada evento contra su JSON Schema en `hub/resources/schemas/events/<evento>.json`. El connector y el tracker tienen pruebas de contrato contra esos mismos esquemas.
> `schema_version` actual: **27** (el hub acepta de la 1 a la 27; ver §8)

---

## 1. Qué vamos a saber (inventario)

Para orientar bien las estrategias, cada espacio de trabajo debe responder estas preguntas sin trabajo manual.

### 1.1 Sobre cada persona (perfil 360)

| Bloque | Datos | Fuente |
|---|---|---|
| Identidad | nombre, correo, teléfono (E.164), ciudad, departamento o estado, país, idioma, zona horaria, cumpleaños (si lo da) | checkout, registro, formularios, WhatsApp |
| Origen | primera fuente (canal, campaña, anuncio, página de entrada), fuente de la primera compra, respuesta a «¿cómo nos conociste?», quién lo refirió | tracker, atribución nativa de WooCommerce, encuesta, referidos |
| Compras | pedidos, productos, categorías, marcas, ticket promedio, gasto total, primera y última compra, frecuencia, intervalo entre compras, métodos de pago, cupones usados, reembolsos y cancelaciones | WooCommerce |
| Comportamiento | visitas, sesiones, páginas, productos vistos, búsquedas, carritos (activos y abandonados), clics en WhatsApp, teléfono o correo, descargas, tiempo y profundidad de lectura, dispositivo | tracker y eventos de servidor |
| Relación | mensajes recibidos, leídos, clics y respuestas por canal, conversaciones, reseñas, NPS, tickets, citas | hub |
| Preferencias declaradas (zero-party) | respuestas a quiz y encuestas, centro de preferencias (temas, canales, frecuencia), talla, tipo de piel, mascota, etc. (atributos personalizados) | formularios del hub |
| Fidelización | puntos, nivel VIP, saldo, código de referido, referidos logrados | hub |
| Calculado | segmento RFM, CLV histórico y previsto, riesgo de abandono, fecha esperada de próxima compra, afinidad por categoría, sensibilidad a descuentos, rango de precio preferido, mejor hora de contacto, puntaje de interacción, puntaje de lead | `docs/inteligencia.md` |
| Consentimiento | por canal y finalidad, con fuente, versión del texto legal y evidencia | hub |

### 1.2 Sobre cada negocio

- **Ventas:** ingresos, pedidos, ticket promedio, nuevos frente a recurrentes, tasa de recompra, cohortes, estacionalidad, ventas por ciudad.
- **Embudo:** sesiones → vista de producto → carrito → checkout → compra, por canal, dispositivo y método de pago.
- **Productos:** más vistos frente a más vendidos, abandono por producto, productos de entrada, combinaciones, inventario contra velocidad de venta.
- **Búsquedas:** términos más buscados, búsquedas sin resultados (con Imagina Search) y conversión por búsqueda.
- **Canales:** tráfico, conversión, LTV por canal de adquisición, CAC y ROAS (con el gasto importado), asistentes de IA como fuente.
- **Sitios de servicios:** leads por fuente, conversión por formulario, clics a WhatsApp, llamada o correo, tiempo de respuesta y cierre por fuente.
- **Salud técnica:** cambios en el sitio (plugins, tema, versiones) correlacionados con caídas de conversión, y Web Vitals si Imagina Turbo está activo.
- **Mensajería:** rendimiento por flujo y campaña, costo por mensaje e ingreso por mensaje.

---

## 2. Sobre del evento (envelope)

```jsonc
{
  "schema_version": 1,
  "event_id": "0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b7a",   // UUID v7 generado en origen; idempotencia
  "event": "order.paid",                                // nombre del catálogo (§4)
  "occurred_at": "2026-11-17T18:05:00.123-05:00",       // ISO 8601 con zona
  "source": {
    "type": "browser | server | hub | import",          // import = backfill, NO dispara flujos
    "platform": "woocommerce | wordpress | web | hub",
    "site_id": "st_01J...",
    "sdk": "connector/1.0.0 | tracker/1.0.0"
  },
  "identity": {
    "anonymous_id": "c3b0f4a2-...",                     // cookie _igr_aid
    "session_id": "s_8f2a...",                          // cookie _igr_sid (30 min)
    "customer_ref": "wc:1234",                          // id en la plataforma, si existe
    "email": "ana@ejemplo.com",                         // solo en eventos de servidor
    "phone": "+573001234567",                           // E.164, solo en servidor
    "link_token": "lt_..."                              // _igr de un enlace del hub, si vino de un mensaje
  },
  "context": {
    "page": { "url": "...", "path": "/producto/x", "title": "...", "referrer": "https://l.wl.co/..." },
    "page_type": "home | product | category | cart | checkout | thankyou | search | account | blog | landing | other",
    "utm": { "source": "", "medium": "", "campaign": "", "content": "", "term": "", "id": "" },
    "click_ids": { "fbclid": "", "gclid": "", "gbraid": "", "wbraid": "", "ttclid": "", "msclkid": "", "li_fat_id": "" },
    "ad_cookies": { "fbp": "", "fbc": "", "ga_client_id": "", "ttp": "" },
    "first_touch": { /* mismo formato utm + click_ids + referrer + landing, persistido 90 días */ },
    "last_touch": { /* último contacto no directo, mismo formato (cookie _igr_src) */ },
    "device": { "type": "mobile | tablet | desktop", "os": "", "browser": "" },  // el hub lo deriva del UA
    "consent": { "analytics": true, "marketing": false, "source": "wp-consent-api | complianz | cookieyes | shopify | none" },   // quién lo contestó (abajo)
    "locale": "es-CO",
    "currency": "COP",
    "ip": "x.x.x.x",       // solo en tránsito: el hub deriva el geo y la descarta; nunca se guarda
    "user_agent": "..."    // solo en tránsito
  },
  "properties": { /* específicas del evento (§4) */ },
  "encrypted": { "alg": "...", "data": "..." }          // obsoleto desde la v6: nadie lo envía (se acepta por compatibilidad)
}
```

`page.url` y `page.referrer` (y el `referrer` de `first_touch`/`last_touch`) llegan sin claves de pedido, tokens,
códigos, contraseñas, firmas ni correos (`tracker/CLAUDE.md` §4); la forma no cambia y `schema_version` sigue igual.

### Reglas

- `event_id`: UUID v7 generado en origen. Para eventos ligados a un objeto se usa un ID determinista, para que los reintentos no dupliquen: `uuidv5(site_id + ':order:' + order_id + ':paid')`.
- Los eventos de navegador **nunca** traen correo ni teléfono. La identidad se resuelve en el servidor.
- Los eventos de servidor leen `_igr_aid`, `_igr_sid`, `_igr_src` (primer y último contacto), `_fbp`, `_fbc`, `_ga` y `_ttp` de las cookies de la petición, cuando existen, y los adjuntan.
- **`consent.source`** dice a quién le contestó la persona (hasta 40 caracteres, lista abierta): `wp-consent-api`, el aviso (`complianz`, `cookieyes`, `cookiebot`, `cookie-notice`, `moove`, `borlabs`, `iubenda`, `wp-cookie-consent`), el nuestro (`igr-banner`) y, desde la 0.95.0 en las webs con la línea de código, `shopify`, `wix`, `webflow` y `onetrust`. `none` es que nadie contestó, aunque se mida o se permitan anuncios porque así lo configuró la tienda: el hub solo guarda como consentimiento lo que dijo una persona (`ProjectConsents::projectBanner`).
- **Una web sin nuestro plugin** (0.95.0, `source.platform = web`) no sabe el ID de sus productos. El navegador manda el que publica la página y el hub, antes que nada, lo cambia por el del producto de su catálogo que tenga esa dirección (`Ingest\Pipeline\ViewedProduct`): `product.viewed.product_id` y, en `page.viewed`, `object_id`, `object_type` y `page_type`. Si no lo encuentra, queda como llegó.
- `source.type = import` marca el backfill: se guarda y alimenta la analítica, pero no dispara flujos ni conversiones hacia anuncios.
- Eventos personalizados: prefijo `custom.` (por ejemplo, `custom.cotizacion_solicitada`). Las propiedades son libres pero con un máximo de 50 claves y 8 KB.
- Tamaño máximo por evento: 32 KB. Lote de servidor: hasta 500 eventos o 1 MB comprimido.
- Los esquemas viven en `hub/resources/schemas/events/`: `_envelope.json` (sobre), `_defs.json` (tipos compartidos, incluido el objeto `order` de §5) y un archivo por evento que describe sus `properties`, con `examples` válidos y `x-invalid-examples` para las pruebas de contrato. Los `custom.*` usan `custom.json`.
- El detalle de transporte, firma y respuestas está en `docs/api-connector.md`.

---

## 3. Endpoints de ingesta

| Endpoint | Quién llama | Autenticación | Notas |
|---|---|---|---|
| `POST https://growth.imagina.cloud/v1/b` (o el host de `IGR_INGEST_URL`) | tracker | clave pública del sitio + verificación de `Origin` contra los dominios del sitio | CORS, `sendBeacon`, lote ≤ 20 eventos, límite por IP y por sitio |
| `POST https://growth.imagina.cloud/v1/s` (o el host de `IGR_INGEST_URL`) | connector | `X-IGR-Site`, `X-IGR-Signature: t=<unix>,v1=<hex hmac_sha256(secret, t + "." + body)>`, ±300 s | gzip, lote ≤ 500 |
| `POST https://t.<dominio-cliente>/v1/b` | tracker | igual que `/b` | dominio de seguimiento propio por CNAME (Fase 3). Caddy emite el TLS bajo demanda |

**Respuesta:** `202 {"accepted": n, "rejected": [{"event_id": "...", "reason": "schema"}]}`. Un rechazo por esquema no se reintenta; un 5xx sí.

**Qué acepta `/v1/b`:** la clave pública está en el HTML de cada página, así que el navegador solo informa navegación:
los eventos de §4.1 (`page.viewed`, `page.engaged`, `product.viewed`, `category.viewed`, `search.performed`,
`cta.clicked`, `widget.shown`, `widget.submitted`, `widget.closed`, `recommendation.viewed`, `recommendation.clicked`,
`banner.viewed`, `banner.clicked`, `identify`) y `custom.*`. Cualquier otro se rechaza
con `not_allowed`, también en el worker si ya estaba en el stream (`App\Ingest\Schema\BrowserEvents`). Pedidos,
carritos, clientes, formularios, reseñas y catálogo solo llegan firmados por `/v1/s`. `checkout.contact_captured`
(v6) también: lo envía el plugin desde el servidor con el dato en `identity` (§4.2).

**Fechas:** un `occurred_at` más de 5 minutos en el futuro (reloj adelantado) se reemplaza por la hora de recepción,
en cualquier origen. Del navegador, un evento de hace más de 7 días se rechaza con `stale`; la importación del plugin
sí trae historia.

---

## 4. Catálogo de eventos

Convenciones: `objeto.acción` en inglés y en pasado. Montos en la moneda del pedido, como decimal en texto (`"159900.00"`). Los IDs de productos y pedidos son los externos de la plataforma, en texto.

### 4.1 Navegación (tracker)

| Evento | Cuándo | Propiedades |
|---|---|---|
| `page.viewed` | cada página | `page_type`, `object_id?`, `object_type?` (`product`, `product_cat`, `post`…) |
| `page.engaged` | una vez por página: ≥ 30 s visible o ≥ 50% de scroll | `seconds_visible`, `max_scroll_pct` |
| `product.viewed` | página de producto | `product_id`, `variation_id?`, `sku`, `name`, `category_ids[]`, `price`, `currency`, `in_stock` |
| `category.viewed` | página de categoría | `category_id`, `name` |
| `search.performed` | búsqueda en el sitio (`?s=` o Imagina Search) | `query`, `results_count?`, `engine` (`wp`, `wc`, `imagina_search`) |
| `cta.clicked` | clic en `tel:`, `mailto:`, `wa.me`, `api.whatsapp.com`, `whatsapp://`, descargas (pdf, doc, xls, zip) o un elemento con `data-igr-cta` | `kind` (`whatsapp`, `phone`, `email`, `download`, `custom`), `target`, `label`, `wa_ref?` (token de atribución, ver §6) |
| `widget.shown` / `widget.submitted` / `widget.closed` | popups, formularios, quiz y barras del hub | `widget_id`, `variant`, `kind` |
| `recommendation.viewed` (v9) | un bloque de recomendaciones de la tienda (M16) se vio de verdad: la mitad o más en la pantalla; una vez por bloque y por carga | `kind` (`para_ti`, `bought_together`, `recently_viewed`, `best_sellers_category`, `trending`, `complete_cart`), `product_ids[]` (los que se mostraron, 1 a 12) |
| `recommendation.clicked` (v9) | clic en un producto de ese bloque, antes de navegar | `kind`, `product_id`, `position` (1 a 12) |
| `banner.viewed` (v9) | un banner del hub (M16) se vio de verdad, una vez por carga | `banner_id` (`bn_…`), `placement` (`top`, `account`) |
| `banner.clicked` (v9) | clic en el botón del banner, antes de navegar | `banner_id`, `placement` |
| `identify` | llamada explícita (login detectado, enlace con `_igr`) | `method` (`login`, `link_token`, `form`), `token?` (v2: token firmado por el sitio, `api-connector.md` §7) |

### 4.2 Comercio (connector, servidor)

| Evento | Hook de origen (ver `connector/CLAUDE.md`) | Propiedades clave |
|---|---|---|
| `cart.item_added` | `woocommerce_add_to_cart` | `cart_token`, `product_id`, `variation_id?`, `qty`, `price`, `cart_total` |
| `cart.item_removed` | `woocommerce_cart_item_removed` | `cart_token`, `product_id`, `variation_id?`, `qty`. El hub quita solo esa opción: las otras tallas del mismo producto siguen (0.78.0) |
| `cart.updated` | `woocommerce_cart_updated` (con *throttle* de 30 s, menos al quitar algo: plugin 0.1.27) | `cart_token`, `items[]`, `subtotal`, `coupons[]`, `currency` |
| `checkout.started` | carga del checkout clásico o de bloques | `cart_token`, `subtotal`, `items_count` |
| `checkout.contact_captured` | v6. Un invitado escribe un correo o un teléfono válido en el checkout: clásico en `woocommerce_checkout_update_order_review`, bloques en `woocommerce_store_api_cart_update_customer_from_request`. Solo si el espacio de trabajo activó la captura temprana (`cumplimiento.md` §3.2) y con el aviso junto al campo. *Debounce* de 20 s (el último valor gana) y una vez por carrito y dato | `has_email`, `has_phone`, `cart_token?`, `checkout?` (`classic`, `blocks`). El correo y el teléfono van en `identity`, **nunca** en `properties`. El hub lo rechaza (`not_allowed`) si la opción está apagada, une el carrito con el contacto (la captura más nueva gana) y no crea consentimiento de marketing |
| `order.created` | `woocommerce_new_order` / `woocommerce_store_api_checkout_order_processed` | `order` (§5) |
| `order.paid` | pasa a un estado pagado (`processing`, `completed` o estados pagados configurables) por primera vez | `order` (§5) |
| `order.status_changed` | `woocommerce_order_status_changed`; con `to: trash` y sin foto, el pedido se borró o fue a la papelera, y con `from: trash`, lo restauraron (plugin 0.1.27) | `order_id`, `from`, `to`, `order?` |
| `order.updated` (v19) | el pedido cambió sin cambiar de estado: total, productos, cupones, envío o datos de la persona. Lo encuentra una tarea cada 5 minutos o la revisión de la noche (plugin 0.1.27) | `order_id`, `reason` (`edited`, `review`), `order` (§5). Pone el pedido al día; no es una venta nueva: no dispara automatizaciones, conversiones ni puntos |
| `order.completed` | estado `completed` | `order_id`, `order?` |
| `order.cancelled` / `order.failed` | estados correspondientes | `order_id`, `reason?`, `order?` |
| `order.refunded` | `woocommerce_order_refunded` | `order_id`, `refund_id`, `amount`, `is_partial`, `reason?`, `refunded_at?`, `items[]?`, `order?` |
| `order.payment_pending` | lleva 20 minutos `pending` u `on-hold` sin pagarse, con cualquier pasarela (PSE, Efecty, Nequi, tarjeta, transferencia…); nunca contraentrega, y una vez por pedido (plugin 0.1.25; antes, apenas quedaba así y solo con un método manual) | `order_id`, `payment_method`, `total`, `currency?`, `pay_url?` (la página de pago, o la de gracias si está `on-hold`), `pay_instructions?` (v17: los datos para pagar que la tienda ya muestra en esa página, hasta 500; no se guardan en ClickHouse), `order?` |
| `coupon.applied` | `woocommerce_applied_coupon` | `cart_token`, `code` |
| `customer.registered` | `user_register` (rol cliente) / `woocommerce_created_customer` | `customer_ref`, `first_name`, `last_name`, `email`, `phone?`, `marketing_optin?`, `billing?` (ciudad, estado, país), `registered_at?`, `locale?` |
| `customer.updated` | `profile_update`, `woocommerce_customer_save_address` | `customer_ref`, `changed[]` y solo los campos que cambiaron |
| `customer.logged_in` | `wp_login` | `customer_ref` |
| `review.submitted` | comentario `review` aprobado (`comment_post`, `wp_set_comment_status`) | `product_id`, `rating`, `verified_owner`, `review_id`, `status`, `body?` y `author_name?` (v19: no se guardan en ClickHouse, solo en `reviews`) |
| `review.updated` (v19) | la tienda cambió una reseña que está a la vista, la retiró o la volvió a mostrar (`edit_comment`, `transition_comment_status`, `delete_comment`; plugin 0.1.27) | `product_id`, `rating`, `review_id`, `status` (`approved`, `pending`, `spam`, `trash`), `verified_owner?`, `created_at?`, `body?`, `author_name?`. Sin identidad: no es otra reseña ni dispara nada |
| `subscription.created` / `.renewed` / `.renewal_failed` / `.cancelled` / `.expired` | hooks de WooCommerce Subscriptions (desde el plugin 0.1.16, `Collectors\SubscriptionCollector`): `woocommerce_checkout_subscription_created`, `woocommerce_subscription_renewal_payment_complete`, `woocommerce_subscription_renewal_payment_failed`, `woocommerce_subscription_status_cancelled` y `woocommerce_subscription_status_expired`. La importación histórica envía `subscription.created` con la misma clave | `subscription_id`, `status`, `next_payment_at`, `total`, `currency?`, `billing_period?`, `customer_ref?`, `parent_order_id?`; v12: `renewal_order_id?` (el pedido de renovación, en `.renewed` y `.renewal_failed`) y `pay_url?` (solo en `.renewal_failed`: el enlace para pagar la renovación a mano, https, o null si no necesita pago). La identidad, como en los pedidos: `customer_ref`, correo y teléfono de facturación |
| `subscription.cancel_requested` / `.paused` / `.reactivated` (v22) | `woocommerce_subscription_status_updated` (`Collectors\SubscriptionCollector`, plugin 0.1.28): pasa a `pending-cancel` (pidió cancelar y sigue activa hasta que acaba lo que ya pagó); pasa de `active` a `on-hold` a mano (la espera de un cobro no es una pausa: el cobro programado o un pedido suyo sin pagar); vuelve a `active` desde `pending-cancel` o desde una pausa. Solo si el hub anuncia la 22 | las mismas de `subscription.cancelled` |
| `shipment.updated` (v13) | un pedido recibe una guía o cambia su estado en un plugin de seguimiento (desde el plugin 0.1.17, `Collectors\ShipmentCollector`): `woocommerce_after_order_object_save` y `added_post_meta` / `updated_post_meta` de las metas de seguimiento, revisado en `shutdown` sin HTTP. Lee WooCommerce Shipment Tracking, TrackShip, AfterShip y YITH Order Tracking, las metas genéricas (`_tracking_number`, `_tracking_provider`, `_tracking_url`) y el filtro `igr_shipment_trackings` para otros plugins (filtro `igr_tracking_meta_keys` para sumar metas). Cada guía con su estado sale una vez (meta `_igr_shipments_sent`), hasta 5 por pedido y solo de pedidos de los últimos 60 días; nunca de pedidos cancelados, fallidos o en borrador | `order_id`, `number?`, `tracking_number`, `carrier?`, `tracking_url?` (http o https), `status` (`shipped`, `in_transit`, `out_for_delivery`, `delivered`, `exception` o `returned`; una guía nueva sin estado es `shipped`), `detail?` (el estado original cuando no coincide, como `available_for_pickup`) y `source` (`wc_shipment_tracking`, `aftership`, `yith`, `generic` o `filter`). La identidad la pone el pedido ya ingerido: el hub no crea un contacto por un envío |

### 4.3 Catálogo (connector)

| Evento | Propiedades |
|---|---|
| `catalog.product_upserted` | producto completo: `product_id`, `parent_id?`, `type`, `sku`, `name`, `slug`, `permalink`, `image_url`, `category_ids[]`, `brand?`, `gtin?` (v15: GTIN, UPC, EAN o ISBN, solo dígitos, de 8 a 14; `null` si no hay o no es válido), `price`, `regular_price`, `sale_price?`, `stock_status`, `stock_qty?`, `rating_avg`, `rating_count`, `status`, `cost?` (COGS nativo de WooCommerce o un plugin conocido), `hash`; v22 (plugin 0.1.28, no en las variaciones ni en ClickHouse): `short_description?` (hasta 600), `description?` (el comienzo de la larga, hasta 1.500), `attributes?` (`[{name, values[]}]`, los que se ven en la ficha, hasta 20 × 20) y `tags?` (hasta 20), en texto plano |
| `catalog.product_deleted` | `product_id` |
| `catalog.stock_changed` | `product_id`, `from_status`, `to_status`, `qty?` |
| `catalog.price_changed` | `product_id`, `from`, `to` |
| `catalog.category_upserted` | `category_id`, `parent_id?`, `name`, `slug`, `hash?` (del contenido; el hub lo devuelve en la conciliación de `/v1/s/catalog/hashes`) |
| `catalog.category_deleted` | `category_id` |

### 4.4 Formularios y servicios (connector)

| Evento | Origen | Propiedades |
|---|---|---|
| `form.submitted` | CF7, WPForms, Gravity, Fluent Forms, Elementor Forms, JetFormBuilder, Formidable, formularios del hub | `form_plugin`, `form_id`, `form_name`, `fields` (mapeados: `email`, `phone`, `first_name`, `last_name`, `company`, `city`, `message`, `service`, `budget`, y desde la v17 `event_date`, `event_name`, `event_url` y `recording_url`), `answers` (v17: todas las respuestas con la pregunta que vio la persona; cifradas en el hub, nunca en ClickHouse), `page_path`, `consents{}`. Las **páginas de captura del hub** (`/p/{slug}`, M12) lo emiten desde el hub con `source.type = hub`, `form_plugin = igr_landing`, `form_id = lp_…` y `consents` con `email_marketing`, `whatsapp_marketing` y `sms_marketing`: dispara flujos, segmentos y webhooks como cualquier formulario, pero no crea un lead de origen `form` (la página ya crea el suyo con origen `landing`) ni sale como conversión a anuncios |
| `lead.created` | hub, a partir de `form.submitted` o de un chat entrante (WhatsApp, Messenger, Instagram o el chat de la web) con intención de compra | `lead_source`, `score` |
| `appointment.booked` / `.rescheduled` / `.confirmed` (v8) / `.cancelled` / `.completed` / `.no_show` | agenda del hub | `appointment_id`, `service_id`, `starts_at` |
| `package.purchased` / `.used` / `.expiring` / `.finished` / `.expired` (v24) | agenda del hub | `purchase_id`, `package_id` |
| `case.opened` / `.updated` / `.resolved` (v25) | casos del hub | `case_id`, `number`, `kind` |
| `quote.requested` | cotizador del hub | `quote_id`, `items`, `estimated_total` |
| `quote.sent` (v8) | hub: el cotizador mostró el precio, el lead entró a una etapa de cotización o le mandaron una cotización con renglones (v26) | `source`, `lead_id`, `quote_id?`, `stage?`, `value?` |
| `quote.viewed` / `.accepted` / `.declined` (v26) | la página de la cotización, el equipo o su pago | `quote_id`, `number`, `version`, `value` |

### 4.5 Sitio (connector)

| Evento | Hook | Propiedades |
|---|---|---|
| `site.changed` | `activated_plugin`, `deactivated_plugin`, `upgrader_process_complete`, `switch_theme`, versión de WP o WC | `change` (`plugin_activated`…), `name`, `from_version?`, `to_version?` |
| `site.heartbeat` | cada hora | `wp_version`, `wc_version`, `php_version`, `plugin_version`, `outbox_pending`, `last_error?` |

### 4.6 Mensajería, consentimiento y relación (generados en el hub)

Los que ya tienen esquema (Fase 1): `survey.answered` (`survey_id`, `kind`, `answer`, `other?`, `score?`, `order_id?`), `segment.entered` / `segment.exited` (`segment_id`, `segment_name`, `is_system`), `consent.granted` / `consent.revoked` (`channel`, `purpose`, `source`, `legal_text_version?`) y `conversion.delivered` (`platform`, `status`, `source_event_id`, `conversion`). **Ningún sitio puede enviarlos**: el hub los rechaza con `unknown_event` en `/v1/s` y `/v1/b`.

Los de la Fase 2 (v3): `cart.abandoned` (`cart_id`, `cart_token`, `items[]`, `subtotal`, `currency`, `items_count`, `checkout_started`, `minutes_inactive`, `restore_url`, que no va si pasa de 2.000 caracteres —un carrito con decenas de productos—: el recordatorio lo arma con el carrito, 0.84.0), `message.*` (`message_id`, `channel`, `kind`, `source_type`, `source_id?`, `flow_id?`, `campaign_id?`, `template_id?`, `provider?`, más `is_mpp` en `opened`, `url` y `link_code` en `clicked`, `button_payload` o `keyword` en `replied`, `reason` y `error_code` en `failed`, `bounce_type` en `bounced`, `scope` y `via` en `unsubscribed`), `whatsapp.inbound` (`message_id`, `type` —desde la v22 también `order`, un pedido del catálogo de WhatsApp—, `button_payload?`, `keyword?`, `wa_ref?`, `ctwa_clid?`, `referral_source_type?`, `referral_source_id?`; **nunca el texto**), `flow.entered` y `flow.exited` (`flow_id`, `run_id`, `version`, `is_holdout`, `reason` al salir). Los mensajes y las respuestas no guardan su texto en ClickHouse.

Desde la v10 (0.44.1), `message.*` acepta en `channel` los canales `email`, `whatsapp`, `sms`, `messenger` e `instagram` (los de Messenger e Instagram llegaban con la Fase 5 y el esquema los rechazaba) y en `source_type` también `call`, `loyalty`, `referral`, `wallet`, `widget` y `comment_reply` (la respuesta privada a un comentario de Instagram o Facebook). El chat de la web (`web`) no emite `message.*`. Las listas son `MessageEvents::CHANNELS` y `MessageEvents::SOURCE_TYPES`, y una prueba revisa que todo `sourceType` que escribe el hub esté en ellas.

Los de la Fase 3 (v4):
- `points.earned`: `ledger_id`, `points`, `balance_after`, `status` (pending o confirmed), `reason`, `ref_type`, `ref_id` y `expires_at`.
- `points.redeemed`: `points`, `reward_kind` y `coupon_code`.
- `points.expired`.
- `tier.changed`: `from`, `to` y `direction`.
- `wallet.credited` y `wallet.debited`: `amount`, `currency`, `balance_after` y `reason`.
- `referral.shared`: `channel`.
- `referral.converted`: `referral_id`, `order_id` y `referrer_contact_id`.
- `review.requested`: `request_id`, `order_id` y `channel`.
- `review.collected`: `review_id`, `rating`, `has_media` y `source`. **Sin el texto de la reseña.**
- `nps.answered`: `score` y `category`.
- `product_watch.created` y `product_watch.notified`: `product_id` y `kind`.

Los de la Fase 5 (v5), solo del hub (ningún sitio los puede enviar):
- `lead.created`: `lead_id`, `origin` (form, whatsapp, messenger, instagram, web_chat, email, quote, booking, manual, api, landing, meta_lead_ads, google_lead_form o linkedin_lead_form; `messenger` e `instagram` desde la v7; `landing`, `meta_lead_ads` y `google_lead_form` desde la v8; `linkedin_lead_form` desde la v16; `web_chat` desde la v18; `email` desde la v29), `service`, `score`, `temperature` (cold, warm o hot), `channel` y `form_id` (`landing:lp_…`, `meta:<id del formulario>`, `google:<id del formulario>` o `linkedin:<id del formulario>` en los orígenes de los anuncios).
- `lead.stage_changed`: `lead_id`, `from`, `to`, `by` (user, system, ai o api) y, desde la v11 (0.46.0), `pipeline_id` (el embudo, `lpl_…`; opcional), para que un flujo se dispare solo con la etapa de un embudo («Crear automatización al entrar»). Al **deshacer** un cambio (0.84.0) solo lo reciben los webhooks, con la etapa en la que quedó: no dispara automatizaciones ni se guarda como evento.
- `lead.won`: `lead_id`, `value`, `currency`, `days_to_win` y `service`. Es la **conversión offline** que va a Meta y a Google (M18). Una venta lo emite una sola vez (0.84.0): ni pasar de una etapa ganada a otra ni sacar un lead y devolverlo por la misma venta lo repiten.
- `lead.lost`: `lead_id`, `reason` (el motivo como se lee: «Es caro · Pidió 30% de descuento») y, desde la v26 (0.92.0), `reason_key`: la clave del motivo en la lista del negocio, que no cambia aunque le cambien el nombre; null si solo se escribió un texto.
- `appointment.booked`: `appointment_id`, `service_id`, `service_name`, `staff_id`, `starts_at`, `duration_min`, `location` (`onsite`, `online`, `phone` o `whatsapp`), `channel` y `lead_id`; si el servicio tiene precio, también `paid`, `price` y `currency` (v20). Si se reservó con un anticipo, `price` es lo que pagó y van `total` (lo que vale) y `balance_due` (lo que falta), v23. Si usa una sesión de un paquete, van `package_id` y `sessions_left` (las que le quedan) y no van `paid`, `price` ni `currency`, v24. Si el servicio se paga antes, sale cuando entra el pago y nace la cita: una hora apartada sin pagar no emite nada.
- `appointment.rescheduled`: `from_starts_at` y `starts_at`. `appointment.cancelled`: `by` y `reason` (`refunded`: devolvieron el pago y la cita se canceló sola, v20). `appointment.completed` y `appointment.no_show`.
- `quote.requested`: `quote_id`, `calculator_id`, `calculator_name`, `estimate_min`, `estimate_max`, `currency` y `lead_id`.

Negocios sin tienda (v8, rediseño v2 §11.4), solo del hub:
- `appointment.confirmed`: `appointment_id`, `service_id`, `starts_at` (la hora de la cita al confirmarla) y `by` (contact, staff o system). Sale al confirmar la cita por el botón o el texto «Confirmo» de WhatsApp, por el enlace de la cita o desde el panel; una vez por hora de la cita (si se reprograma y se vuelve a confirmar, sale otra). Es la meta del flujo 23 «Confirmación de cita». Una cita que se paga antes nace confirmada (0.79.0): solo sale `appointment.booked` con `paid: true`, y no entra a ese flujo.
- `package.*` (v24, 0.83.0), siempre con `purchase_id`, `package_id` y `package_name`: `package.purchased` lleva `sessions`, `amount`, `currency`, `source` (inbox, booking, api o ai), `manual` y `expires_at`; no sale si se registró sin contar como venta o con una fecha de hace más de dos días, para que cargar lo vendido antes no dispare mensajes. `package.used`: `appointment_id` y `sessions_left`. `package.expiring`: `days_left` (30, 15, 7, 3 o 1), `sessions_left` y `expires_at`. `package.finished`: `sessions`, una vez por compra. `package.expired`: `sessions_lost`. Las citas de un paquete no suman dinero: la venta es la compra.
- `quote.sent`: `source` (`calculator`: el cotizador le mostró el precio estimado a la persona, justo después de `quote.requested`; `stage`: su lead entró a una etapa de cotización, `proposal`, `quoted` u `offer`, desde una que no lo era; `document` (v26): el negocio le mandó una cotización con renglones, o su enlace, con `quote_id` `sqt_…`, su título en `service` y su total), `lead_id`, `quote_id?`, `stage?`, `service?`, `value?` y `currency?`. Dispara el flujo 22 «Cotización sin respuesta» y alimenta las cotizaciones enviadas de los resultados de servicios. La de `document` sale una vez por cotización: cambiarla o mandarla por otro canal no la repite, y si el lead ya tiene una mandada, moverlo a una etapa de cotización no emite otra.
- `quote.viewed`, `quote.accepted` y `quote.declined` (v26, 0.92.0), siempre con `quote_id` (`sqt_…`), `lead_id`, `number`, `version`, `value` (el total de esa versión) y `currency`. `quote.viewed`: la persona abrió su página, uno al día como mucho, con `first`; no cuentan la vista previa que arma un chat, los robots ni el equipo. `quote.accepted`: una vez, con `deposit` (el anticipo acordado) y `by` (`contact`, `staff`: el equipo la anotó, o `payment`: pagó sin pasar por «Aceptar»). `quote.declined`: una vez por versión, con `reason` (la clave del motivo en la lista del negocio; nunca lo que escribió) y `by`. Aceptarla no es una venta: el dinero es `payment_link.paid` o `lead.won`.
- `payment_link.paid` y `payment_link.expired` (v22, 0.80.0): pagaron un enlace de Mercado Pago o Wompi, o venció sin pagar. `payment_link_id`, `kind` (`payment`, `deposit` o, desde la v23, `balance`: el saldo de una cita que se reservó con un anticipo), `amount` (lo pagado o lo que se cobraba), `currency`, `provider` (`mercadopago`, `wompi` o, desde la v23, `manual`: lo que el equipo registró como pagado en el negocio; o, desde la v29, `bank`: una transferencia que avisó el banco por correo y alguien confirmó), `source` (`inbox`, `lead`, `booking`, `api`, `ai` o, desde la v26, `quote`: el pago de una cotización, en línea desde su página o anotado por el equipo) y, al pagar, `payment_method`. Una vez por enlace y sin el concepto, que lo escribe el equipo. El vencido no sale si la persona ya tiene otro enlace por lo mismo (pendiente o pagado), si es el que reserva una cita (la agenda ya avisa que soltó la hora) ni sin persona; el del saldo de una cita sale solo si esa cita todavía debe algo. Los webhooks de los cobros los arma `PublishHubChanges`, no este evento.

Casos y reclamos (v25, 0.91.0), solo del hub, siempre con `case_id` (`case_…`), `number` y `kind` (`request`, `complaint`, `claim`, `return`, `warranty` o `suggestion`). Ninguno lleva lo que contó la persona ni lo que se le contestó:
- `case.opened`: `via` (`chat`, `form`, `agent`: lo abrió la IA, `team`: llamó o fue al local, o `api`), `order_id?` (como en todo el contrato, el del pedido en su tienda; con él, el evento sale por el sitio de ese pedido), `appointment_id?` y `due_at`. Una vez por caso.
- `case.updated`: `change`, `status`, `due_at` y `rating?` (solo con `rated`). `change` dice qué cambió para el cliente: `edited` (de qué es), `reviewing`, `waiting`, `added` (la persona agregó algo), `step` (un paso de la devolución o la garantía), `extended` (se le dio más tiempo), `reopened`, `cancelled` (se abrió por error) o `rated`. Una nota del equipo, el responsable y lo que se le escribe no son un cambio del caso y no salen.
- `case.resolved`: `on_time` (se contestó dentro del plazo), `business_days` (los días hábiles que tardó) y `reopened` (cuántas veces se había vuelto a abrir). Una vez por respuesta.
- En las automatizaciones cada caso tiene su recorrido (`Flows\Support\RunSubject`): dos reclamos de la misma persona son dos cosas, y resolver uno no cierra el recorrido del otro.

Envíos (v13, 0.49.0), solo del hub:
- `shipment.status_changed`: `shipment_id` (`shp_…`), `order_id?`, `number?`, `status` (`shipped`, `out_for_delivery`, `delivered` o `exception`: solo los estados que se avisan), `carrier?`, `tracking_number?`, `tracking_url?`, `tracking_page` (la página del envío en el hub, `/envio/{token}`), `detail?` y `source` (`store`: la guía que mandó la tienda en `shipment.updated`; `status`: el pedido pasó a un estado que la tienda marcó como «enviado», como `completed` o `wc-shipped`). Sale una vez por envío y por estado, solo la primera vez que el envío llega a ese estado, nunca hacia atrás (un `in_transit` después de `delivered` no cuenta), nunca por un aviso de más de 48 horas ni por un pedido de más de 30 días, cancelado o reembolsado. Dispara el flujo 37 «Avisos del envío».

Instagram y Messenger (v14, 0.53.0), solo del hub:
- `social.inbound`: `message_id` (`msg_…`), `channel_account_id?`, `channel` (`instagram` o `messenger`), `type` (`text`, `button` —el toque de una pregunta sugerida o de un botón—, `image`, `audio`, `video`, `document`, `share`, `story_reply` —respondió a una historia—, `story_mention` —mencionó al negocio en su historia— u `other`; desde el hub 0.71.1 un sticker de Messenger va como `image`, lo que se comparte con los tipos nuevos de Meta —`ig_post`, `ig_reel`, `post`…— como `share` y una foto o un video temporal como `other`, sin cambiar los valores), `button_payload?` (la pregunta sugerida, `igr_ib_<n>`), `referral_source_type?` (`story`, `ad`…), `referral_source_id?` y `provider`. Sale con cada mensaje que entra por Instagram Direct o Messenger, **nunca con el texto**, igual que `whatsapp.inbound`. Dispara los flujos que responden a una mención o a una respuesta en una historia («Gracias por la mención», con el paso «Responder en el chat»).

Correo que entra (v29, 0.96.0), solo del hub:
- `email.inbound`: `message_id` (`msg_…`), `channel_account_id?` (el buzón, `cha_…`), `reply` (contesta un correo o un mensaje que mandó el negocio), `attachments` (cuántos archivos trae, sin las imágenes que van dentro del texto) y `provider?`. Sin el texto, el asunto ni las direcciones. Sale una vez por correo de una persona que quedó en un chat; un correo automático, un boletín, un rebote, uno marcado como no deseado o uno del mismo negocio no lo genera.

También en la v5, del lado del servidor pero **no** exclusivo del hub:
- `page.vitals`: `page` (URL), `lcp_ms`, `inp_ms`, `cls` y opcionales `ttfb_ms`, `device` (mobile, tablet o desktop) y `samples`. Métricas web reales (p75) que envía Imagina Turbo por la API pública (`POST /api/v1/vitals`, M19), para cruzar la lentitud con la conversión.

Lista completa: `cart.abandoned` (lo marca el job de carritos), `message.queued`, `message.sent`, `message.delivered`, `message.read` (WhatsApp), `message.opened` (correo, con `is_mpp` para las aperturas automáticas de Apple), `message.clicked`, `message.replied`, `message.failed`, `message.bounced`, `message.complained`, `message.unsubscribed`, `whatsapp.inbound` (con `referral` y `ctwa_clid` si viene de un anuncio de clic a WhatsApp, y `wa_ref` si trae token), `social.inbound` (Instagram Direct y Messenger, v14), `email.inbound` (un correo de una persona, v29), `consent.granted`, `consent.revoked`, `segment.entered`, `segment.exited`, `points.earned`, `points.redeemed`, `points.expired`, `tier.changed`, `wallet.credited`, `wallet.debited`, `referral.shared`, `referral.converted`, `review.requested`, `review.collected`, `nps.answered`, `survey.answered`, `product_watch.created`, `product_watch.notified`, `flow.entered`, `flow.exited`, `lead.created`, `lead.stage_changed`, `lead.won`, `lead.lost`, `appointment.booked`, `appointment.rescheduled`, `appointment.confirmed`, `appointment.cancelled`, `appointment.completed`, `appointment.no_show`, `package.purchased`, `package.used`, `package.expiring`, `package.finished`, `package.expired`, `quote.requested`, `quote.sent`, `shipment.status_changed`, `page.vitals` (de Imagina Turbo por la API pública), `conversion.delivered` (a una plataforma de anuncios). Desde el hub 0.87.0, `whatsapp.inbound`, `message.replied` y el `lead.created` que nacen de un chat de WhatsApp que atiende otro asistente (en espera en Meta) quedan en la analítica pero no empiezan automatizaciones (`EventIngested::$startsFlows`); las que ya esperaban a esa persona siguen. En Messenger e Instagram, igual con `message.replied`.

---

## 5. Objeto `order`

```jsonc
{
  "order_id": "1234", "number": "1234", "status": "processing",
  "created_at": "...", "paid_at": "...", "created_via": "checkout | admin | rest-api | store-api",
  "currency": "COP",
  "totals": { "subtotal": "300000.00", "discount": "30000.00", "shipping": "12000.00",
              "tax": "0.00", "total": "282000.00", "refunded": "0.00" },
  "payment_method": { "id": "wompi", "title": "Wompi - PSE", "is_offline": false },
  "shipping_method": { "id": "flat_rate", "title": "Envío nacional" },
  "coupons": ["BIENVENIDA10"],
  "coupon_discounts": [{ "code": "BIENVENIDA10", "amount": "30000.00" }],   // opcional (v17): lo que rebajó cada cupón, con impuestos si los precios los incluyen
  "items": [{
    "item_id": "55", "product_id": "88", "variation_id": "91", "sku": "PNT-AZ-1G",
    "name": "Pintura Azul 1 galón", "category_ids": ["12"], "brand": "Pintuco",
    "qty": 2, "unit_price": "150000.00", "line_total": "300000.00", "cost": "90000.00"   // cost: costo UNITARIO (COGS)
  }],
  "billing": { "first_name": "", "last_name": "", "email": "", "phone": "",
               "city": "Manizales", "state": "CO-CAL", "country": "CO", "postcode": "" },
  "shipping": { "city": "", "state": "", "country": "" },
  "modified_at": "...",                     // última modificación (para no pisar una proyección más nueva)
  "customer_ref": "wc:77",                 // null si es invitado
  "wc_attribution": {                       // atribución nativa de WooCommerce (_wc_order_attribution_*)
    "source_type": "utm | organic | referral | typein | admin",
    "utm_source": "", "utm_medium": "", "utm_campaign": "",
    "session_entry": "", "session_pages": 4, "session_count": 2, "device_type": "Mobile"
  },
  "consents": { "email_marketing": true, "whatsapp_marketing": false, "text_version": "v3" },
  "meta": { /* claves permitidas por el espacio de trabajo, p. ej. campos personalizados del checkout */ }
}
```

**`order?` en los eventos de estado:** los eventos `order.status_changed`, `.completed`, `.cancelled`, `.failed`, `.refunded` y `.payment_pending` llevan opcionalmente la foto completa del pedido. El connector siempre la envía, así la proyección del hub queda al día aunque un evento llegue tarde. El hub no reemplaza una proyección por otra con `modified_at` más viejo.

**Importación histórica:** cada pedido se importa como `order.created` (con `occurred_at` = fecha de creación) y, si ya se pagó, `order.paid` (con `occurred_at` = fecha de pago); cada reembolso como `order.refunded`. Todos con `source.type = import` y la foto actual del pedido.

**Estados pagados por defecto:** `processing`, `completed` y los de los plugins de envío más usados (`shipped`, `partial-shipped`, `in-transit`, `out-for-delivery`, `delivered`; 0.75.0). Cada sitio elige los suyos entre los que tiene la tienda (Conexiones → la tienda → «Ventas y pagos»). Un pedido que ya se pagó sigue contando aunque pase a un estado que no está en la lista; deja de contar solo si queda cancelado, fallido, reembolsado, pendiente de pago o en la papelera, o si el dueño quita de la lista el estado en el que está.

**Contraentrega:** el pedido cuenta como venta cuando pasa a `completed` o a un estado configurado como «entregado y cobrado». Mientras tanto se reporta aparte como «venta por confirmar».

---

## 6. Identidad

### 6.1 Cookies del tracker

| Cookie | Contenido | Duración |
|---|---|---|
| `_igr_aid` | ID anónimo (UUID v4). También en `localStorage` como respaldo | 395 días |
| `_igr_sid` | ID de sesión | 30 min deslizantes |
| `_igr_src` | primer y último contacto (UTM, click IDs, referrer, landing) en JSON compacto | 90 días |

Safari (ITP) limita a 7 días las cookies creadas con JS. Por eso el connector expone un **refresco desde el servidor**: el tracker llama a `/?igr_ping=1` como máximo una vez cada 6 días. El sitio responde `204` con `Set-Cookie` del mismo valor, `Cache-Control: no-store` y la ruta excluida de LiteSpeed, WP Rocket y Cloudflare. Como el sitio usa su propio dominio e IP, la cookie queda como de primera parte.

### 6.2 Resolución (en el hub)

Solo es **determinista**: nunca se unen perfiles por probabilidad. Los identificadores, en orden de fuerza, son:
1. `customer_ref` (cliente registrado en WooCommerce)
2. `email_hash` (SHA-256 del correo normalizado)
3. `phone_hash` (SHA-256 del E.164)
4. `wa_id` (WhatsApp)
5. `link_token` (enlace de un mensaje; enlaza el `anonymous_id` con el contacto)
6. `anonymous_id`

- Un `anonymous_id` que aparece junto a un identificador fuerte se asocia a ese contacto. Los eventos anónimos pasados se atribuyen por la tabla `identity_map` en ClickHouse; no se reescriben.
- Dos contactos que comparten un identificador fuerte se **fusionan** (`merged_into_id`). La fusión queda auditada y se puede revertir hasta 30 días. Desde la 0.75.0 pasa al que queda **todo** lo del absorbido (chats, leads, citas, cotizaciones, puntos, preferencias…; `ContactTables` decide tabla por tabla), con un solo chat por número, y una baja de cualquiera de los dos gana.
- Un `link_token` nunca muestra datos personales en el sitio. Solo vincula para analítica y atribución. Los datos sensibles en pantalla (puntos, saldo) se muestran solo con sesión iniciada.

### 6.3 Atribución de clics a WhatsApp

El tracker agrega al texto prellenado de los enlaces de WhatsApp un token corto, por ejemplo `Hola, me interesa Pintura Azul (ref: K7Q2)`, y envía `cta.clicked` con `wa_ref`. Cuando el mensaje entra por la Cloud API (o por un webhook de Zender), el hub detecta el token y enlaza el número con el `anonymous_id`, la sesión y la fuente. Así las ventas que se cierran por WhatsApp quedan atribuidas al anuncio o la campaña que trajo a la persona. El texto del token se puede configurar y desactivar.

---

## 7. Normalización y hashing para plataformas de anuncios

Según la especificación de Meta y Google, se aplica SHA-256 en minúsculas y sin espacios. El correo se recorta y pasa a minúsculas. El teléfono va en E.164 sin `+` (con `libphonenumber` y el país del espacio de trabajo por defecto). Nombre y apellido van en minúsculas, sin tildes según la plataforma. La ciudad va en minúsculas y sin espacios. El estado o departamento usa el código ISO. El país usa ISO-2 en minúsculas.

**Diferencias por plataforma (implementadas en `App\Domain\Measurement`):**

| Dato | Meta | Google (GA4 / Data Manager) | TikTok | LinkedIn |
|---|---|---|---|---|
| Teléfono | E.164 **sin** `+` | E.164 **con** `+` | E.164 **con** `+` | E.164 **sin** `+` (`SHA256_PHONE`) |
| Nombres | minúsculas, **conserva** tildes (UTF-8) | minúsculas, sin tildes | minúsculas, sin tildes | minúsculas con SHA-256 (`hashedFirstName` y `hashedLastName`, los dos o ninguno) **[verificar]** |
| Departamento | sufijo ISO 3166-2 en minúsculas (`CO-CAL` → `cal`) | igual | igual | no se envía (solo `countryCode` ISO-2) |
| `external_id` | SHA-256 del ID del contacto | igual | igual | no se envía |
| Clic del anuncio | `fbc` | `gclid`, `gbraid`, `wbraid` | `ttclid` | `li_fat_id` → `LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID` |

**[verificar]** con cuentas reales antes del lanzamiento: versiones de API, nombres de campos de Data Manager, nombres de evento de TikTok (`CompletePayment`, `SubmitForm`, `Pageview`) y los eventos que acepta Meta para mensajes de negocio.

LinkedIn (0.66.0) recibe además la empresa (`companyName`) y el cargo cuando se conocen, y `eventId` es el `event_id` del evento: si el Insight Tag manda el mismo ID, LinkedIn no la cuenta dos veces.

**Deduplicación con el píxel:** el `event_id` de la compra se comparte con el navegador mediante una variable inline en la página de gracias (no es dato personal), para que el píxel y la conversión desde el servidor usen el mismo ID.

---

## 8. Versiones del contrato

| Versión | Fecha | Cambios |
|---|---|---|
| 1 | 2026-11-18 | Contrato inicial (cierre de la Fase 0). |
| 2 | 2026-11-19 | `identify.token` (token firmado de `window.igrUser`). Esquemas de los eventos del hub de §4.6 que se usan en la Fase 1. Solo agrega campos opcionales: un evento v1 sigue siendo válido. |
| 3 | 2026-11-20 | Fase 2. `order.cart_token` (el carrito del que salió el pedido) y `cart.updated.restored_from` (carrito restaurado desde un enlace). Esquemas de los eventos del hub de la Fase 2: `cart.abandoned`, `message.*` (11), `whatsapp.inbound`, `flow.entered` y `flow.exited`. Los sitios siguen enviando v2 hasta actualizar el plugin; un evento v2 sigue siendo válido. |
| 4 | 2026-11-21 | Fase 3. `context.referral_code` y `referral_code` en el primer y el último contacto (`?ref=` de referidos y afiliados). Esquemas de los eventos del hub de la Fase 3: `points.earned`, `points.redeemed`, `points.expired`, `tier.changed`, `wallet.credited`, `wallet.debited`, `referral.shared`, `referral.converted`, `review.requested`, `review.collected`, `nps.answered`, `product_watch.created` y `product_watch.notified`. Un evento v3 sigue siendo válido. |
| 5 | 2026-11-23 | Fase 5. Esquemas de los eventos del hub de servicios: `lead.created`, `lead.stage_changed`, `lead.won`, `lead.lost`, `appointment.booked`, `appointment.rescheduled`, `appointment.cancelled`, `appointment.completed`, `appointment.no_show` y `quote.requested`, más `page.vitals` (métricas web de Imagina Turbo por la API pública, M19; se agregó durante la Fase 5, antes de cerrarla, por eso no abre una versión 6). Los sitios no envían nada nuevo: el connector y el tracker siguen en la 4, que sigue siendo válida. |
| 6 | 2026-11-25 | Captura temprana del checkout (auditoría F4): `checkout.contact_captured` pasa a ser un evento del plugin, firmado por `/v1/s`, con el correo o el teléfono en `identity` y los opcionales `cart_token` y `checkout`. Ya no viaja cifrado desde el navegador (`encrypted` queda obsoleto). El connector envía la 6 en todos sus eventos; el tracker sigue en la 4. Un evento v5 o anterior sigue siendo válido. |
| 7 | 2026-11-26 | Leads desde Messenger e Instagram (lote 4): `lead.created.origin` acepta `messenger` e `instagram` (el canal del chat que creó el lead; `channel` lleva el mismo valor). Solo cambia un evento del hub: ningún sitio envía nada nuevo, el connector sigue en la 6 y el tracker en la 4, y un evento v6 o anterior sigue siendo válido. |
| 8 | 2026-11-28 | Negocios sin tienda (rediseño v2 §11.3 y §11.4). **Captación:** `lead.created.origin` acepta `landing` (página de captura alojada en el hub, `/p/{slug}`), `meta_lead_ads` (formularios de clientes potenciales de Meta, Facebook e Instagram) y `google_lead_form` (formularios de clientes potenciales de Google Ads por webhook); `form_id` lleva `landing:lp_…`, `meta:<formulario>` o `google:<formulario>`; las páginas de captura emiten además `form.submitted` desde el hub (`source.type = hub`, `form_plugin = igr_landing`), sin cambiar su esquema. **Eventos nuevos del hub:** `appointment.confirmed` (la cita quedó confirmada) y `quote.sent` (el negocio envió una cotización, una propuesta o una oferta: el cotizador o la etapa del lead). Ningún sitio envía nada nuevo: el connector sigue en la 6 y el tracker en la 4, y un evento v7 o anterior sigue siendo válido. |
| 9 | 2026-12-11 | Recomendaciones y banners medidos (0.30.0, revisión de módulos W5; modulos.md M16): cuatro eventos del navegador, `recommendation.viewed`, `recommendation.clicked`, `banner.viewed` y `banner.clicked` (§4.1), que el hub usa para las vistas, los clics, lo agregado al carrito y las ventas de cada tipo de recomendación y de cada banner. El tracker del plugin 0.1.10 envía la 9 en todos sus eventos; el connector sigue en la 6. Un evento v8 o anterior sigue siendo válido. |
| 10 | 2026-12-14 | Mensajes de Messenger e Instagram (0.44.1): los once `message.*` aceptan `channel` `messenger` e `instagram` y `source_type` `call`, `loyalty`, `referral`, `wallet`, `widget` y `comment_reply` (§4.6). Antes, el estado de un mensaje por esos canales o de esas fuentes se rechazaba y quedaba fuera de los resultados. Solo cambian eventos del hub: ningún sitio envía nada nuevo, el connector sigue en la 6 y el tracker en la 9, y un evento v9 o anterior sigue siendo válido. |
| 11 | 2026-12-14 | El agente por etapa del embudo (0.46.0, modulos.md M18): `lead.stage_changed` suma `pipeline_id` (opcional), el embudo del lead, para los flujos que se disparan al entrar a una etapa de un embudo. Solo cambia un evento del hub: ningún sitio envía nada nuevo, el connector sigue en la 6 y el tracker en la 9, y un evento v10 o anterior sigue siendo válido. |
| 12 | 2026-12-14 | Pedidos desde el chat (hub 0.48.0, plugin 0.1.16): el plugin envía por fin los `subscription.*` de WooCommerce Subscriptions (§4.2), que el contrato tenía desde la Fase 0. `subscription.renewed` suma `renewal_order_id` (opcional, el pedido de renovación) y `subscription.renewal_failed` suma `renewal_order_id` y `pay_url` (opcionales; el enlace es https o null), para cobrar una renovación fallida desde el chat. El connector del plugin 0.1.16 envía la 12 en todos sus eventos (los demás no cambian); el tracker sigue en la 9. Un evento v11 o anterior sigue siendo válido. |
| 13 | 2026-12-15 | Envíos (hub 0.49.0, plugin 0.1.17): el plugin envía `shipment.updated` (§4.2) cuando un pedido recibe una guía o cambia su estado en un plugin de seguimiento, y el hub genera `shipment.status_changed` (§4.6) la primera vez que un envío llega a un estado que se avisa, venga de la tienda o del estado del pedido. El connector del plugin 0.1.17 envía la 13 en todos sus eventos (los demás no cambian); el tracker sigue en la 9. Un evento v12 o anterior sigue siendo válido. |
| 14 | 2026-12-15 | Comentarios e historias (hub 0.53.0): el hub genera `social.inbound` (§4.6) con cada mensaje que entra por Instagram Direct o Messenger (sin el texto), con el tipo `story_reply` o `story_mention` cuando responde o menciona una historia y `button` con `button_payload` cuando toca una pregunta sugerida, para los flujos que reaccionan a eso. Solo cambia un evento del hub: ningún sitio envía nada nuevo, el connector sigue en la 13 y el tracker en la 9, y un evento v13 o anterior sigue siendo válido. |
| 15 | 2026-12-15 | GTIN del catálogo (hub 0.56.0, plugin 0.1.19): `catalog.product_upserted` suma `gtin` (opcional, `string\|null`, solo dígitos, de 8 a 14). El plugin lo toma del campo «GTIN, UPC, EAN o ISBN» de WooCommerce 9.2+ (`global_unique_id`) o de las metas de los plugins de feeds (filtro `igr_gtin_meta_keys`) y manda `null` si no es válido. El hub lo guarda en `products.gtin` y lo pone en el feed de reseñas para Google Shopping (modulos.md M15); un evento sin `gtin` no borra el que ya tenía el producto. Como el GTIN entra al `hash` del producto, la conciliación nocturna del catálogo reenvía una vez todos los productos después de actualizar el plugin. El connector del plugin 0.1.19 envía la 15 en todos sus eventos; el tracker sigue en la 9. Un evento v14 o anterior sigue siendo válido. |
| 16 | 2026-12-17 | Clic de LinkedIn (hub 0.66.0, plugin 0.1.22): `context.click_ids` (y el primer y el último contacto) suma `li_fat_id`, el parámetro que LinkedIn agrega al enlace de un anuncio. El tracker lo lee de la URL y lo guarda en `_igr_src` como los demás clics; el connector lo toma de la petición. El hub clasifica la visita como «LinkedIn pagado» (`paid_linkedin`, inteligencia.md §2) y lo manda a la Conversions API de LinkedIn como `LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID` (§7). Además, `lead.created.origin` acepta `linkedin_lead_form` (formularios de clientes potenciales de LinkedIn por Lead Sync; `form_id` lleva `linkedin:<formulario>`). El tracker y el connector del plugin 0.1.22 envían la 16 en todos sus eventos (los demás no cambian). Un evento v15 o anterior sigue siendo válido. |
| 17 | 2026-12-22 | Todas las respuestas de un formulario (hub 0.75.0, plugin 0.1.25): `form.submitted` suma `answers` (opcional, hasta 40): `key` (el campo), `question` (la pregunta que vio la persona, hasta 200) y `answer` (el texto que escribió o eligió, no el valor interno de la opción; hasta 2.000). Van todas menos los datos de contacto (que ya están en `fields`), contraseñas, tarjetas, documentos de identidad, archivos y campos ocultos. `fields` suma `event_date`, `event_name`, `event_url` y `recording_url` también desde el plugin. Son datos personales: el hub las guarda cifradas (`form_submissions`) y no llegan a ClickHouse, a los registros ni a `raw`. También opcionales en la 17: `coupon_discounts` en el objeto `order` (§5) y `pay_instructions` en `order.payment_pending`. **Compatibilidad:** `/v1/s/config` anuncia la última versión que acepta el hub (`events.schema_version`); el plugin manda la menor entre la suya y esa, y lo que agrega la 17 solo si el hub la conoce (sin el dato, la 16). El tracker sigue en la 16. Un evento v16 o anterior sigue siendo válido: de un plugin de antes el hub guarda lo que venía en `fields`. |
| 18 | 2026-12-22 | Leads desde el chat de la web (hub 0.76.0): `lead.created.origin` acepta `web_chat` (y `channel` lleva el mismo valor). Solo cambia un evento del hub: ningún sitio envía nada nuevo, el connector sigue en la 17 y el tracker en la 16, y un evento v17 o anterior sigue siendo válido. |
| 19 | 2026-12-22 | La tienda al día (hub 0.78.0, plugin 0.1.27): `order.updated` (§4.2), la foto de un pedido que cambió sin cambiar de estado; `review.submitted` suma `body` y `author_name` (opcionales) y `review.updated` avisa que la tienda editó, retiró o volvió a mostrar una reseña; `flow.exited.reason` acepta `order_closed` (el pedido se canceló, falló, se reembolsó o se borró). Borrar un pedido usa `order.status_changed` con `to: trash`, que un hub anterior ya acepta. El connector del plugin 0.1.27 envía la 19 si el hub la anuncia (si no, la que anuncie, sin nada de esto); el tracker sigue en la 16. Un evento v18 o anterior sigue siendo válido. |
| 20 | 2026-12-22 | Citas que se pagan antes (hub 0.79.0): `appointment.booked` suma `paid`, `price` y `currency` (opcionales) y su `location` acepta `whatsapp`; `appointment.cancelled.reason` puede ser `refunded` (devolvieron el pago). Una hora apartada que espera el pago no emite eventos. Solo cambian eventos del hub: ningún sitio envía nada nuevo, el connector sigue en la 19 y el tracker en la 16, y un evento v19 o anterior sigue siendo válido. |
| 21 | 2026-12-22 | Entregas a LinkedIn (hub 0.80.0): `conversion.delivered.platform` acepta `linkedin`; antes el envío llegaba, pero el evento se rechazaba y no quedaba en el perfil. Para Google Ads el evento sale cuando Google confirma si la contó, no al recibirla. Solo cambia un evento del hub: ningún sitio envía nada nuevo, el connector sigue en la 19 y el tracker en la 16, y un evento v20 o anterior sigue siendo válido. |
| 22 | 2026-12-22 | Suscripciones que se pausan o piden cancelar (hub 0.80.0, plugin 0.1.28): `subscription.cancel_requested`, `subscription.paused` y `subscription.reactivated` (§4.2). Además, `catalog.product_upserted` suma `short_description`, `description`, `attributes` y `tags` (opcionales): de qué está hecho y para qué sirve cada producto, para el agente con IA. El connector envía la 22 si el hub la anuncia (si no, la que anuncie, sin estos eventos); de la 20 y la 21 no manda nada. El tracker sigue en la 16. Un evento v21 o anterior sigue siendo válido. El hub genera `payment_link.paid` y `payment_link.expired` (§4.6), y `whatsapp.inbound.type` acepta `order` (un pedido del catálogo de WhatsApp; antes entraba como `other`). |
| 23 | 2026-12-22 | Anticipos (hub 0.82.0): `appointment.booked` suma `total` y `balance_due` (opcionales; solo si se reservó pagando una parte), y `payment_link.paid` y `payment_link.expired` aceptan `kind: balance` (el saldo de una cita) y `provider: manual` (pagado en el negocio). Solo cambian eventos del hub: ningún sitio envía nada nuevo, el connector sigue en la 22 y el tracker en la 16, y un evento v22 o anterior sigue siendo válido. |
| 24 | 2026-12-23 | Paquetes de sesiones (hub 0.83.0): `package.purchased`, `package.used`, `package.expiring`, `package.finished` y `package.expired` (§4.6), y `appointment.booked` suma `package_id` y `sessions_left` (opcionales; solo si la cita usó una sesión de un paquete). Solo cambian eventos del hub: ningún sitio envía nada nuevo, el connector sigue en la 22 y el tracker en la 16, y un evento v23 o anterior sigue siendo válido. |
| 25 | 2026-12-24 | Casos y reclamos (hub 0.91.0): `case.opened`, `case.updated` y `case.resolved` (§4.6). Solo cambian eventos del hub: ningún sitio envía nada nuevo, el connector sigue en la 22 y el tracker en la 16, y un evento v24 o anterior sigue siendo válido. |
| 26 | 2026-12-24 | Cotizaciones con renglones (hub 0.92.0): `quote.viewed`, `quote.accepted` y `quote.declined` (§4.6), `quote.sent.source` acepta `document` y `payment_link.paid` y `payment_link.expired` aceptan `source: quote` (el pago de una cotización: en línea desde su página, o el que el equipo anotó en ella) y `flow.exited.reason` acepta `quote_closed` (la automatización empezó por una cotización que la persona ya respondió, que se retiró o que se venció). `lead.lost` suma `reason_key` (opcional). Solo cambian eventos del hub: ningún sitio envía nada nuevo, el connector sigue en la 22 y el tracker en la 16, y un evento v25 o anterior sigue siendo válido. |
| 27 | 2026-12-24 | Cuando algo no pasa (hub 0.93.0): `flow.exited.reason` acepta `not_needed`: la automatización empezó porque algo no pasaba (nadie contestaba un chat, una cita seguía sin confirmar) y entretanto pasó. Solo cambia un evento del hub: ningún sitio envía nada nuevo, el connector sigue en la 22 y el tracker en la 16, y un evento v26 o anterior sigue siendo válido. |
| 28 | 2026-12-24 | Una web sin el plugin (hub 0.95.0): `source.platform` acepta `web`, la que se conectó con la línea de código (Shopify, Wix, una hecha a la medida…). Solo la usa el navegador, por `/v1/b`: con la línea nada va firmado, así que por `/v1/s` no llega nada de esas webs y ningún evento suyo se cree como un pedido ni como la identidad de alguien. Una web con el plugin sigue diciendo `woocommerce` o `wordpress`, el connector sigue en la 22, y un evento v27 o anterior sigue siendo válido. |
| 29 | 2026-12-24 | El correo que entra (hub 0.96.0): `email.inbound` (§4.6) y `lead.created.origin` acepta `email` (una persona que escribió por correo y quedó como lead). `payment_link.paid` acepta `provider: bank` (la transferencia que avisó el banco). Solo cambian eventos del hub: ningún sitio envía nada nuevo, el connector sigue en la 22 y el tracker en la 16, y un evento v28 o anterior sigue siendo válido. |

**Regla de identidad para el navegador (v2):** en eventos con `source.type = browser`, el hub **ignora** `identity.customer_ref` salvo en un `identify` con `token` válido. Así nadie puede atribuirse la identidad de otro cliente desde el navegador.

