# connector/ — Plugin de WordPress «Imagina Growth Connector»

> Lee antes: `/CLAUDE.md` (principios 1 a 3), `/docs/eventos.md` y `/tracker/CLAUDE.md`.
> Slug: `imagina-growth-connector` · Namespace: `ImaginaGrowth\Connector\` · Prefijo de funciones, opciones y tablas: `igr_` · REST: `imagina-growth/v1` · Text domain: `imagina-growth`.

---

## 1. Propósito

Ser un **puente liviano** entre el sitio y el hub: recoger eventos de servidor, servir el tracker, sincronizar el catálogo, importar el historial, ejecutar comandos firmados del hub y pintar los espacios para los widgets. **No guarda lógica de negocio ni analítica.** Todo eso vive en el hub.

Funciona en tiendas WooCommerce y también en **sitios WordPress sin WooCommerce** (corporativos, de servicios, landings). En ese caso solo activa formularios, navegación, CTA y widgets.

**Sin WooCommerce no se lee nada de la tienda, aunque esté en la base de datos** (0.1.5): un WooCommerce desactivado o desinstalado deja productos, categorías, pedidos y reseñas, y las funciones `wc_*` no existen. Todo lo que lee la tienda pregunta primero `Support\Woo::active()`: la importación solo trae los usuarios (`Runner::phases()`), la conciliación del catálogo no corre (`CatalogSync::queue()` y sus consultas devuelven vacío), las reseñas de producto no se envían y la página del plugin habla del sitio, no de la tienda. Lo prueba `tests/WpNoWc` con `phpunit-wp-nowc.xml.dist` (§14.1), que corre sin cargar WooCommerce.

## 2. Requisitos y compatibilidad

- PHP 8.1+ (`declare(strict_types=1)`), WordPress 6.4+, WooCommerce 8.5+ (opcional).
- Declarar compatibilidad en `before_woocommerce_init`: `FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true)` (HPOS) y `'cart_checkout_blocks'`.
- **Siempre** se usa la API CRUD de WooCommerce (`wc_get_order`, `wc_get_orders`, `$order->get_meta()`), nunca `get_post_meta` sobre pedidos.
- Multisitio: cada subsitio se conecta como un sitio aparte.
- Dependencias de Composer **prefijadas con Strauss** (`ImaginaGrowth\Connector\Vendor\`) para no chocar con otros plugins.

## 3. Estructura

```
imagina-growth-connector/
├── imagina-growth-connector.php      ← cabecera, constantes, autoload, arranque
├── src/
│   ├── Plugin.php                    ← contenedor simple y registro de módulos
│   ├── Connection/                   ← handshake, claves, salud (§4)
│   ├── Outbox/                       ← tabla, repositorio, flusher (§5)
│   ├── Collectors/                   ← Woo, Forms/*, Users, Reviews, Site, Subscriptions (§6)
│   ├── Catalog/                      ← sincronización y conciliación (§7)
│   ├── Backfill/                     ← importación histórica (§7)
│   ├── Commands/                     ← endpoint REST firmado y handlers (§8)
│   ├── Tracking/                     ← carga del tracker, ping de cookie, service worker de los avisos, contexto de página (§9)
│   ├── Onsite/                       ← bloques, shortcodes, Elementor, Mi cuenta, checkout (§10)
│   ├── Consent/                      ← casillas, WP Consent API, banners, privacidad (§11)
│   ├── Admin/                        ← páginas y REST para la UI de React (§12)
│   ├── Cli/                          ← comandos WP-CLI
│   └── Support/                      ← Hmac, Pii, Uuid, Http, Logger, Cookies, Shipping (¿ya se despachó?)
├── assets/ (tracker.min.js, widgets loader, admin build)
├── admin-app/                        ← React + TS + Vite (@kucrut/vite-for-wp)
├── languages/
└── tests/
```

## 4. Conexión y seguridad

- **Handshake:** ver `docs/modulos.md` M02. El código de un solo uso se canjea con `POST hub/api/connect/exchange` y devuelve `site_id`, `public_key` y `secret`.
- El **secreto** se guarda cifrado en `igr_connection` (`autoload = no`) con `sodium_crypto_secretbox`, usando una clave derivada de `wp_salt('auth')`.
- **Todas las llamadas al hub** van firmadas (`Support\Http::signed`, docs/api-connector.md §2): `X-IGR-Site` y
  `X-IGR-Signature`. Desde la 0.1.4, en **v2** (`t=<unix>,n=<nonce>,v2=<hmac>` sobre método, ruta y consulta canónicas,
  hora, nonce y SHA-256 del cuerpo; `Support\Hmac::header_v2`) si el hub la anunció en el canje o en `/v1/s/config`
  (`signature.versions`, guardado en `igr_connection['hub_signature']`; `Connection::signature_version()`); si no, en
  v1 (`t=<unix>,v1=<hmac_sha256(secret, t.body)>`). Si el hub rechaza una v2 con `401` y todavía anuncia la v1, se
  reintenta una vez en v1 (un hub que volvió atrás).
- **Comandos entrantes:** v2 o v1 (la v1 hasta que el hub anuncie `[2]`, `Connection::accepts_v1()`), ventana de
  ±300 s y **nonce** guardado 10 minutos (transient; el del cuerpo y el de la firma v2) para impedir repeticiones. La
  v2 se verifica contra `REQUEST_URI` y contra `rest_url( 'imagina-growth/v1/commands' )` (`CommandsController::targets`).
- **Versión del plugin hacia el hub:** va en el canje, en el latido y en `GET /v1/s/config?plugin_version=`; al cargar
  una versión nueva (`igr_state['pv']`), `Installer::maybe_upgrade` pide la configuración en una tarea para que el hub
  pase a firmarle en v2 sin esperar al día siguiente.
- **Rotación:** el hub puede pedir una rotación con un comando; durante 24 h valen los dos secretos. Desde la 0.1.23
  (hub 0.67.0, G3) el secreto nuevo viaja cifrado (`secret_box`: secretbox con una clave HKDF del secreto actual,
  `Support\SecretBox`, vectores en `tests/Unit/SecretBoxVectorsTest.php`) y una segunda rotación antes de que el hub
  confirme la primera responde `409 rotation_in_progress` (no se pierde el secreto bueno). Un hub anterior sigue
  mandando `secret` en claro y se acepta.
- **Desconectar:** borra las claves y opcionalmente las tablas locales.
- **Solo se habla con el hub** (0.1.23, G11): `Connection::is_hub_url()` exige `https` (o `http` con un hub de
  desarrollo, `Connection::is_local_hub()`: WordPress `local`/`development`, `localhost`, `*.test`, `*.local`,
  `*.localhost`, `*.internal`, IP privada; filtro `igr_local_hub`), sin usuario ni contraseña en la URL, y el dominio
  del hub, un subdominio suyo o uno hermano (`in.growth…` junto a `app.growth…`). Lo aplican el canje (las URL de
  ingesta y de la API que manda el hub), `Support\Http::send` (antes de cualquier llamada), el enlace de descarga del
  aviso de actualización y el origen del tracker. No se usa `wp_safe_remote_request` porque el respaldo de DNS del
  `Flusher` depende del error `cURL error 6` de la llamada normal.
- **Copia de prueba** (0.1.30; auditoría 0.84.0, S36; docs/api-connector.md §4.3): una tienda clonada con el mismo
  `wp-config.php` conserva las claves. El hub compara la dirección del `User-Agent` (`Support\Http::user_agent`, con el
  entorno de WordPress si no es producción; filtro `igr_environment`) y le pregunta al dueño. Si dijo «es una copia», responde
  `403 site_copy`: `Connection::mark_copy()` guarda **la dirección** en `igr_state['cp']` y `Connection::is_copy()` solo vale en
  ella. En una copia no hay recolectores ni script (`Plugin::collects()`, `EventFactory::current()` y `TrackerConfig::get()`
  devuelven nada), no se envía nada y el latido solo lee `/v1/s/config` para saber si la respuesta cambió
  (`Connection::clear_copy()`). Las claves no se borran nunca por esto. Mientras falta la respuesta (`RemoteConfig::address()`
  = `pending`) los datos salen igual y `Admin\AddressNotice` la pide en el Escritorio, en Plugins y en la página del plugin.
  Todo lo nuevo que registre o envíe pregunta por `Plugin::collects()`, no solo por `is_connected()`.
- **Límites locales** (0.1.23, G1, G2, G4 y G10; `Support\RateLimit` y `Support\ClientIp`): contadores de ventana fija
  (`RateLimit::hit`) en la caché de objetos o en transients, y bloqueos atómicos (`RateLimit::lock`: `INSERT IGNORE` de
  una opción `igr_lk_…` sin autocarga y toma de un bloqueo vencido con un `UPDATE` condicional; `add_option()` no es
  atómico). Las claves nunca llevan datos personales: un HMAC corto de la IP (IPv4 completa, IPv6 por su /64, cabeceras
  de proxy solo si `REMOTE_ADDR` es de Cloudflare o de una red privada) o el ID de un usuario. Los límites por IP son
  generosos (CGNAT en LATAM) y solo dejan de registrar analítica: nunca frenan el carrito ni el pedido.

## 5. Outbox y envío

- **Tabla `{prefix}igr_outbox`:** `id BIGINT AI`, `event_id CHAR(36) UNIQUE`, `event VARCHAR(64)`, `payload LONGTEXT` (JSON), `status ENUM('pending','sending','sent','dead')`, `attempts TINYINT`, `next_attempt_at DATETIME`, `created_at`, `sent_at`, con índices en (status, next_attempt_at).
- **Escritura:** un solo `INSERT` preparado por evento. **Nunca** se hace HTTP en la petición del visitante.
- **Envío:** acción recurrente de Action Scheduler `igr_flush_outbox` cada minuto (grupo `imagina-growth`):
  - Toma hasta 500 eventos o 1 MB, los comprime con `gzencode` y hace `wp_remote_post` (timeout de 15 s).
  - Con un 202 **que trae `accepted`** marca `sent` (una página del hosting también puede responder 200). Los rechazos por esquema pasan a `dead` con el motivo.
  - **Una falla de la conexión no gasta intentos** (0.1.30; auditoría 0.84.0, S3 y S10): red, tiempo de espera, 5xx, 401, 403, 404, 408, 429 o una respuesta que no es del hub (un 400 sin `error` en JSON es de un cortafuegos). Las filas vuelven como estaban (`Outbox::release`) y espera **el envío entero**: 1, 2, 5, 10 y 15 minutos, o lo que pida `Retry-After`, como mucho una hora (`igr_flush_status`: `fails`, `failing_since`, `wait_until`). Antes se gastaban los 10 intentos en unas 62 horas y se perdían formularios, clientes, suscripciones, envíos y reseñas. «Enviar ahora», «Volver a intentar», «Importar y enviar ahora», `outbox.retry`, WP-CLI y volver a conectar no esperan la pausa (`Flusher::resume`, `run( …, true )`, `Flusher::forget_failures`).
  - **Lo que el hub no entiende** (400 o 422 con su `error`) sí cuenta: 1 m, 5 m, 30 m, 2 h y 12 h; a los 10 intentos, `dead`. Un dato malo no arrastra a los demás: el lote se parte por la mitad hasta dar con él (`Flusher::isolate`).
  - **Cuando el hub vuelve a aceptar** (`Flusher::recover`): sale ya lo que esperaba por la conexión (`Outbox::expedite( true )`, sin tocar lo que espera a propósito) y se rescata, de a 2.000 por vez, lo `dead` que el hub no rechazó (`Outbox::revive`: nunca `rejected:…`, `too_large` ni un 400, 413 o 422 con código). Si no queda nada, vuelve a mirar en una hora.
  - **Limpieza diaria** (`Outbox::purge`): los `sent` a los 7 días, los `dead` a los 30 (visibles en Diagnóstico), los del navegador pendientes a los 14 y el resto de los pendientes a los 45, con aviso en el registro. Repite por tandas de 10.000 hasta terminar o hasta 20 s (0.1.30, S21): con una sola, la tabla de una tienda grande crecía cada día.
  - **Al activar el plugin** se programan otra vez las tareas y sigue una importación a medias (0.1.30, S11): al desactivar se cancelan, y antes esperaban a que alguien entrara al administrador.
- **Carriles y tope** (0.1.23, G1; `IGR_DB_VERSION` 2 suma las columnas `lane` y `grp`): `Outbox::lane()` pone
  primero los pedidos, suscripciones, envíos, clientes y formularios (`0`), después lo demás (`1`, también toda la
  importación histórica) y al final lo que genera cualquiera desde el navegador: carrito, checkout y cupón aplicado
  (`2`). Un pedido que sale lleva consigo los eventos pendientes de su carrito (`grp` = `cart_token`). Los eventos del
  navegador pendientes tienen un tope (`MAX_PENDING_BROWSER` 100.000; constante `IGR_OUTBOX_MAX_PENDING` o filtro
  `igr_outbox_max_pending`): al pasarlo se descartan los nuevos hasta bajar del 90 %, con aviso en Diagnóstico y en el
  panel (`igr_outbox_guard`, lo cuenta el `Flusher` cada minuto). Los pedidos nunca se descartan. Esa opción se carga en
  todas las páginas: se escribe solo si el tope cambia o cada 30 minutos (0.1.30, S34); si el envío no corre, la cuenta
  una visita como mucho cada 45.
  `Collectors\VisitorGuard`: los bots conocidos y un user-agent vacío no registran carritos; 30 sesiones nuevas con
  carrito por IP y minuto (`igr_cart_sessions_per_ip`), 200 eventos de carrito por sesión y 20 capturas tempranas del
  checkout por IP y hora, con el carrito de al menos 5 s (G2).
- **Si WP-Cron no corre a tiempo** (sitios con poco tráfico), Diagnóstico avisa cuando el retraso pasa de 10 min y explica cómo poner un cron real (`wp action-scheduler run` o `wp cron event run --due-now` cada minuto).

## 6. Recolectores de eventos (hooks)

**Contexto de navegación en eventos de servidor:** `Tracking\RequestContext` lee de la petición las cookies `_igr_aid`, `_igr_sid`, `_igr_src`, `_fbp`, `_fbc`, `_ga` y `_ttp`. **Al crear el pedido** ese contexto se guarda en la meta `_igr_ctx` del pedido, porque los cambios de estado a «pagado» suelen llegar por el webhook de la pasarela (Wompi, ePayco, Mercado Pago, PayU, Bold…), donde no hay cookies del navegador. La IP y el user agent salen de los campos nativos de WooCommerce (`get_customer_ip_address()`, `get_customer_user_agent()`) y solo viajan en tránsito.

| Evento | Hook(s) | Notas |
|---|---|---|
| `cart.item_added` | `woocommerce_add_to_cart` | incluye los AJAX y la Store API |
| `cart.item_removed` | `woocommerce_cart_item_removed` | |
| `cart.updated` | `woocommerce_cart_updated` | *throttle* de 30 s por sesión; al quitar algo sale enseguida (0.1.27) |
| `checkout.started` | `template_redirect` con `is_checkout() && !is_wc_endpoint_url('order-received')` | una vez por sesión de carrito |
| `checkout.contact_captured` | `woocommerce_checkout_update_order_review` (clásico; el plugin pide `update_checkout` al salir del correo o del teléfono) y `woocommerce_store_api_cart_update_customer_from_request` (bloques) | v6, `Collectors\EarlyCapture`. Solo con `settings.early_capture` del hub, para invitados y con un correo o un teléfono E.164 completos. Aviso «Usaremos tu correo o WhatsApp para ayudarte a terminar tu compra» en la descripción del campo (clásico) o debajo del correo (bloques, script en línea). Una fila en el outbox que sale 20 s después; si en ese tiempo llega otro valor del mismo carrito, se reemplaza (`Outbox::replace_pending`). Una vez por carrito y dato, máximo 5 por carrito. El dato va en `identity`. Los `cart.*` de un invitado ya no llevan el correo de la sesión de WooCommerce (solo el de la cuenta) |
| `order.created` | `woocommerce_checkout_order_processed` (clásico), `woocommerce_store_api_checkout_order_processed` (bloques), `woocommerce_new_order` (admin y REST) | guarda `_igr_ctx`; `event_id` determinista |
| `order.paid` | `woocommerce_order_status_changed` hacia un estado pagado + `woocommerce_payment_complete` | la primera vez que pasa a pagado (meta `_igr_paid_sent`) |
| `order.status_changed` / `.completed` / `.cancelled` / `.failed` | `woocommerce_order_status_changed` | **0.1.27:** borrar o mandar a la papelera (`woocommerce_before_trash_order`, `woocommerce_before_delete_order` y, con pedidos como entradas, `wp_trash_post` y `before_delete_post`) es un cambio a `trash` sin foto ni datos de la persona; restaurar (`untrashed_post` o el cambio desde `trash`) lleva la foto y no repite `order.created` ni `order.paid` |
| `order.updated` | tarea `igr_pending_payments` cada 5 min y revisión de la noche (`Collectors\OrderChanges`, 0.1.27, v19) | ver abajo |
| `order.payment_pending` | tarea `igr_pending_payments` cada 5 min (`Collectors\PendingPayments`, 0.1.25) | pedidos `pending` u `on-hold` sin moverse hace 20 min, con cualquier pasarela; nunca contraentrega, ni con la oferta de pagar antes, ni si ya hizo otro pedido; una vez por pedido. No escribe en el pedido: aplazaría la cancelación de WooCommerce. `pay_instructions` (`Events\PayInstructions`): solo los datos que la tienda ya muestra en la página de gracias |
| `order.refunded` | `woocommerce_order_refunded` | |
| `coupon.applied` | `woocommerce_applied_coupon` | |
| `customer.registered` | `woocommerce_created_customer`, `user_register` | |
| `customer.updated` | `profile_update`, `woocommerce_customer_save_address` | solo los campos que cambiaron |
| `customer.logged_in` | `wp_login` | también define la identidad para el tracker (§9) |
| `review.submitted` / `.updated` | `comment_post`, `transition_comment_status`, `edit_comment` y `delete_comment` con `comment_type = review` | rating desde la meta `rating`; `verified`. **0.1.27 (v19):** con `body` y `author_name`; `review.updated` (sin identidad) al editarla, retirarla (`pending`, `spam`, `trash`) o volver a mostrarla, también para las del hub (`igr_review_id`). Al actualizar, `ReviewCollector::catch_up` vuelve a mandar una vez las que ya había, por tandas y como importación |
| `subscription.*` | `woocommerce_checkout_subscription_created` → `.created`, `woocommerce_subscription_renewal_payment_complete` → `.renewed`, `woocommerce_subscription_renewal_payment_failed` → `.renewal_failed`, `woocommerce_subscription_status_cancelled` → `.cancelled`, `woocommerce_subscription_status_expired` → `.expired` | **0.1.16** (`Collectors\SubscriptionCollector`, `Events\SubscriptionEvents`, v12): solo si WooCommerce Subscriptions está activo (`wcs_get_subscription` o `WC_Subscription`; si carga después, se mira otra vez al final de `plugins_loaded`). Propiedades del esquema más `renewal_order_id` (`.renewed` y `.renewal_failed`) y `pay_url` (solo `.renewal_failed`: `get_checkout_payment_url()` del pedido de renovación si necesita pago y es https; si no, null). Identidad como en los pedidos (cuenta, correo y teléfono de facturación) y contexto mínimo (moneda e idioma). `event_id` determinista (api-connector.md §1.1); la importación usa el mismo `subscription.created`. Pruebas: `tests/Wp/SubscriptionCollectorTest.php`, con una `WC_Subscription` falsa (`tests/fixtures/wc-subscription.php`). **0.1.28 (v22):** `woocommerce_subscription_status_updated` → `.cancel_requested` (a `pending-cancel`), `.paused` (de `active` a `on-hold` fuera de un cobro: ni durante `woocommerce_scheduled_subscription_payment` ni con `needs_payment()`; deja la meta `_igr_paused`) y `.reactivated`; solo si `RemoteConfig::schema_version()` ≥ 22 |
| `shipment.updated` | `woocommerce_after_order_object_save` (también HPOS) y `added_post_meta` / `updated_post_meta` de las metas de seguimiento (`Shipping::TRACKING_META`, filtro `igr_tracking_meta_keys`) | **0.1.17** (`Collectors\ShipmentCollector`, `Events\ShipmentEvents`, v13): anota el pedido y lo revisa una sola vez en `shutdown`, sin HTTP. `Shipping::trackings()` lee WooCommerce Shipment Tracking y Advanced Shipment Tracking (`_wc_shipment_tracking_items`), AfterShip, YITH Order Tracking, las metas genéricas (`_tracking_number`, `_tracking_provider`, `_tracking_url`) y el filtro `igr_shipment_trackings` (`[{number, carrier?, url?, status?, detail?}]`); el estado sale de TrackShip (`shipment_status`) o es `shipped`. Cada guía con su estado sale una vez (meta `_igr_shipments_sent`, 20 huellas), hasta 5 guías por pedido, solo de pedidos de los últimos 60 días (`MAX_AGE_DAYS`) y nunca de pedidos en borrador, cancelados o fallidos. Identidad como en los pedidos. Pruebas: `tests/Wp/ShipmentCollectorTest.php` |
| `catalog.*` | §7 | |
| `form.submitted` | ver la tabla de formularios | |
| `site.changed` | `activated_plugin`, `deactivated_plugin`, `upgrader_process_complete`, `switch_theme`, cambio de versión de WP o WC detectado en `admin_init` y en la tarea del latido | desde la 0.1.26 no sale en la petición que actualiza este plugin (§15.1) |
| `site.heartbeat` | acción horaria de Action Scheduler | |

**Pedidos editados** (`Collectors\OrderChanges`, 0.1.27): guardar un pedido no hace nada en la petición. La tabla `{prefix}igr_orders` (`IGR_DB_VERSION` 3) guarda, de cada pedido que el hub aceptó (`Flusher` → `delivered`), una huella (estado, totales, productos, cupones, envío, método de pago y datos de la persona; nunca el costo ni las categorías) y su fecha; no hay metas en el pedido, porque moverían su fecha y la cancelación automática. Cada 5 minutos se miran los movidos desde la pasada anterior; de noche (con `igr_catalog_reconcile`), los de los últimos 30 días, por tandas de 200: con HPOS solo los que tienen otra fecha, y con pedidos como entradas todos, porque versiones viejas de WooCommerce no la mueven. La foto viaja solo si la huella cambió, y la revisión avisa también los que están en la papelera sin haberse avisado. Nada de esto corre si el hub no anuncia la v19.

**Formularios** (un adaptador por plugin en `Collectors/Forms/`, con la interfaz `FormAdapter::register()` y `normalize(): FormSubmission`):

| Plugin | Hook |
|---|---|
| Contact Form 7 | `wpcf7_submit` con estado `mail_sent` o `mail_failed` (el lead existe aunque falle el correo de aviso) + `WPCF7_Submission::get_instance()->get_posted_data()` |
| WPForms | `wpforms_process_complete` |
| Gravity Forms | `gform_after_submission` |
| Fluent Forms | `fluentform/submission_inserted` (v5+), `fluentform_submission_inserted` (versiones anteriores) |
| Elementor Pro Forms | `elementor_pro/forms/new_record` |
| JetFormBuilder | el hook posterior al envío exitoso (**verifica el nombre exacto en la versión instalada**) |
| Formidable | `frm_after_create_entry` |
| Ninja Forms | `ninja_forms_after_submission` |

- **Mapeo automático** de campos por tipo y nombre (`email`, `tel`, `phone`, `nombre`, `name`, `empresa`, `ciudad`, `mensaje`…). El mapeo se puede editar en la UI por formulario.
- **Todas las respuestas** (0.1.25, eventos v17): `FieldMapper::map()` arma `answers` con la pregunta que vio la persona y el texto de la opción elegida (no su valor interno; cada adaptador lee las opciones de su plugin y las deja en `options`), hasta 40 de 2.000 caracteres y 12 KB en total. Solo si el hub anuncia la v17 (`RemoteConfig::schema_version()`; `EventFactory::$schema`). La fecha, el nombre y los enlaces de un evento van también en `fields` (con ellos arranca «Inscripción a evento»).
- La casilla de consentimiento se mapea a `consents{}`.
- Los campos de contraseña, tarjeta (también por el número), documento de identidad (cédula, NIT, RFC, CURP…), ocultos o archivos **nunca** se envían.

## 7. Catálogo e importación histórica

- **Productos en tiempo real:** `woocommerce_new_product`, `woocommerce_update_product`, `woocommerce_new_product_variation`, `woocommerce_update_product_variation`, `before_delete_post` y `wp_trash_post` (tipo producto) emiten `catalog.product_upserted` o `catalog.product_deleted`.
  - Un hash del contenido relevante evita reenviar lo que no cambió.
  - El cambio de precio se detecta comparando con el hash anterior y emite `catalog.price_changed`.
- **Stock:** `woocommerce_product_set_stock`, `woocommerce_variation_set_stock`, `woocommerce_product_set_stock_status` y `woocommerce_variation_set_stock_status` emiten `catalog.stock_changed`.
- **Categorías:** `created_product_cat`, `edited_product_cat` y `delete_product_cat`.
- **Costo (COGS):** el campo nativo de costo de WooCommerce si está activo, o las metas de plugins conocidos (configurable).
- **GTIN (0.1.19, eventos v15):** `catalog.product_upserted.gtin` (`ProductInfo::gtin`): el campo nativo «GTIN, UPC, EAN o ISBN» (`global_unique_id`, WooCommerce 9.2+) o, si está vacío, las metas de los plugins de feeds conocidos (`ProductInfo::GTIN_META_KEYS`: Google Product Feed, Yoast WooCommerce SEO, Product Feed PRO, CTX Feed, Germanized, Rank Math y las genéricas `_gtin`, `_ean`, `_upc`, `_barcode`…; filtro `igr_gtin_meta_keys`). Se quitan espacios, puntos y guiones y solo vale con 8, 12, 13 o 14 dígitos y el dígito de control de GS1 correcto (`ProductInfo::normalize_gtin`); si no, `null`. La clave va siempre (también `null`), así que el hash de cada producto cambia una vez: la conciliación nocturna reenvía el catálogo completo una sola vez después de actualizar. Una variación no hereda el GTIN del padre.
- **De qué está hecho y para qué sirve (0.1.28, eventos v22):** `ProductInfo::details` suma `short_description`, `description` (el comienzo de la larga, cortado en una frase), `attributes` (los visibles o de variación) y `tags`, en texto plano: `ProductInfo::plain` quita el HTML y los shortcodes sin ejecutarlos. Solo si el hub anuncia la 22 y no en las variaciones; cuando la anuncia, el hash cambia y la conciliación de la noche reenvía el catálogo una vez.
- **Conciliación nocturna:** se recorre el catálogo por páginas, se comparan los hashes con los que el hub devuelve (`GET /v1/s/catalog/hashes`) y se reenvían las diferencias.
- **Importación histórica** (`Backfill\Runner`):
  - Al conectar, o con `wp igr backfill --from=YYYY-MM-DD`, se encolan lotes de 200 con `wc_get_orders(['date_created' => '>=…', 'paginate' => true, 'orderby' => 'ID'])`.
  - Orden de importación: productos → categorías → clientes → pedidos → reembolsos → reseñas → suscripciones.
  - Un lote cada 10 s (configurable). Se pausa si la carga del servidor es alta (`sys_getloadavg()` cuando está disponible).
  - El progreso se guarda en `igr_backfill_state` y se reanuda solo si se corta.
  - Los eventos llevan `source.type = import`.
  - Sin WooCommerce, solo la fase de clientes (los usuarios registrados): `Runner::phases()`.
  - **Una importación que falló se reintenta** desde la misma fecha y con los mismos lotes (`Runner::retry_failed()`) al actualizar el plugin (`Installer::after_update`) y con «Importar y enviar ahora». Los `event_id` son los mismos, así que el hub no duplica nada.

## 8. Comandos del hub (REST firmado)

`POST /wp-json/imagina-growth/v1/commands` con `{ "command": "...", "args": {...}, "request_id": "..." }`. Cada comando es una clase en `Commands/` que valida los argumentos y devuelve JSON. Las respuestas son idempotentes por `request_id` (se guarda 24 h).

| Comando | Qué hace |
|---|---|
| `coupon.create` | cupón único (`WC_Coupon`): tipo, monto, vencimiento, `usage_limit=1`, `email_restrictions`, `individual_use`, productos o categorías, monto mínimo. Devuelve el código y el ID. **Fase 2:** idempotente por código (hash de los datos en la meta `igr_coupon_hash`): los mismos datos devuelven el mismo cupón; otros datos, o un cupón del dueño con ese código, responden `409 coupon_exists`. Vence al final del día de `expires_at` en la hora de la tienda. Metas `igr_coupon=1` e `igr_source` |
| `coupon.disable` | lo deja en borrador. Solo los cupones con `igr_coupon=1`; los del dueño responden `409 coupon_not_managed` |
| `product.lookup` | por IDs o búsqueda: precio, precio de oferta, stock en vivo, URL, imagen y variaciones. Lo usa el agente de IA. **Fase 2:** solo productos publicados, sin contraseña ni ocultos del catálogo; máximo 20 resultados y 20 variaciones por producto **0.1.25 (hub 0.75.0):** `needs_shipping` en cada producto y variación (`WC_Product::needs_shipping()`) |
| `order.status` | por número de pedido + correo o teléfono que coincida: estado, envío y seguimiento si existe. **Fase 2:** también busca `_order_number` (plugins de números secuenciales); el teléfono se compara en E.164; un dato que no coincide responde igual que un pedido inexistente (`404 not_found`); el seguimiento sale de WooCommerce Shipment Tracking si está; desde la 0.1.17, de cualquiera de los plugins de `Shipping::trackings()`, con su `status` |
| `order.create_payment_link` | crea un pedido pendiente con los ítems indicados y devuelve `get_checkout_payment_url()`. **Fase 4** (lo usan la bandeja y el agente): hasta 20 ítems `{product_id, variation_id?, qty}` solo de productos publicados, comprables y con stock suficiente (`422 product_unavailable` u `out_of_stock`, sin dejar pedidos a medias); precio de la tienda en ese momento; `billing` (correo, teléfono, nombre) para que el cliente invitado pueda pagar; `customer_ref` y `coupon` opcionales; `created_via = imagina-growth` y la meta `igr_payment_link`. Devuelve `order_id`, `number`, `url`, `total` y `currency`. **0.1.28 (hub 0.80.0):** con `shipping` (`address`, `rate_id`, `total`) el pedido sale del mismo carrito que calculó la tarifa (`Commands\ShippingCart`) y cobra el envío; si la tarifa o el total cambiaron, no se crea |
| `shipping.quote` | **0.1.28 (hub 0.80.0):** las formas de envío de la tienda para unos productos y una dirección, con el costo y el total que calcula WooCommerce. `ShippingCart` arma el carrito en memoria (sin sesión, sin `add_to_cart` y sin eventos de carrito) y lo deja vacío al terminar |
| `review.publish` | crea la reseña nativa (comentario `review` con `rating`, `verified=1` si aplica, la meta `igr_review_id` y las URLs de medios). **Fase 3:** aprobada, con `igr_title` e `igr_media` (JSON, hasta 10, solo http/https), fecha del hub y cliente del pedido si viene `order_id`; recalcula el promedio del producto. Idempotente por `review_id` (si se había despublicado, la vuelve a aprobar) |
| `review.reply` | respuesta del dueño como comentario hijo. **Fase 3:** comentario aprobado con la meta `igr_reply`; la misma respuesta devuelve el mismo comentario; solo responde reseñas (`404` si no). **0.1.27:** con `reply_id` cambia esa respuesta (solo una con `igr_reply` de esa reseña) y, sin `body`, la quita |
| `review.unpublish` | **Fase 3:** deja la reseña pendiente (`hold`) y recalcula el promedio |
| `order.add_note` | nota privada (por ejemplo «Pedido recuperado por Imagina Growth»); con `customer_note` se la envía al cliente |
| `order.mark_paid` | **0.1.11** (hub 0.32.0, «Confirmar pago» en el chat, api-connector.md §6, `Handlers\OrderMarkPaid`): solo un pedido `on-hold` o `pending` pasa por `payment_complete()` con la nota privada de quién lo confirmó y el comprobante, y la meta `igr_paid_from_chat`; el `order.paid` sale por el outbox como siempre. Idempotente (`already: true` si ya está pagado, sin otra nota) y nunca mueve atrás un pedido pagado: otro estado responde `409 not_payable`. Pruebas: `tests/Wp/CommandsChatPaymentTest.php` |
| `customer.set_tier` | meta `igr_tier` y rol opcional mapeado (para precios VIP con el plugin de precios por rol del cliente). **Fase 3:** también `igr_tier_name`; el rol se agrega sin quitar los otros y el del nivel anterior (`igr_tier_role`) se quita. Seguridad: nunca asigna roles del sistema (administrator, editor, author, contributor, subscriber, customer, shop_manager) ni un rol que dé algo más que `read` (`422 role_not_allowed`); si el rol no existe lo crea solo con `read`; a administradores y gestores de la tienda solo les guarda la meta. Sin `tier_key` borra el nivel y su rol (el hub 0.78.0 lo manda cuando la persona se queda sin nivel) |
| `catalog.resync` | fuerza la conciliación |
| `config.refresh` | **0.1.25** (hub 0.75.0, `Handlers\ConfigRefresh`): vuelve a pedir la configuración ya |
| `site.diagnostics` | versiones, estado del outbox y de Action Scheduler, capacidades |
| `privacy.erase_local` | **0.1.15** (hub 0.45.0, cumplimiento.md §9, `Handlers\PrivacyEraseLocal`): el último paso del borrado de una persona en el hub. `emails`, `phones` (E.164) y `customer_refs` (`wc:N`), hasta 10 de cada uno y al menos uno. Borra del outbox los eventos que aún no salieron y mencionan ese correo o teléfono (`PrivacyTools::erase_outbox_value`) y quita el nivel VIP que el hub le puso a esa cuenta (metas `igr_tier*` y el rol del nivel, como `customer.set_tier` sin nivel). No toca pedidos, cuentas ni datos de WooCommerce. Responde `{outbox_removed, customers_cleared}`; repetirlo no borra nada más. Pruebas: `tests/Wp/CommandsPrivacyEraseTest.php` |
| `order.prepay_offer` | **0.1.16** (hub 0.48.0, «Pedidos desde el chat», api-connector.md §6, `Handlers\OrderPrepayOffer`): un pedido contraentrega (`cod` o los `cod_gateways` del hub; filtro `igr_cod_payment_methods`) sin cobrar pasa a «Pendiente de pago» sin método de pago, con el descuento (`percent` hasta 30, `fixed` menor que el total o `none`) como un `WC_Order_Item_Fee` negativo sin impuestos y `calculate_totals( false )`, y devuelve `get_checkout_payment_url()`. **No devuelve el stock** (quita un momento `wc_maybe_increase_stock_levels` del hook `woocommerce_order_status_pending`). Meta `igr_prepay` (JSON: estado, estado y método anteriores, cargo, descuento, hora); la fecha de pago se borra y se guarda. `Onsite\PrepayOffer`: con la oferta abierta, la página de pago no ofrece la contraentrega y WooCommerce no cancela el pedido por falta de pago; al pagarse se cierra con `paid_at`. Repetir con la oferta abierta responde `already: true`. Errores `409 not_cod`, `409 paid` y la regla común |
| `order.prepay_revert` | **0.1.16** (`Handlers\OrderPrepayRevert`): con el pedido aún pendiente quita el cargo, devuelve el método, el estado y la fecha de pago de antes (el stock no se descuenta otra vez), nota y meta cerrada con `reverted_at`, sin repetir los correos de WooCommerce. Ya pagado: `already_paid: true` sin tocarlo; en otro estado solo cierra la meta; sin oferta abierta `409 not_open` |
| `order.cancel` | **0.1.16** (`Handlers\OrderCancel`): `update_status( 'cancelled', nota )` (WooCommerce devuelve el stock); ya cancelado `already: true` sin otra nota; pagado `409 paid` («cancélalo y devuelve el dinero desde WooCommerce»); regla común |
| `order.update_address` | **0.1.16** (`Handlers\OrderUpdateAddress`): cambia la dirección de **envío** (`address_1` y `city` obligatorios; el departamento por código o por nombre), con la anterior en una nota privada y «el costo del envío no se recalculó»; lo que no viene se conserva salvo `address_2` y `postcode`; sin nombre de envío toma el de facturación; la misma dirección `changed: false` sin nota; regla común. **Regla común de los cuatro** (`Commands\OrderGuard`, `Support\Shipping`): solo `pending`, `on-hold` o `processing` sin despachar; despachado (estado `completed` o de `igr_shipped_statuses`, o una guía en `_wc_shipment_tracking_items`, `_aftership_tracking_items`, `_aftership_tracking_number`, `ywot_tracking_code` o `_tracking_number`, filtro `igr_tracking_meta_keys`) `409 shipped`; otro estado `409 not_allowed` con el estado en palabras. Pruebas: `tests/Wp/CommandsOrderActionsTest.php` |
| `product.qa.set` | **0.1.19** (hub 0.56.0, `PluginRelease::PRODUCT_QA`, api-connector.md §6, `Handlers\ProductQaSet`): `{product_id, items:[{id, q, a}]}` reemplaza la lista completa de preguntas publicadas del producto (idempotente; `items: []` la borra). Hasta 30, `q` ≤ 300 y `a` ≤ 1.000 caracteres, `id` ≤ 40 (`^[A-Za-z0-9_-]+$`); el plugin quita el HTML (también el contenido de `script` y `style`) y vuelve a cortar (`ProductQa::normalize`). Guarda la meta `_igr_qa` (JSON) y limpia la caché de la página del producto (`Support\PageCache::purge_post`: LiteSpeed Cache, WP Rocket y FlyingPress si están, y la acción `igr_purge_post` para otros; nunca todo el sitio). Responde `{product_id, count}`; sin WooCommerce `409 woocommerce_missing`, argumentos `422 invalid_args`, producto inexistente, en la papelera o una variación `404 not_found` |
| `secret.rotate` | §4 |

**Defensas de los comandos** (0.1.23, hub 0.67.0):
- **Nonce y `request_id` atómicos** (G10): el nonce se reserva con `RateLimit::lock('cmd-nonce|…', 10 min)` (una copia
  repetida responde `409 replay`) y la ejecución con `RateLimit::lock('cmd-run|<request_id>', 5 min)` (una copia que
  llega mientras la primera corre responde `409 in_progress`); al terminar, la respuesta queda en la caché de
  idempotencia como antes.
- **Comandos apagados por el dueño del sitio** (G5, `Commands\CommandPolicy`): la constante `IGR_DISABLED_COMMANDS`
  (`'order.cancel,coupon.create'` o un arreglo) o el filtro `igr_disabled_commands`. Un comando apagado responde
  `403 command_disabled` y queda en el registro; el hub lo muestra como «la tienda apagó esta acción en su plugin» y no
  lo reintenta. Diagnóstico lo lista (`disabled_cmds`).
- **Tope de los cupones compartidos** (G5): un `coupon.create` de varios usos y sin correo no pasa del 50 % de
  descuento (`IGR_MAX_SHARED_COUPON_PERCENT` o el filtro `igr_max_shared_coupon_percent`, 0 a 100); si se pasa,
  `422 invalid_args`. Los cupones y las notas de pedido que crea un comando guardan la meta `igr_request_id`.
- **Roles de los niveles** (G15): `customer.set_tier` usa un rol que ya existe solo si no da más permisos que `read`;
  si no, crea `igr_<rol>` con `read`, anotado en `igr_roles` (sin autocarga), hasta 20 (el 21 responde
  `422 role_not_allowed`).

**Carrito restaurable** (sin comando): el hub genera enlaces `https://cliente.com/?igr_cart=<payload>.<firma>`, con el payload en base64url (ítems, cantidades, cupón opcional y vencimiento) firmado con HMAC del secreto del sitio. En `template_redirect` el plugin verifica la firma y el vencimiento, vacía o fusiona el carrito (configurable), agrega los ítems, aplica el cupón y redirige al checkout. **No hace llamadas al hub** en esa petición.

Implementación (Fase 2, `Onsite\CartRestore`, api-connector.md §6.1):
- Acepta el secreto actual y el anterior durante la rotación.
- Omite los productos que ya no existen, no se pueden comprar o no tienen stock, y limita la cantidad al stock disponible.
- **Productos variables (0.1.7, `Support\Variations`):** sin `variation_id`, `Variations::resolve` toma la opción de los atributos por defecto o la única que se puede comprar; con varias, el producto se omite y, si nada más entró, redirige a su página (no al inicio). `Variations::attributes` completa los atributos «cualquiera» para `add_to_cart`. `order.create_payment_link` usa la misma regla y, si hay que elegir, responde `422 needs_variation`.
- Redirige con un 302 `no-store` (`DONOTCACHEPAGE` y `litespeed_control_set_nocache`) al checkout, conservando solo `_igr` y `utm_*`.
- Un enlace adulterado, vencido o de otro sitio, o sin productos disponibles, lleva a la tienda sin errores y sin tocar el carrito (salvo un producto variable por elegir: a su página).
- El ID del carrito del hub queda en la sesión (`igr_restored_from`) y sale ya en `cart.updated.restored_from`, sin esperar el límite de 30 s.
- **0.1.23 (G12 y G13):** `PageToken::verify(…, PageToken::TYP_CART)` solo acepta un token de carrito (`typ: cart`, o
  sin `typ` con `items` y sin `ref` ni `order`); `igrUser` e `igrOrder` llevan `typ: user`/`order`. Si la sesión ya
  tiene otro carrito (no vacío y no de este mismo enlace), suma sin vaciarlo ni cambiar lo que ya tenía y no guarda
  `igr_restored_from`. Con `Sec-Fetch-Dest` distinto de `document` (una imagen o un script con el enlace) redirige al
  inicio sin tocar nada.
- El pedido guarda el `cart_token` de la sesión en la meta `_igr_cart_token` al crearse (checkout clásico y de bloques) y lo envía en `order.cart_token` (v3) en todos los eventos del pedido, también en los que llegan después por el webhook de la pasarela.

## 9. Tracker, cookies y caché

- **Carga del tracker:** `wp_enqueue_script('igr-tracker', …, ['strategy' => 'defer', 'in_footer' => true])` con la configuración inline `window.igrConfig = {siteKey, endpoint, consentMode, cookieDomain, waRef: {...}}`. **No depende del visitante**, así que se puede cachear.
- **Contexto de página** (cacheable porque no es personal): `window.igrPage = {type, objectId, product: {id, sku, price, categories, inStock}}`, impreso en `wp_footer`.
- **Exclusiones en los optimizadores:**
  - LiteSpeed Cache: filtros de exclusión de JS combinado y diferido.
  - WP Rocket: `rocket_exclude_js` y `rocket_delay_js_exclusions`.
  - Autoptimize, Perfmatters y FlyingPress: sus filtros equivalentes.
  - **El tracker no se retrasa hasta la interacción**, porque se perderían las vistas de página. Su peso (≤ 6 KB) lo permite.
- **Ping de cookie:** `/?igr_ping=1` se atiende en `plugins_loaded` con prioridad 0: valida el formato del valor, envía `Set-Cookie` para `_igr_aid` (395 días, `SameSite=Lax`, `Secure`) y responde `204` con `Cache-Control: no-store, private`. Además define `DONOTCACHEPAGE` y llama a `do_action('litespeed_control_set_nocache')`. Documentar la regla de Cloudflare si el sitio usa «cache everything».
- **Service worker de los avisos del navegador** (0.1.20, `Tracking\PushWorker`, api-connector.md §7.2): `/?igr_sw=1` se atiende en `init` con prioridad 0 (antes de cualquier salida del tema) siempre que el sitio esté conectado, aunque el push esté apagado (los navegadores ya suscritos siguen mostrando los avisos y su baja). Responde `200` con `Content-Type: application/javascript; charset=utf-8`, `Cache-Control: public, max-age=3600`, `X-Content-Type-Options: nosniff` y `X-Robots-Tag: noindex`; el cuerpo es la línea `self.IGR={h:"<origen de la ingesta del navegador>",k:"<clave pública del sitio>"};` (`wp_json_encode` con `JSON_HEX_TAG`) seguida de `assets/igr-push-sw.js`. Es **el mismo para todos** (no lee cookies ni sesión) y no hace consultas (la copia de `igr_state` y un archivo del disco). Define `DONOTCACHEPAGE` y llama a `litespeed_control_set_nocache` para que la caché de página no lo guarde (algunas agregan un comentario HTML al final); el navegador sí lo guarda una hora. `igr-push.js` lo registra con el scope **`/igr-push/`**, una ruta sin páginas: nunca controla la tienda (no escucha `fetch`), no choca con otro service worker del sitio (PWA, OneSignal) y no toca la caché. Sin conexión o sin el archivo, la petición sigue como una página normal. `igrConfig.pushSw` (`home_url('/?igr_sw=1')`) solo va con `ps` encendido.
- **Identidad de usuario con sesión:** en las páginas que no se cachean (Mi cuenta, checkout, gracias) se imprime `window.igrUser = {ref: "wc:77", token: <HMAC(customer_ref + exp)>}` para que el tracker llame a `identify`. **Nunca** se imprime en páginas cacheables.
- **Página de gracias:** `window.igrOrder = {eventId, value, currency}` para que un píxel del navegador use el mismo `event_id` que la conversión desde el servidor.

## 10. Widgets y elementos en el sitio

- **Cargador:** el tracker pide `widgets.json` (caché de CDN, igual para todos) en toda página que no sea el checkout y descarga `igr-widgets.js` (el runtime) solo si trae widgets, el botón de recompensas (`rewards`, con `igrConfig.account`) o la página tiene un slot. El runtime descarga el paquete de cada tipo solo cuando un widget aplica (`tracker/CLAUDE.md` §8).
- **Espacios (slots)** cacheables con espacio reservado para no causar CLS: `<div class="igr-slot igr-slot-reco" data-igr-slot="reco" data-igr-ctx='{"kind":"trending","limit":4}' style="min-height:360px"></div>` (`Onsite\Slots`, api-connector.md §7). El HTML nunca depende del visitante; sin conexión o con el tracker apagado no se pinta nada. Alturas por defecto: `form` 320, `quiz` 360, `reco` 360, `reviews` 420 (lista), 300 (carrusel), 280 (galería), 22 (insignia), `bis` 44, `points` 24, `loyalty` 480, `program` 420, `banner` 56 en la cuenta y 0 arriba (flotante); todos aceptan `height`.
- Se exponen como:
  - **Bloques de Gutenberg** dinámicos (`Onsite\Blocks`, editor en JS plano `assets/igr-blocks.js`): `imagina-growth/form`, `/quiz`, `/recommendations`, `/reviews`, `/loyalty` y, desde el 0.1.10, `/program` («Programa de recompensas»). Pintan exactamente lo mismo que el shortcode.
  - **Shortcodes** (`Onsite\Shortcodes`, registrados siempre para que nunca se vean como texto): `[igr_form id="wg_…"]`, `[igr_quiz id="wg_…"]`, `[igr_reco type="para_ti|bought_together|recently_viewed|best_sellers_category|trending|complete_cart" product_id="" category_id="" limit="4" title=""]`, `[igr_reviews product_id="" layout="list|carousel|gallery|badge" title=""]`, `[igr_loyalty]`, `[igr_program height="420"]` (0.1.10: la página del programa de puntos) y `[igr_banner placement="account|top"]`. **Fase 5** (`Onsite\ServiceSlots`, también sin WooCommerce): `[igr_quote id="qc_…" height="420"]` (slot `quote`) y `[igr_booking service="slug" label="Agendar cita" style="button|link" new_tab="1|0"]` (enlace fijo a `{hub}/p/{clave}/reservar[/{slug}]` con `data-igr-cta="booking"`); bloques `imagina-growth/quote` y `imagina-growth/booking` (editor en `assets/igr-blocks-services.js`) y widgets de Elementor «Cotizador» y «Botón de reservas». En la ficha toman el producto actual y en una categoría, la categoría; `complete_cart` en el carrito (página que no se cachea) lleva los productos del carrito en `cart`.
  - **Widgets de Elementor** (`Onsite\Elementor\*`): se registran en `elementor/widgets/register` solo si Elementor está activo.
- **Automáticos en WooCommerce** (`Onsite\Store`), con interruptores en la pestaña «En el sitio» y, para lo que depende de un módulo del hub, `onsite` de `/v1/s/config` (`loyalty`, `wallet`, `product_watch`). Los interruptores efectivos se copian en `igr_state['trk']['ons']` para no consultar la base en páginas cacheables:
  - «Avísame cuando vuelva» en `woocommerce_single_product_summary` (35) si el producto está agotado; «Avísame si baja de precio» si tiene stock y está activo (apagado por defecto). **Desde el 0.1.27**, un producto con tallas o colores lleva el espacio con `options` y el navegador lo muestra al elegir una opción agotada: el aviso guarda el ID de esa variación.
  - «Gana N puntos» debajo del precio (11) y en el carrito clásico (`woocommerce_proceed_to_checkout`, 5), solo con la fidelización activa en el hub.
  - Banner por segmento arriba (`wp_body_open`, apagado por defecto); es flotante y no reserva espacio.
  - **Fichas hechas con Elementor** (0.1.27): esos ganchos no corren en una plantilla de producto propia; para ella están `[igr_avisame product_id="" price_drop=""]`, `[igr_puntos product_id=""]` y los widgets «Avísame cuando vuelva», «Gana N puntos» y «Recomendaciones» (con «Se compran juntos»). Los automáticos llevan `data-igr-auto="1"`: si en la página hay uno puesto a mano para lo mismo, el navegador recoge el automático. `ons.pw` guarda si el hub tiene activos los avisos.
- **Cupón solo para la primera compra** (0.1.27, `Onsite\FirstPurchaseCoupon`): `coupon.create` con `first_purchase_only` deja la meta `igr_first_purchase` y `woocommerce_coupon_is_valid` lo rechaza si la cuenta o el correo de facturación ya tiene otro pedido pagado. Solo consulta pedidos cuando ese cupón está en el carrito, una vez por petición.
  - **0.1.12 (hub 0.34.0, revisión de módulos W8, `PluginRelease::STORE_WIDGETS_V3`):** «Se compran juntos» en la ficha (`woocommerce_after_single_product_summary`, 14: después de las pestañas y antes de «También te puede gustar») con «Llévalos juntos» (`Slots::reco` con `bundle`: el contexto lleva `main`, el producto de la ficha, solo si es simple, comprable y con stock; igual para todos los visitantes) y «Completa tu compra» en el carrito clásico (`woocommerce_after_cart`) y de bloques (`render_block_woocommerce/cart`, después del bloque, fuera de su árbol de React). Los enciende el comerciante en el hub (`onsite.reco_product` y `onsite.reco_cart`, apagados de fábrica) y se pueden apagar en la pestaña «En el sitio» (`reco_product`, `reco_cart`; banderas `rp` y `rc`). `[igr_reco type="bought_together" bundle="1"]` pinta lo mismo a mano. Las tarjetas traen «Agregar al carrito» (`tracker/CLAUDE.md` §8); con un plugin anterior salen como antes y el panel de Recomendaciones avisa. Pruebas: `tests/Wp/OnsiteTest.php`.
  - **0.1.12, invitar a referir en la página de gracias (W7; sin cambios en PHP, solo `assets/igr-w-survey.js` y el runtime):** el slot `thankyou` de siempre pinta «¿Le cuentas a un amigo?» si `widgets.json` trae `referral`, con el enlace que da el hub con el `igrOrder.token` (api-connector.md §8.3). Con un plugin anterior no sale y la pantalla del programa de referidos avisa.
  - **0.1.12, reseñas que venden (W10; sin cambios en PHP, solo `assets/igr-w-reviews.js`):** los slots `reviews` (bloque, shortcode `[igr_reviews]` y widget de Elementor) pintan «Lo que dicen los clientes» (el resumen con IA que ya escribió el hub), los filtros «Con fotos» y por estrellas y «Escribir reseña», que abre el formulario del hub (`/r/escribir/{clave}`) en otra pestaña (api-connector.md §8.3). Con un plugin anterior la lista sale como antes y los ajustes de reseñas avisan.
  - **0.1.12, estilos de diseño (W11; sin cambios en PHP, solo `assets/igr-w-capture.js`, `igr-w-wheel.js` e `igr-w-quiz.js`):** los popups, formularios, ruletas y quiz leen `design.vars` de `widgets.json` (Redondeado, Recto o Llamativo; api-connector.md §8.3). Con un plugin anterior se ven con la forma clásica y el editor del hub avisa. La imagen subida desde el editor la sirve el hub (`/p/wi/…`) y llega como cualquier `image`: no necesita plugin nuevo.
  - **0.1.12, quiz con progreso, fotos y resultado en rejilla (W12; sin cambios en PHP, solo `assets/igr-w-quiz.js`):** el quiz muestra «Pregunta 2 de 4» con una barra de progreso, las respuestas con foto como tarjetas (`image` de cada opción en `widgets.json`, api-connector.md §8.3) y los productos del resultado en una rejilla. Con un plugin anterior sale como antes. Los códigos `[igr_form id=""]`, `[igr_quiz id=""]` y `[igr_banner placement=""]` no cambian: el hub ahora los muestra con «Copiar» en el editor del widget y en Banners.
  - **0.1.13, «Llamar por WhatsApp» (hub 0.36.0, `PluginRelease::WA_CALLS`, docs/diseno/llamadas-whatsapp.md §3.2; sin cambios en PHP, solo `assets/igr-w-wa.js` e `igr-w-chat.js`):** el botón flotante de WhatsApp pinta encima un segundo botón redondo «Llamar por WhatsApp» si `widgets.json` trae `wa.call`, y el chat de la web lo pone en su menú si trae `chat.whatsapp_call` (api-connector.md §8.3 y §8.4). El hub decide si sale (la opción encendida y el número con las llamadas de WhatsApp activas); el navegador solo pinta el enlace `https://wa.me/call/<número>` en otra pestaña. Con un plugin anterior no sale y el editor del widget avisa.
  - **0.1.14, URL limpia (hub 0.42.1, auditoría de seguridad 0.42.0; sin cambios en PHP, solo `assets/tracker.min.js`):** el tracker manda `page.url`, `page.referrer` y el `referrer` de los toques sin claves de pedido, tokens, códigos, contraseñas, firmas ni correos (`cleanUrl()`, `tracker/CLAUDE.md` §4). Las UTM, los click IDs y `ref` se quedan; la forma de los eventos y `schema_version` no cambian.
  - **0.1.15, borrado local (hub 0.45.0, `PluginRelease::ERASE_LOCAL`):** registra `privacy.erase_local` (§8), que estaba en el contrato pero no en `CommandsController`. Cuando el hub borra a una persona, cada sitio con el 0.1.15 o más nuevo recibe el comando; los de antes siguen sin él y el borrado del hub no cambia. Sin cambios en el navegador.
  - **0.1.16, pedidos desde el chat (hub 0.48.0, `PluginRelease::ORDER_ACTIONS`):** registra `order.prepay_offer`, `order.prepay_revert`, `order.cancel` y `order.update_address` (§8), que el hub manda solo después de que el cliente confirmó en el chat, y `Onsite\PrepayOffer` (sin contraentrega en la página de pago de un pedido con la oferta abierta). Además envía los `subscription.*` de WooCommerce Subscriptions (§6) y sube los eventos del connector a la v12 (eventos.md §8). Con un plugin anterior el hub no manda estos comandos y las suscripciones siguen sin llegar. Sin cambios en el navegador.
  - **0.1.17, envíos (hub 0.49.0, `PluginRelease::SHIPMENTS`):** envía `shipment.updated` (§6, `Collectors\ShipmentCollector`) cuando un pedido recibe una guía o cambia su estado en un plugin de seguimiento, y el comando `order.status` devuelve las guías de cualquiera de esos plugins (antes, solo WooCommerce Shipment Tracking) con su `status`. Sube los eventos del connector a la v13 (eventos.md §8) y suma «Guías y estados de los envíos» a lo que el admin dice que se envía. Con un plugin anterior, los avisos del envío solo salen con el estado del pedido. Sin cambios en el navegador.
  - **0.1.18, conversión en la tienda (hub 0.55.0, `PluginRelease::CONVERSION_WIDGETS`, modulos.md M12):** trae el paquete `assets/igr-w-store.js` (barra de envío gratis, «sale hoy» y cuenta regresiva, botón de compra fijo, sugeridos al agregar y popularidad; `tracker/CLAUDE.md` §8) y, en PHP, solo la cookie **`_igr_add`** (`Onsite\Store::added_cookie`, en `woocommerce_add_to_cart`, 10): `<ID del producto>.<unix>` por 120 s, sin HttpOnly (la lee el navegador), `SameSite=Lax`, con `COOKIEPATH` y `COOKIE_DOMAIN`, y solo si no se enviaron las cabeceras y el sitio está conectado con el tracker activo (`Slots::available()`). Así los sugeridos salen también después de un formulario que recarga la página. No identifica a nadie, no llama al hub y no toca las páginas cacheables. Con un plugin anterior el hub no manda estos widgets y el editor avisa qué sitios actualizar (`onsite/options` → `conversion_widgets`). Prueba: `tests/Wp/OnsiteTest.php`.
  - **0.1.19, puntos en el checkout, código de afiliado y preguntas en la ficha (hub 0.56.0, `PluginRelease::PRODUCT_QA` para el comando):** tres interruptores nuevos en «En el sitio», encendidos por defecto y que además dependen del hub (`onsite.points_checkout`, `affiliate_codes` y `product_qa` de `/v1/s/config`, copiados como `pc`, `aff` y `qa` en `igr_state['trk']['ons']`; un hub anterior no los manda y quedan apagados).
    - **Canjear puntos en el checkout (`pc`):** el mismo slot de «Usar saldo» (`Onsite\Wallet`, ahora también solo con `pc`) trae `data-points-ajax` (`?wc-ajax=igr_points_apply`) y `data-points-nonce` (`igr-points`) y un bloque oculto `[data-igr-points]`. `igr-wallet.js` pide `/me` una sola vez (saldo y puntos), lista las recompensas que alcanzan (`affordable`, sin las de tipo `wallet`) con «Canjear», y el clic llama desde el navegador a `POST /p/{clave}/me/redeem`: el hub descuenta los puntos y crea el cupón con `coupon.create`. Después el navegador llama a `?wc-ajax=igr_points_apply` (`Onsite\PointsCoupon`, solo con sesión y nonce), que **no llama al hub** (la única llamada síncrona sigue siendo «Usar saldo»): aplica al carrito de la sesión un cupón que exista y tenga `igr_coupon=1`; uno del dueño o inexistente no se aplica, y el motivo que da WooCommerce (el monto mínimo, por ejemplo) vuelve como mensaje sin dejar avisos repetidos. Si no se pudo aplicar, el navegador muestra el código para escribirlo en el campo de cupón y «Si no terminas la compra, el cupón queda en tu cuenta hasta el …».
    - **Código único del afiliado (`aff`):** `Onsite\AffiliateCode` encola `assets/igr-aff.js` (≤ 1,5 KB gzip, `defer`, depende de `igr-tracker`) en todas las páginas públicas donde está el tracker. Sin `?ref=` no hace nada; con él, y con el consentimiento de analítica y la cookie `_igr_aid`, pide `POST /p/{clave}/affiliate/code` una vez por sesión de pestaña, deja el código en la cookie `igr_cpn` (la aplica `PendingCoupon`, como «Aplicar a mi carrito» del popup) y muestra el aviso «Tu descuento de Ana (10 % de descuento) ya está guardado: se aplica en el carrito» (`tracker/CLAUDE.md` §8). Sin PHP por visitante: el HTML no cambia.
    - **Preguntas frecuentes en la ficha (`qa`, `Onsite\ProductQa`):** la pestaña «Preguntas frecuentes» (`woocommerce_product_tabs`, prioridad 25, después de «Descripción» e «Información adicional») y el shortcode `[igr_preguntas]` (o `[igr_preguntas id="88"]` fuera de la ficha), solo si el producto tiene preguntas guardadas por `product.qa.set` (§8). HTML del servidor igual para todos (`<details>` con la pregunta y la respuesta, todo escapado y en texto plano), sin JavaScript ni llamadas al hub; no depende de que el tracker esté encendido (`TrackerConfig::flag`). Debajo, «¿Tienes otra pregunta? Escríbenos» a `wa.me` con el primero de los «Números del negocio» del plugin (Datos → WhatsApp) y el nombre del producto, solo si hay uno; el tracker le agrega la referencia como a cualquier enlace de WhatsApp.
    - Sube los eventos del connector a la **v15** por el `gtin` del catálogo (§7; la v14 fue solo del hub). Pruebas: `tests/Unit/Onsite056Test.php`, `tests/Wp/Onsite0119Test.php`, `tracker/test/points-checkout.test.ts` y `aff.test.ts`.
  - **0.1.20, avisos del navegador a compradores (hub 0.57.0, `PluginRelease::SHOPPER_PUSH`):** un interruptor nuevo en «En el sitio», «Avisos del navegador» (`push`, encendido de fábrica), que además depende del hub (`onsite.push` de `/v1/s/config`, copiado como **`ps`** en `igr_state['trk']['ons']`; un hub anterior no lo manda y queda apagado). El plugin no guarda nada nuevo: `push.public_key` de la raíz de `/v1/s/config` ya queda en `igr_remote_config` y solo se lee para el estado de la pestaña («Activos (llave del navegador …h8U)», `BrowserPush::public_key`); el navegador recibe la llave en `widgets.json`.
    - **`Onsite\BrowserPush`** encola `assets/igr-push.js` (≤ 2 KB gzip, `defer`, depende de `igr-tracker`) en las páginas públicas donde está el tracker, solo con `ps`. Expone `window.igrPush` para «Avísame en este navegador» del formulario de stock y precio (`igr-w-commerce.js`) y, en el carrito y el pago, pinta una tarjeta discreta con los textos del hub que pide el permiso **solo si la persona toca «Sí, avísame»**; nunca abre el aviso nativo al cargar (`tracker/CLAUDE.md` §8). El HTML no cambia (mismo archivo para todos); el plugin no llama al hub.
    - **El service worker** lo sirve `Tracking\PushWorker` en `/?igr_sw=1` (§9).
    - Pruebas: `tests/Unit/Push0120Test.php`, `tests/Wp/Push0120Test.php`, `tracker/test/push.test.ts` y `push-sw.test.ts`.
  - **0.1.21, widgets a la medida (hub 0.59.0, `PluginRelease::WEB_CHAT_STYLE` y `WIDGET_LOOK`, docs/diseno/chat-web.md §8, modulos.md M12):** sin cambios en PHP ni en los ajustes: solo paquetes nuevos del navegador. `igr-w-chat.js` y `igr-w-wa.js` aplican el botón y la ventana a la medida (forma, ícono o imagen, tamaño, colores, sombra, animación, cuándo aparece, abrir solo, posición en el celular, tamaño y esquinas de la ventana, letra, cabecera, burbujas, nombre del agente, textos y estado según el horario) con `tracker/widgets/lib/launcher.ts`; `igr-w-capture.js`, `igr-w-wheel.js` e `igr-w-quiz.js`, los ajustes finos de los formularios (ancho, fondo detrás, letra y título centrado). Todo llega como variables CSS en `widgets.json` con el valor de siempre por defecto: con un plugin anterior los widgets se ven como antes. Pruebas: `tracker/test/launcher.test.ts` y `popup.test.ts`.
  - **0.1.22, clic de LinkedIn (hub 0.66.0, eventos v16):** `Tracking\RequestContext::CLICK_KEYS` suma `li_fat_id` (el parámetro del enlace de un anuncio de LinkedIn) y `Events\EventFactory::SCHEMA_VERSION` pasa a **16**; `assets/tracker.min.js` (compilado) lo guarda en `_igr_src` como los demás clics y también envía la 16. El hub lo usa para las conversiones a LinkedIn Ads y el canal «LinkedIn pagado». Sin ajustes nuevos. Prueba de contrato: `tests/Unit/EnvelopeContractTest.php` (v16).
  - **0.1.23, seguridad (hub 0.67.0, `PluginRelease::SECRET_BOX`):** sin funciones nuevas. Lo de §4 (rotación cifrada,
    solo el hub, límites locales), §5 (carriles y tope del outbox, bots), §8 (nonce atómico, comandos apagados, tope
    de cupones compartidos, roles `igr_`, enlaces de carrito), §11 (privacidad, desinstalación, spam, errores del
    admin), «Usar saldo» de a uno por cliente y 10 por hora (G4, `Onsite\Wallet`) y los paquetes del navegador de
    `tracker/CLAUDE.md` §8 (G6, G7, G14 y G18). Trae `readme.txt` con la lista de cambios (lo revisa `bin/build-zip.sh`).
    Compatible con el hub 0.66.0 (sin `secret_box` ni `typ`, todo sigue como antes) y el hub 0.67.0 con plugins
    0.1.4 o más nuevos.
  - **0.1.32, la ayuda y los casos en la tienda (hub 0.91.0, `PluginRelease::HELP_PAGE`, api-connector.md §7.3):** `Onsite\HelpSlots` pinta `[igr_ayuda]` (el buscador de la página de ayuda con sus temas, o un botón, o un enlace) y `[igr_pqr]` (el botón del formulario de peticiones, quejas y reclamos), también como bloques `imagina-growth/help` y `/case-form` (editor en `assets/igr-blocks-help.js`, que dice ahí mismo si todavía no se ve y dónde encenderlo) y como widgets de Elementor (`HelpWidget`, `CaseFormWidget`; no hace falta la versión Pro). Funciona sin WooCommerce y sin el tracker.
    - **HTML del servidor, sin JavaScript y cacheable:** un formulario `GET` y enlaces. Lo que se pinta sale de `help` de `/v1/s/config`: las banderas `hp` y `cf` van en `igr_state['trk']['ons']` y el título y los temas se leen de `igr_remote_config` solo donde está el bloque. Apagado en el hub (o con uno anterior), no se pinta nada.
    - **En su renglón:** un tema de bloques solo acomoda en la columna lo que ocupa un renglón. El botón va dentro de un `<span style="display:block">` (que también sirve en un párrafo); un enlace, en su párrafo si es un bloque o si el código está solo (`own_line`, después de `shortcode_unautop`), y suelto si va en medio de un texto.
    - **La caché de página:** al cambiar `help`, `RemoteConfig::refresh` (una tarea, nunca una visita) llama a `HelpSlots::purge_pages`: busca las páginas públicas que tienen el bloque, el código o el widget (hasta 50) y limpia solo esas con `PageCache::purge_post`. Un bloque puesto en una plantilla o en un área de widgets sale en todas las páginas: ahí la caché se limpia a mano.
    - **«Tengo un problema con este pedido» (`Onsite\OrderHelp`, `oh`):** casilla `order_help`, apagada de fábrica, que además necesita el formulario encendido en el hub. Una acción más en la lista (`woocommerce_my_account_my_orders_actions`, con el texto corto «Tengo un problema»: el renglón ya dice cuál es y el completo no cabe) y un botón debajo de la tabla dentro del pedido (`woocommerce_order_details_after_order_table`: entre las acciones, WooCommerce lo pinta en medio de un renglón y se parte), solo si el pedido es de la cuenta con la sesión abierta y nunca en la página de gracias. La firma es `PageToken::order_help` (un día); la comprueba el hub.
    - Pruebas: `tests/Wp/HelpSlotsTest.php`, `tests/Wp/OrderHelpTest.php` y `tests/WpNoWc/WithoutWooCommerceTest.php`.
  - Cookie de sesión `_igr_ct` con el subtotal del carrito (con impuestos) cuando WooCommerce escribe sus cookies: la usa la regla `cart_value_min` de los widgets. No identifica a nadie.
- **Mi cuenta → «Mis recompensas»** (`Onsite\Account`): endpoint `recompensas` por `woocommerce_get_query_vars` (WooCommerce registra la regla), entrada en `woocommerce_account_menu_items` antes de «Salir» y contenido con el slot `banner` (cuenta) y el slot `loyalty`. Mi cuenta no se cachea, así que ahí está `window.igrUser` (§9). Las reglas de reescritura se refrescan solo cuando el endpoint aparece o desaparece (`Account::sync_rewrite`, bandera `rw_flushed` en `igr_state`).
- **El programa fuera de Mi cuenta** (0.1.10, hub 0.30.0, revisión de módulos W6, `PluginRelease::STORE_WIDGETS_V2`): el botón flotante de recompensas (lo enciende el comerciante en el hub: `rewards` de `widgets.json`), `[igr_loyalty]` y `[igr_program]` (bloque «Programa de recompensas» y widget de Elementor `ProgramWidget`) se ven en cualquier página, también en caché. El HTML sigue igual para todos:
  - `window.igrConfig.account` (`Account::page_config()`, solo con «Mis recompensas» encendido y WooCommerce): `url` (Mi cuenta), `rewards` (`…/recompensas/`), `register` (si Mi cuenta deja crear cuentas, `woocommerce_enable_myaccount_registration`) y `ajax` (`admin-ajax.php`). Sin él, el navegador no pinta el botón.
  - El token de la persona con sesión llega por `admin-ajax.php?action=igr_token` (`Account::token`, `wp_ajax_` y `wp_ajax_nopriv_`): `{"token": "…"|null}` con `nocache_headers()`, el mismo `PageToken::user('wc:<id>')` de `igrUser` (1 hora). Es una lectura del mismo origen (el navegador manda la cookie; otro sitio no puede leer la respuesta) y no llama al hub. El navegador lo pide una sola vez por página y solo cuando hace falta (al abrir el botón o al pintar un slot sin `igrUser`).
  - Sin sesión, el navegador muestra el programa (`/program`) con «Crear mi cuenta» (si la tienda lo permite) e «Iniciar sesión».
- **Saldo en el checkout** (`Onsite\Wallet`, api-connector.md §5.5), solo para clientes con sesión y con `wallet` activo (desde la 0.1.19, también con `pc`: el canje de puntos va en el mismo slot, ver arriba):
  - Clásico: en `woocommerce_review_order_before_payment` (no se repinta con cada actualización). Bloques: antes del bloque `woocommerce/checkout` (fuera del árbol de React).
  - El slot va oculto; `assets/igr-wallet.js` (compilado desde `tracker/widgets/wallet.ts`) pide el saldo a `/me` con `igrUser.token` y muestra «Tienes $35.000 de saldo a favor» y el botón «Usar saldo» solo si hay saldo.
  - El clic llama a `?wc-ajax=igr_wallet_redeem` (nonce `igr-wallet`), que hace la **única llamada síncrona** al hub (`POST /v1/s/wallet/redeem`, firmada, 3 s; `cart_total` son los productos después de los otros cupones y sin envío, que el cupón no cubre) y aplica el cupón al carrito de la sesión; el checkout clásico se actualiza con `update_checkout` y el de bloques invalidando el store `wc/store/cart`. Con `409` el mensaje depende de `error.code`: sin saldo (`no_balance`), «No tienes saldo disponible por ahora»; otro canje en curso (`busy`), «Estamos aplicando tu saldo…»; carrito en otra moneda (`currency_mismatch`), «Tu saldo no se puede usar con la moneda de este carrito». Con el hub caído, «No pudimos usar tu saldo ahora». El código aplicado queda en la sesión (`igr_wallet_coupon`) para no pedir otro.
  - **0.1.27 (hub 0.78.0):** el saldo se suma a los cupones con `igr_coupon=1` aunque sean de uso individual (`Wallet::join` y `keep`, los dos filtros de WooCommerce); con uno de uso individual del dueño lo dice antes de llamar al hub (`blocked_by`). Si el cupón no entra al carrito, `give_back` lo pasa a borrador y avisa con `POST /v1/s/wallet/release` (nunca si un pedido ya lo tiene, y solo con el cupón visto apagado: si no, el hub lo busca por el carrito y lo apaga él). Si el hub no contestó `redeem`, la tarea única `igr_wallet_release` pide a los 5 minutos que suelte lo apartado; otro clic que sí funcione la cancela.
- **Envío gratis del nivel VIP** (0.1.27, hub 0.78.0, `Onsite\VipShipping`, `PluginRelease::VIP_SHIPPING`): los niveles que lo dan, ya confirmados por el negocio en el hub, llegan en `loyalty.free_shipping_tiers` de `/v1/s/config` y quedan en `igr_state['trk']['fst']`. Con sesión y la meta `igr_tier` en esa lista, marca los paquetes de envío (entra en la huella de WooCommerce: las tarifas guardadas en la sesión se recalculan al ganar o perder el nivel) y en `woocommerce_package_rates` deja en 0 la entrega más económica, sin contar la recogida en el local. No llama al hub ni toca páginas en caché. Prueba: `tests/Wp/VipShippingTest.php`.
- **Reseñas publicadas desde el hub:** el título (`igr_title`) va antes del texto (`woocommerce_review_before_comment_text`) y las fotos y videos (`igr_media`, solo http/https, imágenes con `loading="lazy"`) debajo (`woocommerce_review_after_comment_text`). `ReviewCollector` no las devuelve al hub como `review.submitted` (ni en vivo ni en la importación), salvo que alguien las retire o las cambie en WordPress (0.1.27).
- **Referidos:** el tracker guarda `?ref=` en `_igr_src`; `RequestContext::touch()` lo valida (`^[A-Za-z0-9_-]{3,32}$`) y el pedido lo lleva en `context.last_touch.referral_code` (v4). El plugin no lee `?ref=` en PHP: una página cacheada no correría ese código.
- **Encuesta «¿cómo nos conociste?»:** slot en la página de gracias (`woocommerce_thankyou`).
- **Chat de la web** (0.1.6, 0.21.0, `docs/diseno/chat-web.md` §5): el plugin solo trae el paquete
  `assets/igr-w-chat.js` (compilado desde `tracker/widgets/chat.ts`). No pinta HTML, no agrega hooks ni
  hace llamadas al hub: el runtime lo descarga cuando `widgets.json` trae un `web_chat`, y el navegador habla directo con
  los endpoints públicos del chat (`/p/{clave}/chat/messages`, `/chat/contact` y, desde la 0.1.8, `/chat/rating`). El hub
  no manda `web_chat` a un sitio que informó un plugin anterior a 0.1.6 (no tendría el paquete) y avisa en el editor
  «Actualiza el plugin del sitio a la 0.1.6». Con el chat y «WhatsApp dentro», el botón de WhatsApp aparte no se pinta
  (una sola burbuja). **0.1.8 (hub 0.26.0, chat-web.md §7):** trae el chat rediseñado (≤ 12 KB gzip: inicio con preguntas
  sugeridas, opciones y tarjetas, tema oscuro, calificación, sonido); con el 0.1.6 o el 0.1.7 el sitio sigue con el chat
  de antes, que el hub atiende igual, y el editor avisa «Actualiza el plugin a la 0.1.8 para ver el chat nuevo».
  **0.1.31 (hub 0.90.0, `PluginRelease::WEB_CHAT_CHECK`, chat-web.md §10):** sin cambios en PHP: trae `assets/igr-w-verify.js`,
  la tarjeta para comprobar quién es con un código, que el chat baja solo cuando hace falta. Con uno anterior el código se
  escribe en el mensaje.
  **0.1.11 (hub 0.32.0, revisión de módulos C9, `PluginRelease::WEB_CHAT_MEDIA`; sin cambios en PHP, solo el paquete):**
  el chat muestra las fotos y los PDF que manda el negocio (consulta `v=3`); con el 0.1.8 al 0.1.10 llegan como enlace
  en el texto y el editor avisa «Actualiza el plugin a la 0.1.11» (`onsite/options` → `web_chat.no_media_sites`).
- **Widgets de la tienda 0.1.9** (hub 0.26.1, `PluginRelease::STORE_WIDGETS`; sin cambios en PHP, solo los paquetes de
  `assets/`): el disparador «Al hacer clic en un elemento» abre el widget con el selector guardado (y el «Quiz de
  productos» de fábrica, sin selector, sale como un botón flotante); la barra de arriba empuja la página y corre el menú
  fijo del tema en lugar de taparlo, y en el celular va en una línea; el teaser, la ruleta y el banner «marca» usan el
  color de la marca. Con un plugin anterior todo sale como antes y el editor del widget avisa «Actualiza el plugin a la
  0.1.9» (`onsite/options` → `store_widgets`).
- **Popup de la 0.1.10** (hub 0.30.0, revisión de módulos W2–W4; `PluginRelease::STORE_WIDGETS_V2`): los paquetes de
  `assets/` traen el popup con la marca (la imagen al lado en el escritorio y pequeña arriba en el celular), la hoja
  inferior en el celular, «No, gracias», el vencimiento o la cuenta regresiva del cupón, «Aplicar a mi carrito» y
  «Recíbelo por WhatsApp». «Aplicar a mi carrito» usa la Store API (con su `Nonce`) si el carrito ya tiene productos; si
  no, deja la cookie `igr_cpn` con el código y **`Onsite\PendingCoupon`** lo aplica al agregar el primer producto
  (`woocommerce_add_to_cart`, también desde la Store API) o al abrir el carrito o el checkout (`template_redirect`,
  páginas que no se cachean). Solo cupones de Imagina Growth (`igr_coupon`), validados antes con `WC_Discounts` para no
  dejar avisos de error; la cookie se borra al aplicarlo o si ya no sirve, y sigue si falta el monto mínimo. Sin
  llamadas al hub y sin tocar las páginas cacheables. Con un plugin anterior el popup sale como antes y el editor avisa
  «Actualiza el plugin a la 0.1.10» (`onsite/options` → `popup_widgets`). Pruebas: `tests/Wp/PendingCouponTest.php`.
- **Botón de WhatsApp 0.1.10** (hub 0.30.0, revisión de módulos W9, `PluginRelease::STORE_WIDGETS_V2`; sin cambios en PHP,
  solo `assets/igr-w-wa.js`): el color que eligió el comerciante (verde de WhatsApp o su marca), el saludo según el
  horario del negocio y, en la ficha de un producto, el mensaje con el nombre (`igrPage.product.name`, que ya da
  `PageData`) y la dirección del producto. Con un plugin anterior el botón sale verde, sin saludo ni producto, y el editor
  avisa «Actualiza el plugin a la 0.1.10» (`onsite/options` → `wa_button`).

## 11. Consentimiento y privacidad

- **Casillas de marketing en el checkout:**
  - Clásico: `woocommerce_review_order_before_submit` para mostrarlas y `woocommerce_checkout_create_order` para guardar la meta `_igr_consents`.
  - Bloques: `woocommerce_register_additional_checkout_field()` (WC 8.9+) con un campo por canal.
  - Van sin marcar, con el texto y la versión que da el hub (en caché diaria).
- **Banner de cookies**, en este orden (el mismo del script; `docs/api-connector.md` §7):
  1. El aviso activo que se lee por su cookie (0.1.30, `Consent\Banners`: Cookie Notice, Moove, Borlabs, iubenda, WP Cookie Consent
     y CookieYes): una fila `[nombre, respondió, analítica, marketing]` que corre igual en PHP y en el navegador. Va antes que
     la WP Consent API, que responde «sí» a todo cuando el aviso no la usa. Agregar uno es una entrada en `Banners::KNOWN` y sus
     casos en `tests/fixtures/consent-banners.json` (los corren `ConsentBannersTest` y `tracker/test/consent-banners.test.ts`),
     sin tocar el script. Al navegador solo viaja la fila del aviso activo.
  2. WP Consent API (`wp_has_consent('marketing')`) cuando existe.
  3. Complianz y Cookiebot, por su cookie.
  4. Real Cookie Banner sin WP Consent API **no se puede leer** (`Banners::readable`): siempre estricto y se dice en «Datos».
  5. Si no hay ninguno, el banner ligero propio (opcional).
  El estado se pasa al tracker y a cada evento (`context.consent`).
- **Herramientas de privacidad de WordPress:** se registran `wp_privacy_personal_data_exporters` y `wp_privacy_personal_data_erasers`. Al exportar o borrar desde WordPress se crea la solicitud equivalente en el hub.
- **Registros y logs:** con `Pii::mask()` y sin payloads completos salvo en modo depuración temporal (se apaga solo a las 24 h).
- **Solicitudes de privacidad que no llegan** (0.1.23, G16, `Privacy\PrivacyTools`): sin conexión o con el hub caído se
  reintentan con espera; al agotarse, se quita el correo de la cola y queda en `igr_privacy_failed` solo el tipo, un
  hash corto del correo, la solicitud de WordPress y la hora (las últimas 50), con un error en el registro y un aviso en
  Diagnóstico para repetirla desde Herramientas.
- **Desinstalar** (0.1.23, G9, `Installer::uninstall`, también en cada sitio de un multisitio): quita las tareas
  programadas, la tabla del outbox, los roles `igr_` de `igr_roles`, las opciones y transients `igr_%`, las metas de
  usuario `igr_%`/`_igr_%` y las metas internas de pedidos y productos (`_igr_ctx`, `_igr_cart_token`, `_igr_paid_sent`,
  `_igr_shipments_sent`, `_igr_hash`, `_igr_price`, `_igr_stock_status`, también en HPOS). Se quedan los pedidos, sus
  notas, los consentimientos `_igr_consents` (prueba legal), las reseñas, los cupones y las preguntas `_igr_qa`.
  `uninstall.php` registra un autoload PSR-4 mínimo.
- **Formularios marcados como spam** (0.1.23, G8): Gravity Forms (`status = spam`) y Fluent Forms (estado de la
  entrada) no mandan `form.submitted`; Contact Form 7 y WPForms ya no llamaban al hook con spam.
- **El admin no muestra texto de la URL** (0.1.23, G17): el error de una acción va en un transient por usuario
  (`igr_admin_error_<id>`, 5 min) y la URL solo lleva `igr_error=1`.

## 12. Interfaz de administración (React)

Menú «Imagina Growth» con estas pestañas:

| Pestaña | Contenido |
|---|---|
| **Estado** | conexión, cuenta, lo que pasó en la tienda en las últimas 24 horas (con nombres como «Pedidos pagados», no `order.paid`), último envío, datos esperando y los que no se pudieron enviar, el último aviso explicado (`Admin\Wording::error`: qué pasó y qué hacer, sin `HTTP 401`), versión del plugin; aviso si las tareas programadas van atrasadas; botón **«Importar y enviar ahora»** (`Admin\SyncNow`) |
| **Datos** | qué se envía (activar o desactivar por tipo), excluir roles (administradores por defecto), páginas excluidas, estados pagados, pasarelas offline |
| **Formularios** | detectados, mapeo de campos y prueba de envío |
| **Consentimiento** | textos, casillas del checkout y modo de banner |
| **En el sitio** | interruptores de los elementos automáticos («Avísame», «Avísame si baja», puntos, «Mis recompensas», «Usar saldo», banner superior, recomendaciones, desde la 0.1.19 canje de puntos en el checkout, código del afiliado y «Preguntas frecuentes», desde la 0.1.20 «Avisos del navegador» con su estado y desde la 0.1.32 «Tengo un problema con este pedido», que viene apagado; los de fidelización, los avisos y ese botón también dependen del hub) y cómo poner los slots (bloques, shortcodes y Elementor) |
| **Diagnóstico** | tareas programadas, «Datos de tu tienda por enviar» (en espera, enviándose, enviados y los que no se pudieron enviar, con reintento manual y el motivo en palabras), y el informe técnico para soporte plegado en un `<details>` con el código del sitio. Sin jerga (auditoría U5): nada de «outbox», `event_id` ni `pending` a la vista |
| **Avanzado** | dominio de seguimiento, modo de píxel, importación histórica, desconexión |

**«Importar y enviar ahora»** (`Admin\SyncNow`, AJAX `igr_sync_now`, solo `manage_options` con nonce): si Action Scheduler no corre (WP-Cron sin visitas o `DISABLE_WP_CRON` sin cron real), la importación y el envío no avanzan. El botón hace el mismo trabajo en tramos de ~15 s (lotes de `Runner::step(false)` + `Flusher::run`) que la página repite hasta terminar, con el avance por entidad y el error exacto del hub si lo hay. La primera llamada arranca la importación si nunca corrió o falló, la reanuda si estaba en pausa y adelanta los reintentos (`Outbox::expedite()`). Es la única excepción a «nada de HTTP en la petición del admin»: la pide el administrador y nunca corre en la de un visitante.

**WP-CLI:** `wp igr status`, `wp igr flush`, `wp igr backfill`, `wp igr resync-catalog`, `wp igr test-event`, `wp igr demo-store` (solo con `WP_ENVIRONMENT_TYPE=local`).

## 13. Presupuesto de rendimiento

- **Páginas cacheables:** cero consultas extra. En las no cacheadas, como máximo 2 consultas y menos de 3 ms.
- **Checkout:** menos de 10 ms añadidos (una inserción en el outbox por evento y la lectura de cookies).
- **Opciones:** ninguna opción autocargada de más de 1 KB. Todas con prefijo `igr_` y `autoload = no` salvo la mínima de configuración.
- **Assets:** el tracker pesa como máximo 6 KB gzip. El script de widgets solo se carga si hay widgets activos. El admin solo carga en sus propias páginas.
- **CI:** prueba de rendimiento que mide con Query Monitor (en modo de prueba) las consultas y el tiempo añadido en la portada, el producto, el carrito y el checkout de la tienda de prueba.

## 14. Pruebas y matriz de compatibilidad

- PHPUnit + WP test suite, una prueba por recolector (el evento generado se valida contra el JSON Schema del hub) y Playwright con `wp-env`.
- **Matriz mínima antes de cada versión:**

| Categoría | Probar con |
|---|---|
| Temas | Astra, Kadence, Woodmart, Flatsome, Blocksy, Hello + Elementor |
| Constructores | Gutenberg, Elementor, Bricks |
| Caché | LiteSpeed Cache (OpenLiteSpeed), WP Rocket, Cloudflare APO |
| Checkout | clásico y de bloques |
| Pasarelas | Wompi, ePayco, Mercado Pago, PayU, Bold, contraentrega, transferencia |
| Formularios | todos los de §6 |
| Ecosistema | JetEngine y JetFormBuilder (Crocoblock), Imagina Search, Imagina Turbo |

### 14.1 Cómo correr las pruebas

- **Unitarias** (sin WordPress: firma v1 y v2 con los vectores compartidos de `hub/tests/fixtures/signature/vectors.json`, UUID, JSON, montos, cifrado, PII, backoff y contrato del sobre): `vendor/bin/phpunit`.
- **Con WordPress y WooCommerce reales** (contrato de cada evento contra `hub/resources/schemas/events`, outbox y envío, comandos, importación y conciliación). Usan una base de datos dedicada que la suite vacía:

  ```bash
  WP_CORE_DIR=/ruta/wordpress WC_PLUGIN_DIR=/ruta/wordpress/wp-content/plugins/woocommerce \
  WP_TESTS_DB_NAME=wp_igr_tests WP_TESTS_DB_USER=root WP_TESTS_DB_PASSWORD=root WP_TESTS_DB_HOST=127.0.0.1:3306 \
  vendor/bin/phpunit -c phpunit-wp.xml.dist
  ```
- **Sin WooCommerce** (un sitio corporativo con restos de una tienda que se quitó: importación, conciliación, reintento al actualizar y textos de la página): las mismas variables con `vendor/bin/phpunit -c phpunit-wp-nowc.xml.dist`. Pone `IGR_TESTS_NO_WC=1`, así que el arranque no carga WooCommerce y solo corre `tests/WpNoWc`. La CI corre las dos suites.
- **Actualizar desde cada versión publicada** (0.1.26): `vendor/bin/phpunit -c phpunit-upgrade.xml.dist` con las mismas variables. Instala cada versión en un WordPress con WooCommerce, sube encima el zip de este código con el instalador de WordPress y comprueba que la petición termina bien y que el cambio de versión queda anotado después. Las versiones salen de las etiquetas de `tests/fixtures/upgrade/versions.txt` (`git fetch --tags`); al publicar una versión nueva del plugin se agrega la anterior.
- **PHPCS:** `vendor/bin/phpcs` (WordPress-Extra, `phpcs.xml.dist`; los avisos se muestran y solo los errores cortan la CI). Cuidado con `phpcbf`: `CapitalPDangit` cambia el valor del contrato `'wordpress'` por `'WordPress'`; esas líneas llevan `phpcs:ignore`.
- **Plugins de formularios en la suite de WordPress:** si `contact-form-7` y `wpforms-lite` están instalados junto a WooCommerce (`WC_PLUGIN_DIR/..`), el arranque los carga y `FormsTest` hace envíos reales con cada uno; si faltan, esas pruebas se saltan (`IGR_TESTS_NO_FORMS=1` los ignora).
- **Navegador de punta a punta (Playwright):** desde `tracker/`, `IGR_E2E_WP_DIR=/ruta/wordpress IGR_E2E_WP_CLI="wp --allow-root" npm run e2e -- --trace off`. Levanta la tienda (8080) y el hub simulado (8090), conecta el sitio, prueba vistas, `_igr`, WhatsApp, banner, encuesta, `identify` y el píxel de compra, y al final lo desconecta. La tienda necesita enlaces permanentes `/%postname%/`, el connector con las dependencias de desarrollo (el hub simulado valida con `opis/json-schema`) y en `wp-config.php` `if ( getenv( 'IGR_HUB_URL' ) ) { define( 'IGR_HUB_URL', getenv( 'IGR_HUB_URL' ) ); }`: el plugin no lee variables de entorno, y así la prueba lo apunta al hub simulado (así la arma la CI).
- **Hub simulado** para probar de punta a punta sin el hub real: `MOCK_HUB_DATA=/tmp/mockhub php -S 127.0.0.1:8090 tests/fixtures/mock-hub.php`. Verifica la firma v1 o v2 como el hub (nonce v2 de un solo uso; anuncia `signature`, que se cambia con `POST /_config`, y cuenta las firmas por versión en `signature_versions`), valida cada evento contra los esquemas y expone `GET /_state` (eventos, pedidos por estado, conciliación recibida) y `POST /_reset`. **Fase 3:** sirve los endpoints públicos de §8.3 con datos de prueba (`visitor.json`, `widgets/{id}/submit`, `reco`, `watch`, `me` con `redeem` y `share` —desde la 0.30.0 también `history` y `ways_to_earn`—, `reviews` con `badges`, `points`, `program` con sus secciones, `banner`) con la misma forma que el hub real (la fija `hub/tests/Contract/PublicEndpointsContractTest.php`), y `POST /v1/s/wallet/redeem`, que crea el cupón en el sitio con `coupon.create` firmado antes de responder. `POST /_config` reemplaza claves de primer nivel (`widgets`, `reco`, `wallet_balance`, `onsite`, `consent`, `measurement` y `rewards`, que `widgets.json` devuelve tal cual). **0.21.0:** el chat de la web (`POST` y `GET /p/{pk}/chat/messages`, `POST /chat/contact`, con `401 chat_expired`, `poll_ms` y el mismo `client_id` idempotente), una respuesta de prueba del agente (`chat.reply` en `/_config`; `null` la apaga) y `POST /_chat/reply {text, name}` para que una persona tome la última conversación; `widgets.json` no trae `web_chat` si el sitio informó un plugin anterior a 0.1.6. **0.30.0:** el cupón del envío trae `expires_in` y `POST /p/{pk}/widgets/{id}/whatsapp {code}` («Recíbelo por WhatsApp») responde `202` y guarda el toque en `wa_claims` de `/_state`. **0.1.30:** `POST /_config {"address": "pending"|"full"|"copy"}` hace que los endpoints firmados respondan como a una tienda en otra dirección (202 que espera, 503 `address_pending` o 403 `site_copy`; docs/api-connector.md §4.3) y `GET /v1/s/config` siempre trae `address`; `{"coupons_down": true}` responde el cupón con `retry: true`, y `{"chat_verify": true}` pide la comprobación del chat (429 con `verify`).
- **Recorrido local:** `IGR_HUB_URL=http://127.0.0.1:8090 wp igr connect IGR-XXXX-XXXX-XXXX`, `wp igr backfill --now --flush --delay=0`, `wp igr status`, `wp igr flush --all`, `wp igr disconnect --wipe`. `wp igr demo-store` (solo con `WP_ENVIRONMENT_TYPE=local`) crea la tienda de prueba.
- **Objetos JSON vacíos:** `identity`, `context`, `properties`, `order.meta`, `billing`, `shipping`… deben viajar como `{}`. Usa `Json::obj()` o `new \stdClass()` y valida siempre el JSON exacto del outbox (decodificarlo como arreglo convierte `{}` en `[]`).

## 15. Distribución y actualizaciones

- Distribución y actualizaciones por **Imagina Updater** (el sistema propio de licencias y actualizaciones remotas).
- **Mientras tanto:** cada release del hub en GitHub publica el zip del plugin (`connector/bin/build-zip.sh`):
  `imagina-growth-connector-<versión>.zip` y `imagina-growth-connector.zip` (nombre fijo, para
  `releases/latest/download/imagina-growth-connector.zip`). Se instala en WordPress con Plugins → Añadir nuevo →
  Subir plugin. El paquete del hub también lo trae en `public/downloads/imagina-growth-connector.zip`: el botón
  «Descargar plugin» de Sitios (y el paso 1 de «Conectar una web» cuando es de WordPress) baja el de la misma versión del hub.
- El plugin es gratis de instalar y solo funciona con una cuenta del hub.
- Versionado semántico. El hub conoce la versión mínima compatible y avisa en el panel si un sitio está desactualizado.
- **Aviso en el admin de WordPress** (`Admin\UpdateNotice`): `/v1/s/config` trae `plugin` (`min_version`,
  `latest_version`, `download_url` = `{hub}/downloads/imagina-growth-connector.zip`) y queda guardado con el resto de la
  configuración, así que el aviso no hace ninguna llamada al hub al cargar el admin. Con una versión menor que la mínima:
  aviso de error en todo el admin para quien puede actualizar plugins. Con una más nueva: aviso informativo en el
  Escritorio, en Plugins y en la página del plugin, que se puede ocultar hasta la siguiente versión (meta del usuario
  `igr_dismissed_update`). Un enlace que no sea http(s) se cambia por el del hub conectado. `config/igr.php`
  (`plugin.latest_version`) sube junto con la cabecera del plugin: lo revisa `tests/Unit/Config/PluginReleaseTest.php`.

### 15.1 La petición que actualiza

Cuando WordPress reemplaza la carpeta del plugin, esa petición sigue con las clases que ya tenía en memoria y toma del disco, ya
nuevo, las que falten. De la 0.1.2 a la 0.1.25, en las tiendas con WooCommerce, terminaba en un error fatal: `EventFactory` nuevo
llamaba a `RemoteConfig::schema_version()` y `RemoteConfig` era el de antes. Desde la 0.1.26 (`Updating`):

- **En esa petición no se genera ningún evento:** `EventFactory::current()` devuelve `null` y `Recorder::record()` no guarda nada.
  La foto de versiones (`igr_versions`) tampoco se toca, así que la versión nueva anota el cambio, también el de otros plugins
  actualizados a la vez, en la siguiente revisión: `admin_init` (cada 5 minutos como mucho) o la tarea del latido.
- **Se sabe de dos formas:** por el instalador de WordPress (`upgrader_source_selection` y `upgrader_post_install`) y, desde una
  versión que no tenía `Updating`, porque `Updating::VERSION` (los archivos) no es `IGR_VERSION` (la memoria). La segunda cubre
  también a un visitante cuya petición iba a mitad de camino.
- **Al publicar, `Updating::VERSION` sube con la cabecera, `IGR_VERSION` y el `Stable tag`:** `bin/build-zip.sh` no arma el zip si
  no coinciden.
- `EventFactory::current()` pregunta por `Updating::active()` antes de usar otra clase del plugin. Un código nuevo que corra en
  `upgrader_process_complete`, `admin_footer` o `shutdown` debe poder convivir con clases de versiones anteriores.

## Las webs sin el plugin (0.95.0)

- **Los avisos de cookies que se leen por su cookie (0.95.0)** viven también en `tracker/src/web/banners.ts`, para las webs sin el plugin: un aviso nuevo en `Consent\Banners` se agrega allá en el mismo cambio (lo compara `tracker/test/web/permission.test.ts`).
- Si en la página están el plugin y el código de una línea, manda el plugin (`window.igrConfig` existe): el plugin no tiene que hacer nada.
- `assets/*.js` cambiaron solo en los nombres cortos que pone la compilación. No hace falta subir la versión del plugin.
