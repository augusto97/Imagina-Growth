# Modelo de datos

> **MariaDB** guarda lo transaccional y los perfiles: lo que se lee y modifica fila a fila.
> **ClickHouse** guarda los eventos y la analítica: lo que se agrega sobre millones de filas.
> **Redis** guarda colas, caché del mapa de identidad, contadores de frecuencia, límites y bloqueos.

Convenciones para MariaDB:
- IDs ULID con prefijo legible en la API (`ct_`, `ws_`, `st_`…). En la base son `CHAR(26)`.
- `workspaces` y `sites` tienen además un `ch_id` numérico (`INT UNSIGNED`, autoincremental y único) que es el `workspace_id` y `site_id` de ClickHouse.
- Toda tabla de negocio lleva `workspace_id` (índice compuesto como primera columna) y el trait `BelongsToWorkspace`.
- Montos en `DECIMAL(18,2)` con su `currency`. Cuando hace falta comparar se agrega `*_ws` (convertido a la moneda del espacio de trabajo con la tasa del día o la última anterior, tabla `fx_rates`; sin tasa queda en 0 y `igr:fx:fill-missing` lo corrige cuando la hay).
- PII cifrada con los casts `encrypted` de Laravel más un **índice ciego** (`*_bidx` = HMAC-SHA256 con una clave por espacio de trabajo) para buscar por igualdad.
- Fechas en UTC; la zona horaria del espacio de trabajo y la del contacto se guardan aparte.

---

## 1. Plataforma y acceso (MariaDB)

| Tabla | Columnas clave |
|---|---|
| `accounts` | id, type (`agency`, `direct`), name, legal_name, tax_id, country, billing_email, plan_id, billing_cycle (`monthly`, `annual`), status |
| `workspaces` | id, ch_id, account_id, name, slug, country, timezone, currency, locale, industry, legal_name, privacy_policy_url, settings (json: estados pagados, ventanas de atribución, límites de frecuencia, captura temprana `early_capture` y quién la aceptó `early_capture_accepted`, modo de consentimiento), brand_kit (json: logo, colores, tono de voz), status (`active` o `closed`), closed_at, closed_by, purge_at («Cerrar este negocio», 0.34.0: 30 días para descargar o reabrir y borrado completo en `purge_at`, a los 60; `settings.closure.sites` guarda el estado de cada sitio para reabrirlo) |
| `users` | id, name, email, password, two_factor_secret, locale, last_login_at, menu_notice_seen_at (0.20.0: cerró el aviso del menú nuevo, `diseno/enfoque-v3.md` §3.1), two_factor_exempt_until (0.44.1: cuenta para el revisor de Meta o Google, entra a su negocio sin la 2FA hasta esa fecha; nunca para quien administra la plataforma; `TwoFactorRequirement`), pending_email, pending_email_token (sha256) y pending_email_expires_at (0.81.0, `2027_10_19_810101`: el correo nuevo que falta confirmar), two_factor_reset_at (0.81.0: la plataforma le quitó la 2FA y se le pide activarla otra vez con cualquier rol) |
| `workspace_user` | workspace_id, user_id, role (`owner`, `admin`, `marketing`, `agent`, `viewer`), notifications (json: `monthly_report` y `weekly_report` en falso si esa persona apagó el informe por correo; sin la clave, le llega) |
| `account_user` | account_id, user_id, role (`agency_owner`, `agency_member`), notices (json, 0.87.0: por dónde quiere «Clientes de tu agencia» de «Mis avisos», `{in_app, email, push}`; null = por los tres). `updated_at` dice cuándo la invitaron, le cambiaron el perfil o decidieron que siguiera entrando por última vez: elegir sus avisos no lo mueve. Solo lo escribe `ChangeAgencyTeam` (0.87.0) |
| `user_sessions` | id (`uss_`), user_id, device_type, os, browser, ip_hint? (la IP recortada: «190.85.x.x»), ip_hash? (HMAC con la clave de la app), created_at, last_seen_at, revoked_at?. Índice (user_id, last_seen_at). Una fila por sesión del panel, para listarlas y cerrarlas (0.34.0, A14; las sesiones viven en Redis). Las de más de 30 días se borran al abrir otra |
| `site_connect_codes` | id, workspace_id, code_hash, site_url?, nonce?, return_url?, platform?, name?, created_by, expires_at (10 min), used_at? |
| `sites` | id, ch_id, workspace_id, platform (`woocommerce`, `wordpress` y, desde la 0.95.0, `shopify`, `tiendanube`, `wix`, `webflow`, `squarespace` y `other`), install (0.95.0: `plugin` o `script`, cómo se conectó; qué puede lo dice `SiteCapabilities`), url, domains (json), public_key, secret (cifrado; vacía si se conectó con la línea de código), secret_rotated_at, previous_secret (cifrado)?, previous_secret_expires_at?, pending_secret (cifrado)? y pending_secret_at?, removed_at? (0.79.0: eliminado de las listas; la fila se queda porque sus pedidos y eventos apuntan a ella) (rotación sin respuesta del sitio, 0.67.0), rest_url, name, status (`pending`, `connected`, `degraded`, `disconnected`), timezone, currency, plugin_version, wp_version, wc_version, php_version, capabilities (json: formularios detectados, HPOS, checkout de bloques, COGS), backfill_state (json: progreso y conciliación que informa el plugin), settings (json: estados pagados, contraentrega, pasarelas offline; ver `api-connector.md` §5.1), health (json: último heartbeat), connected_at, last_seen_at, last_event_at, script_seen_at? (0.95.0: la última vez que se vio la línea de código funcionando), tracking_domain? |
| `api_keys` | id, workspace_id, name, token_hash, scopes (json), last_used_at |
| `audit_logs` | id, workspace_id, user_id?, action, subject_type, subject_id, changes (json), ip_hash, created_at. Índices (workspace_id, created_at), (workspace_id, id) y (workspace_id, user_id, id) para el registro filtrado con cursor (0.31.0, A8) |
| `feature_flags` | Laravel Pennant por espacio de trabajo y plan |
| `ingest_rejections` | id, workspace_id, site_id, event_id, event, reason, sample (json truncado y sin PII), created_at. Se purga a los 7 días |
| `workspace_invitations` | id, workspace_id, email, role, account_role? (`agency_owner`, `agency_member`: al aceptarla entra también a los negocios de todos los clientes de la agencia), token_hash, invited_by, expires_at, accepted_at? |

## 2. Contactos e identidad

| Tabla | Columnas clave |
|---|---|
| `contacts` | id, workspace_id, email (cifrado), email_bidx, phone (cifrado), phone_bidx, phone_tail_bidx (0.78.0: índice ciego de los 4 últimos dígitos, para buscar en la bandeja), first_name (cifrado), last_name (cifrado), name_prefix_bidx (json: índices ciegos de los prefijos del nombre, para la búsqueda por prefijo de M03), name_source? (0.36.3: `whatsapp_profile` = el nombre es el provisional del perfil de WhatsApp, que reemplaza un nombre de verdad; 0.36.4: `whatsapp_contacts` = el nombre con el que el negocio guardó a la persona en sus contactos de Imagina Whats, por encima del perfil y también reemplazable por uno de verdad; null = un nombre de verdad o ninguno), birthday?, renewal_at? (fecha de renovación del flujo 20, Fase 5; importación, API o perfil), city, region_code, country, locale, timezone, lifecycle_stage (`visitor`, `subscriber`, `lead`, `customer`, `repeat`, `vip`, `at_risk`, `lost`), first_seen_at, last_seen_at, first_source (json), first_order_source (json), hdyhau (respuesta a «¿cómo nos conociste?»), orders_count, revenue_total_ws, aov_ws, first_order_at, last_order_at, avg_days_between_orders, refunds_count, coupon_orders_ratio, rfm_r, rfm_f, rfm_m, rfm_segment, predicted_clv_12m_ws, churn_risk (0-1), churn_band, expected_next_order_at, engagement_score, lead_score, preferred_hour, preferred_channel, category_affinity (json top 5), price_band, points_balance, tier_id, wallet_balance_ws, referral_code, custom_attributes (json), tags (json), merged_into_id?, deleted_at |
| `contact_identities` | id, workspace_id, contact_id, type (`anonymous_id`, `customer_ref`, `email_hash`, `phone_hash`, `wa_id`, `wa_bsuid` (el BSUID que Meta da a cada cliente de WhatsApp; lote 4), `link_token`, `external`), value, site_id?, first_seen_at, last_seen_at. Único (workspace_id, type, value). **`email_hash` y `phone_hash` se guardan como HMAC con la clave del espacio de trabajo** (el mismo índice ciego de `contacts`), no como SHA-256 plano: un SHA-256 plano de un correo se puede revertir con un diccionario. El SHA-256 que piden Meta y Google se calcula al enviar, desde el dato cifrado |
| `contact_merges` | id, workspace_id, winner_id, loser_id, reason, snapshot (json), reverted_at? |
| `contact_not_duplicates` | id, workspace_id, contact_id, other_id (el par en orden, único), user_id?, created_at. «No es la misma persona» en los posibles duplicados del perfil (0.33.0, K15) |
| `contact_notes` | id, workspace_id, contact_id, user_id, body, created_at |
| `custom_attribute_defs` | id (`cfd_`), workspace_id, key, label, type (`text`, `number`, `date`, `bool`, `enum`), options (json), source, is_sensitive, ai_fill (el agente con IA lo puede llenar), ai_hint (qué guardar, hasta 200), position, created_by (0.24.0) |

**Índices:** (workspace_id, email_bidx), (workspace_id, phone_bidx), (workspace_id, phone_tail_bidx), (workspace_id, rfm_segment), (workspace_id, last_order_at), (workspace_id, expected_next_order_at), (workspace_id, lifecycle_stage).

## 3. Consentimiento y supresión

| Tabla | Columnas clave |
|---|---|
| `contact_consents` | id, workspace_id, contact_id, channel (`email`, `whatsapp`, `sms`, `push`, `ads`), purpose (`marketing`, `transactional`), status (`granted`, `revoked`, `pending_double_optin`), source (`checkout`, `form:<id>`, `widget:<id>`, `import`, `whatsapp_reply`, `admin`, `api`), legal_text_version, granted_at, revoked_at. Único (workspace_id, contact_id, channel, purpose) |
| `consent_events` | historial inmutable (solo inserción): id, workspace_id, contact_id, channel, purpose, action, source, legal_text_version, evidence (json: page_url, ip_hash, ua_hash, form_snapshot), occurred_at |
| `legal_texts` | id, workspace_id, kind (`marketing_consent`, `privacy_notice`), version, body, published_at |
| `suppressions` | id, workspace_id, channel, value_bidx, reason (`bounce`, `complaint`, `unsubscribe`, `rne`, `repep`, `manual`, `wa_block`, `erased`: borrado a pedido de la persona, bloquea solo lo comercial, 0.78.0), created_at |
| `excluded_registry_imports` | id, country (`CO`: RNE de la CRC; `MX`: REPEP), file_hash, rows, imported_at |

## 4. Comercio

| Tabla | Columnas clave |
|---|---|
| `orders` | id, workspace_id, site_id, external_id, number, contact_id?, status, is_paid, is_cod (contraentrega: «venta por confirmar» hasta cobrarse), paid_at, currency, subtotal, discount, shipping, tax, total, refunded, total_ws, net_ws, cost_ws?, payment_method_id, payment_method_title, is_offline_payment, shipping_city, shipping_region_code, shipping_country, coupon_codes (json), coupon_discounts? (json: lo que rebajó cada cupón, 0.75.0), items_count, is_first_order, order_index (n.º de compra del contacto), created_via, channel_first, channel_last, utm_last (json), wc_attribution (json), attributed_message_id?, attributed_flow_id?, attributed_campaign_id?, attributed_referral_id?, attributed_affiliate_id?, customer_ref?, created_at y updated_at (**fechas de la tienda**: creación y última modificación del pedido), projected_at (cuándo lo escribió el hub), snapshot_hash (hash de la última foto aplicada: la misma foto no se reescribe), pay_url? (0.16.0: el enlace «pagar este pedido» de WooCommerce de `order.payment_pending`, cifrado, solo HTTPS; se borra al pagarse) |
| `order_items` | id, workspace_id, order_id, product_id (interno), external_product_id, external_variation_id?, sku, name, category_ids (json), qty, unit_price, line_total, cost? |
| `products` | id, workspace_id, site_id, external_id, parent_external_id?, type, sku, name, slug, permalink, page_key? (0.95.0), image_url, brand?, gtin? (0.56.0), short_description?, description?, specs? («Material: Lana», una línea por atributo) y tags? (0.80.0, `2027_10_12_800601`, texto plano para el agente con IA), price, regular_price, sale_price?, stock_status, stock_qty?, rating_avg, rating_count, cost?, status, content_hash, views_30d, purchases_30d, view_to_purchase_30d, updated_at |
| `product_categories` | id, workspace_id, site_id, external_id, parent_external_id?, name, slug |
| `carts` | id, workspace_id, site_id, token, contact_id?, anonymous_id, items (json), subtotal, currency, coupons (json), status (`active`, `abandoned`, `recovered`, `converted`, `expired`), checkout_started_at?, abandoned_at?, last_activity_at, restore_url_token, recovered_order_id? |
| `coupons_issued` | id, workspace_id, site_id, code, contact_id?, source_type (`flow`, `campaign`, `loyalty`, `referral`, `widget`, `wallet`; `affiliate` desde la 0.56.0), source_id, kind (`percent`, `fixed_cart`, `fixed_product`, `free_shipping`), amount, expires_at, external_coupon_id, redeemed_order_id?, status |
| `subscriptions_mirror` | id, workspace_id, external_id, contact_id, status, next_payment_at, total, billing_period |
| `fx_rates` | date, base, quote, rate, source?, fetched_at? (§18: base USD, una fila por día y moneda) |

## 5. Segmentos, flujos, campañas y mensajes

| Tabla | Columnas clave |
|---|---|
| `segments` | id, workspace_id, name, description, definition (json AST, ver `hub/CLAUDE.md` §6), kind (`dynamic`, `static`), is_system, member_count, revenue_ws, last_computed_at, folder |
| `segment_memberships` | segment_id, contact_id, workspace_id, entered_at. PK (segment_id, contact_id) |
| `flows` | id, workspace_id, name, status (`draft`, `active`, `paused`, `archived`), trigger (json), current_version_id, template_key?, goal (json), reentry_policy (json), stats (json), activated_at (la primera vez que se encendió), resumed_at (la última; 0.89.0) |
| `flow_versions` | id, flow_id, version, graph (json: nodos y aristas), settings? (json: el disparador, la meta, la reentrada y las exclusiones que esperan en el borrador hasta publicar; 0.78.0, `2027_09_28_780702`), published_at, published_by |
| `flow_threshold_skips` | id, workspace_id, flow_id, contact_id. Único (flow_id, contact_id). Quienes ya cumplían el umbral cuando se activó con «solo desde ahora»: no entran hasta que dejen de cumplirlo y vuelvan a llegar (0.78.0, `2027_09_28_780703`) |
| `flow_watches` | flow_id (PK), workspace_id, moment, signature, counts_from, next_at. Lo que espera cada automatización prendida que empieza «Cuando algo no pasa» (0.93.0, `2027_11_24_930001`) |
| `flow_watch_hits` | flow_id, thing_id, workspace_id, since, entered_at, tries. PK (flow_id, thing_id). Con qué espera entró cada chat o cita: la misma no entra dos veces (0.93.0, `2027_11_24_930002`) |
| `message_conditions` | id, workspace_id, phrase, phrase_key, blocked?, checked_at?, hits, last_hit_at?. Único (workspace_id, phrase_key). Las ideas de «Si el cliente dice…» que usa el negocio y cuántas veces acertaron (0.93.0, `2027_11_24_930201`) |
| `message_condition_reads` | message_id (PK), workspace_id, asked (json), said (json), failed?. Qué se le preguntó a la IA de cada mensaje y dónde está lo que dijo, sin copiar el texto (0.93.0, `2027_11_24_930201`) |
| `flow_runs` | id, workspace_id, flow_id, flow_version_id, contact_id, status (`active`, `waiting`, `completed`, `exited`, `failed`), current_node_id, next_run_at, context (json: datos del disparador), is_holdout, started_at, ended_at, exit_reason. Índices (status, next_run_at) y, desde la 0.89.0, (workspace_id, flow_id, started_at) y (workspace_id, ended_at) |
| `flow_run_steps` | id, run_id, node_id, outcome, details (json), executed_at. Particionada por mes; se purga a los 6 meses |
| `campaigns` | id, workspace_id, name, channel, status (`draft`, `scheduled`, `awaiting_meta`, `preparing` (0.84.0: se está armando la lista), `sending`, `paused`, `sent`, `cancelled`), audience (json: segmentos incluidos, excluidos y reglas), template_id, variants (json A/B), holdout_pct, coupon (json, 0.34.0: reglas del cupón único por persona `{kind, amount, expires_in_days, minimum_amount, prefix}`; null = sin cupón), send_at, send_mode (`now`, `scheduled`, `contact_timezone`, `best_time`), cost_estimate (json), compliance_check (json), stats (json; `coupon {failures, paused_until, paused_at}` mientras la tienda no crea los cupones) |
| `approval_requests` | id (`apq_`), workspace_id, requested_by?, channel (`app`, `email`, `whatsapp`, `panel`), approver_id?, approver_name y approver_contact (cifrados), on_approve (`send`, `notify`), link_hash, sent_at?, expires_at?. Lo que se le pide aprobar a una persona, con un solo enlace para una o varias campañas (0.94.0, `2027_11_25_940201`) |
| `approval_items` | id (`aqi_`), workspace_id, request_id, campaign_id, position, status (`waiting`, `approved`, `changes`, `outdated`, `expired`, `cancelled`), live, fingerprint, seen (json), due_at, remind_at?, reminded_at?, answered_at?, answered_by?, answered_name y comment (cifrados), answered_from, outcome?, outcome_note?, changed (json), closed_at?, previous_id?. Cada campaña de ese pedido, con la copia de lo que esa persona vio (0.94.0, abajo) |
| `templates` | id, workspace_id, channel, name, subject?, preheader?, body_mjml?, body_html?, body_text?, sms_allow_multipart (bool, por defecto `false`: el SMS no pasa de un mensaje; `true`, hasta 2 partes; solo el dueño lo cambia; `2026_12_01_300100`), wa_template_id?, variables (json), wa_next_template_id? y wa_next_variables? (el cambio de una aprobada que Meta está revisando; 0.78.0, `2027_09_28_780704`), category (`marketing`, `utility`, `transactional`) |
| `wa_rates` | country (el mercado de Meta: el país, o `LA` resto de América Latina, `NA` Norteamérica, `ZZ` otros), category (`marketing`, `utility`, `authentication`, `service`), rate_usd, effective_from, source_url. Se actualiza cada trimestre según la tabla de Meta |
| `wa_templates` | id, workspace_id, channel_account_id, name, language, category, status, quality, components (json), form (json, null; el formulario que abre su botón, 0.81.0), meta_template_id, synced_at |
| `channel_accounts` | id, workspace_id, channel (`email`, `whatsapp`, `sms`), provider (`ses`, `smtp`, `meta_cloud`, `zender`, `imagina_whats`, `infobip`, `twilio`), display_name, config (cifrado: tokens, waba_id, phone_number_id, dominio y estado de DKIM), quality_rating?, messaging_limit_tier?, is_default, status |
| `messages` | id, workspace_id, contact_id, channel_account_id, channel, provider, provider_message_id, direction (`out`, `in`), kind (`marketing`, `utility`, `service`, `authentication`, `transactional`), source_type (`flow`, `campaign`, `inbox`, `api`, `system`; en coexistencia de WhatsApp, `business_app` = escrito desde la app del celular e `history` = historial copiado al conectar, sin `sent_at` y con `idempotency_key = wa:{id}`; `other_assistant` = lo contestó otra herramienta conectada al número, sin `sent_at` y con `oa:{id}`, 0.87.0), source_id, template_id?, status (un entrante se guarda como `receiving` y pasa a `received` cuando ya quedó en la bandeja con todos sus pasos: si algo se corta en medio, el reintento del proveedor o `igr:inbox:finish-inbound` lo termina; 0.84.0), cost_estimated, cost_currency, queued_at, quota_at? (0.84.0: el día al que se mudó su cupo de frecuencia cuando salió otro día; null = el de `queued_at`), as_chat (0.94.0, `2027_11_25_940502`: una plantilla que salió como mensaje del chat porque estaba abierto; `kind` no cambia, solo lo que cuesta, que se cuenta como servicio), sent_at, delivered_at, read_at, opened_at, clicked_at, replied_at, failed_reason?, conversation_id?. Se guarda 24 meses (cumplimiento.md §10) y después queda en el archivo agregado `message_archive_daily` (§18) |
| `tracked_links` | code, workspace_id, message_id, contact_id, url, created_at |
| `conversations` | id, workspace_id, contact_id, channel_account_id, status (`open`, `pending`, `closed`), assignee_id?, labels (json), ai_mode (`off`, `assist`, `auto`), window_expires_at, last_inbound_at, last_outbound_at, first_response_seconds? (lo que esperó el cliente a una persona en el ciclo, 0.76.0; null si nadie la esperó), ad_entry_at? (llegó de un anuncio de clic a WhatsApp, 0.45.0), ad_free_until? (hasta cuándo Meta no cobra, 0.45.0), blocked_at?, blocked_by? y blocked_scope? (`provider`, `window`, `here`, `failed`: la persona está bloqueada y hasta dónde llega, 0.80.0; índice con workspace_id) |
| `conversation_messages` | se reutiliza `messages` con `conversation_id`; los adjuntos van en `message_attachments` |
| `chat_incidents` | id (`inc_`), workspace_id, name?, words (json), labels (json), failing, people, usual, threshold, round, started_at, last_at, ended_at?, known_by (json). Un problema por el que escriben varias personas, sin sus mensajes (0.93.0, `2027_11_24_930203`) |
| `chat_incident_chats` | id, workspace_id, incident_id, conversation_id, wrote_at. Qué chats fueron y cuándo escribió cada uno por última vez por eso (0.93.0, `2027_11_24_930203`) |
| `agent_moments` | id (`amo_`), workspace_id, text (280 letras), ends_at, incident_id?, created_by?, removed_at?, removed_by?. Los avisos del momento: lo que el agente sabe hasta cierta hora y después ya no (0.93.0, `2027_11_24_930202`) |
| `quick_replies` | id, workspace_id, shortcut, title, body (puede llevar `{{ contacto.* }}` y `{{ tienda.* }}`), attachment (json: path en el disco privado, name, kind, mime, size; 0.32.0), location (json: lat, lng, name?, address?; 0.32.0), steps (json, null: lo que hace con el chat, en el orden en que corre —`{type: labels, add, remove}`, `{type: stage, pipeline, stage}`, `{type: assign, user \| team}`, `{type: snooze, preset}`, `{type: close}`—, con identificadores públicos; `Support\QuickReplySteps`, 0.88.0, migración `2027_11_19_880101`). Con `steps`, `body` puede ir vacío |
| `calls` | id, workspace_id, channel_account_id, conversation_id?, contact_id?, provider_call_id (único con `channel_account_id`), direction (`in`, `out`), status (`ringing`, `answered`, `completed`, `missed`, `rejected`, `failed`), answered_by? (usuario), rejected_by? (usuario; null si la rechazó el hub por la regla), started_at, answered_at?, ended_at?, duration_seconds?, cost_minor? y currency? (solo las salientes: el costo real de Meta, si llega), placed_by? (usuario que llamó), purpose? (`service` | `sales`) y country? (país del número llamado; los tres solo en las salientes, 0.36.0), end_reason? (`no_one_available`, `out_of_hours`, `timeout`, `rejected`, `customer`, `agent`, `failed`), timestamps. Índices (`workspace_id`, `started_at`), (`workspace_id`, `status`), (`conversation_id`, `started_at`) y `contact_id`. Llamadas de WhatsApp por la API oficial (0.35.0, migración `2027_01_11_350100_create_calls_table`, `docs/diseno/llamadas-whatsapp.md` §4): **sin audio ni texto de la llamada**, y el SDP nunca se guarda aquí (la oferta va cifrada a la caché hasta 2 minutos). Exportar, borrar y unir contactos las incluyen; se purgan a los 730 días, como los mensajes. Lo que se activó en cada número va en `channel_accounts.config.calling` (`enabled`, `callback_permission`, `show_icon`, `synced_at`, `hours_fingerprint`, `last_error`) |
| `call_permissions` | id, workspace_id, channel_account_id, contact_id, status (`granted`, `denied`, `none`), kind? (`temporary`, `permanent`), source? (`callback`: su llamada lo dio; `request`: aceptó «¿Te podemos llamar?»; `profile`: lo dio desde el perfil del negocio), granted_at?, expires_at? (null en el permanente), unanswered_streak (llamadas del negocio seguidas sin contestar; 4 lo quitan), ended_reason? (`customer`, `unanswered`, `meta`), timestamps. Único (`channel_account_id`, `contact_id`); índice (`workspace_id`, `contact_id`). El permiso para llamar por WhatsApp (0.36.0, migración `2027_01_18_360100_create_call_permissions_tables`, `docs/diseno/llamadas-whatsapp.md` §3.2 y §4): **sin datos personales en claro**, solo IDs, fechas y estados. Exportar, borrar y unir contactos lo incluyen |
| `call_permission_requests` | id, workspace_id, channel_account_id, contact_id, conversation_id?, requested_by? (usuario; la IA nunca lo pide), via (`interactive`, `template`), message_id? (el ID público `msg_…`), sent_at, response? (`accepted`, `rejected`), responded_at?, timestamps. Índices (`channel_account_id`, `contact_id`, `sent_at`), (`workspace_id`, `sent_at`) y `contact_id`. Cada «¿Te podemos llamar?» (0.36.0), para los topes de Meta (1 cada 24 h y 2 cada 7 días por persona) y la historia del chat. Exportar, borrar, unir contactos y la purga a los 730 días lo incluyen |

## 6. Captación, fidelización y reseñas

| Tabla | Columnas clave |
|---|---|
| `onsite_widgets` | id, workspace_id, site_id?, kind (`popup`, `embedded_form`, `bar`, `spin_wheel`, `quiz`, `wa_widget`, `banner`, `recommendations`, `reviews`, `loyalty_launcher`), status, targeting (json), design (json), content (json), variants (json), consent_config (json), stats (json) |
| `quizzes` | id, workspace_id, widget_id, questions (json con lógica), outcomes (json → reglas de productos y atributos que se guardan) |
| `survey_definitions` | id, workspace_id, kind (`hdyhau`, `nps`, `csat`, `custom`), questions (json), trigger (json) |
| `survey_responses` | id, workspace_id, survey_id, contact_id, order_id?, answers (json), score?, created_at |
| `loyalty_programs` | id, workspace_id, status, currency_name («Puntos Pintor»), currency_singular (nullable, 0.59.0: «Punto Pintor»; null = el que sugiere `PointsName`), earn_rules (json), redeem_rules (json), expiry_policy (json), pending_days (días antes de confirmar los puntos), storefront (json: botón de recompensas en la tienda, 0.30.0) |
| `loyalty_tiers` | id, program_id, name, rank, threshold_type (`spend_12m`, `points_12m`, `orders_12m`), threshold, benefits (json) |
| `loyalty_ledger` | id, workspace_id, contact_id, kind (`points`, `wallet`), delta, balance_after, status (`pending`, `confirmed`, `reversed`, `expired`), reason, ref_type, ref_id, expires_at?, created_at. **Solo inserción** |
| `referral_programs` | id, workspace_id, referrer_reward (json), friend_reward (json), rules (json: compra mínima, límites, antifraude) |
| `referrals` | id, workspace_id, referrer_contact_id, code, friend_contact_id?, status (`clicked`, `signed_up`, `ordered`, `qualified`, `rewarded`, `rejected`), order_id?, fraud_signals (json) |
| `affiliates` | id, workspace_id, contact_id?, name, kind (`influencer`, `affiliate`, `partner`), coupon_codes (json), link_code, commission (json), payout_info (cifrado), status |
| `affiliate_conversions` | id, affiliate_id, order_id, amount_ws, commission_ws, status (`pending`, `approved`, `paid`, `void`) |
| `reviews` | id, workspace_id, site_id, product_id?, contact_id?, order_id?, rating, title?, body, media (json), status (`pending`, `published`, `rejected`), verified_buyer, source (`request`, `widget`, `import`, `woocommerce`), external_review_id?, owner_reply?, ai_flags (json), created_at |
| `review_requests` | id, workspace_id, order_id, contact_id, channel, status, sent_at, completed_at? |
| `product_watches` | id, workspace_id, contact_id, product_id, kind (`back_in_stock`, `price_drop`), threshold?, status (`active`, `notified`, `cancelled`), notified_at? |

## 7. Medición, anuncios e integraciones

| Tabla | Columnas clave |
|---|---|
| `ad_destinations` | id, workspace_id, platform (`meta`, `google`, `tiktok`, `pinterest`), config (cifrado: pixel o dataset id, tokens, cuenta de Data Manager, ids de conversión), events_enabled (json), status, last_error? |
| `ad_spend_daily` | workspace_id, platform, date, campaign_id, campaign_name, adset_id?, ad_id?, ad_name? (0.29.0), spend, currency, impressions, clicks |
| `ad_chat_arrivals` (0.29.0) | id, workspace_id, contact_id, conversation_id?, message_id (único), channel (`whatsapp`, `messenger`, `instagram`), platform (`meta`), source_type? (`ad`, `post`…), ad_id?, has_click_id, arrived_at; índices (workspace_id, arrived_at) y (workspace_id, contact_id, arrived_at). Un chat que llegó de un anuncio; la fusión lo pasa al ganador y el borrado de datos lo borra |
| `audience_syncs` | id, workspace_id, segment_id, platform, external_audience_id, status, last_synced_at, uploaded, matched? |
| `integrations` | id, workspace_id, kind (`imagina_base`, `imagina_crm`, `imagina_search`, `imagina_reports`, `google_calendar`, `clarity`, `webhook`), config (cifrado), status |
| `webhook_subscriptions` | id, workspace_id, url, events (json), secret (cifrado), status |

## 8. Servicios

| Tabla | Columnas clave |
|---|---|
| `lead_pipelines` | id, workspace_id, stages (json), stage_rules (json, 0.46.0), intake (json, 0.78.0: `{services, origins}` de los leads nuevos que recibe) |
| `leads` | id, workspace_id, contact_id, stage, value_ws?, owner_id?, source (json), score, last_activity_at, won_at?, lost_at?, lost_reason?, qualified_conversion_at? (0.46.0); desde la 0.92.0, lost_reason_key?, lost_reason_batch?, status_line? y proposals? (abajo), e imported_at? e import_id? («Traer mi embudo») |
| `booking_services` | id, workspace_id, name, duration_min, buffer_min, price?, location (`onsite`, `online`), staff_ids (json) |
| `booking_availability` | id, workspace_id, staff_id?, weekday, start_time, end_time, exceptions (json), dates_only (0.84.0) |
| `appointments` | id, workspace_id, contact_id, service_id, staff_id?, starts_at, ends_at, status, external_calendar_event_id?, calendar_start_at? (la hora que el hub dejó en ese evento, 0.80.0), calendar_change? (json: la persona movió o borró el evento y falta decidir), reminders (json) |

## 9. Inteligencia, uso y privacidad

| Tabla | Columnas clave |
|---|---|
| `insights` | id, workspace_id, detector_key, severity (`info`, `opportunity`, `warning`, `critical`), title, facts (json), estimated_impact_ws?, impact_assumptions (json), recommended_action (json), status (`new`, `seen`, `actioned`, `dismissed`, `expired`), period_start, period_end, created_at |
| `ai_reports` | id, workspace_id, kind (`weekly`, `monthly`), facts (json), body_markdown, model, tokens_in, tokens_out, validation (json), delivered_at |
| `ai_usage` | workspace_id, date, feature, model, source, tokens_in, tokens_out, cost_usd |
| `ai_provider_keys` | workspace_id, provider, secret (cifrada), hint, models, status, last_error, `alert_state` (`código\|modelo` del problema ya avisado; null: nada pendiente) y `alert_sent_at` (0.77.0, `2027_09_21_770401`) |
| `ai_usage_users` | workspace_id, date, user_id, feature, requests, tokens_in, tokens_out, cache_read, cache_write, cost_usd |
| `prediction_runs` | id, workspace_id, model (`edno`, `churn`, `clv`, `affinity`), trained_at, metrics (json: precisión contra el periodo de reserva), params (json), status |
| `usage_counters` | workspace_id, period (YYYY-MM), contacts, orders, events, emails, wa_marketing, wa_utility, wa_service, sms, ai_tokens |
| `data_requests` | id, workspace_id, contact_id?, kind (`access`, `rectify`, `delete`, `revoke`), requester (cifrado), status (`pending`, `erasing`, `completed`), due_at, completed_at, evidence (json), `erase_pending` (cifrado: a quién falta borrar en ClickHouse mientras está en `erasing`; 0.84.0, `2027_11_09_840501`) |

---

## 10. ClickHouse

```sql
-- Eventos crudos. Una fila por evento.
CREATE TABLE events (
  workspace_id   UInt32,                 -- id numérico interno del workspace (mapa en MariaDB)
  site_id        UInt32,
  event_id       UUID,
  event          LowCardinality(String),
  occurred_at    DateTime64(3, 'UTC'),
  received_at    DateTime64(3, 'UTC'),
  source_type    LowCardinality(String),
  anonymous_id   String,
  session_id     String,
  contact_id     String,                 -- '' si no se conocía al recibirlo
  page_type      LowCardinality(String),
  path           String,
  referrer_host  LowCardinality(String),
  channel        LowCardinality(String), -- agrupación de canal (inteligencia.md §2)
  utm_source     LowCardinality(String),
  utm_medium     LowCardinality(String),
  utm_campaign   String,
  click_id_kind  LowCardinality(String),
  device_type    LowCardinality(String),
  os             LowCardinality(String),
  browser        LowCardinality(String),
  country        LowCardinality(String),
  region         LowCardinality(String),
  city           LowCardinality(String),
  product_id     String,
  order_id       String,
  revenue        Decimal(18,2),
  currency       LowCardinality(String),
  properties     JSON                    -- tipo JSON nativo (ClickHouse ≥ 25.x)
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(occurred_at)
ORDER BY (workspace_id, event, occurred_at, event_id)
TTL toDateTime(occurred_at) + INTERVAL 25 MONTH DELETE WHERE event IN ('page.viewed','page.engaged');

-- Mapa de identidad (anónimo → contacto), para atribuir eventos pasados sin reescribirlos.
CREATE TABLE identity_map (
  workspace_id UInt32, anonymous_id String, contact_id String, linked_at DateTime64(3,'UTC')
) ENGINE = ReplacingMergeTree(linked_at) ORDER BY (workspace_id, anonymous_id);
-- Se expone como DICTIONARY para resolver contact_id en las consultas: dictGet(...)

-- Sesiones (job cada 10 min sobre las sesiones cerradas, más de 30 min sin actividad).
CREATE TABLE sessions (
  workspace_id UInt32, site_id UInt32, session_id String, anonymous_id String, contact_id String,
  started_at DateTime64(3,'UTC'), ended_at DateTime64(3,'UTC'), pageviews UInt16,
  landing_path String, exit_path String, channel LowCardinality(String),
  utm_source LowCardinality(String), utm_medium LowCardinality(String), utm_campaign String,
  device_type LowCardinality(String), city LowCardinality(String),
  viewed_product UInt8, added_to_cart UInt8, started_checkout UInt8, purchased UInt8,
  revenue Decimal(18,2)
) ENGINE = ReplacingMergeTree(ended_at) PARTITION BY toYYYYMM(started_at)
  ORDER BY (workspace_id, started_at, session_id);

-- KPIs diarios precalculados (vista materializada + recálculo nocturno de los últimos 3 días).
CREATE TABLE kpi_daily (
  workspace_id UInt32, date Date, channel LowCardinality(String), device_type LowCardinality(String),
  sessions UInt32, users UInt32, product_views UInt32, add_to_carts UInt32, checkouts UInt32,
  orders UInt32, revenue Decimal(18,2), new_customers UInt32, returning_customers UInt32
) ENGINE = SummingMergeTree() ORDER BY (workspace_id, date, channel, device_type);

-- Historial de entregas a plataformas de anuncios. (El archivo de mensajes viejos quedó en MariaDB, agregado por
-- día: `message_archive_daily`, §18.)
CREATE TABLE conversion_deliveries (
  workspace_id UInt32, event_id UUID, platform LowCardinality(String), status LowCardinality(String),
  http_status UInt16, error String, match_keys Array(LowCardinality(String)), attempts UInt8,
  delivered_at DateTime64(3,'UTC')
) ENGINE = MergeTree PARTITION BY toYYYYMM(delivered_at) ORDER BY (workspace_id, delivered_at);
```

`conversion_deliveries` suma (migración `0201`): `destination_id`, `target` (endpoint), `conversion` (evento estándar de la plataforma), `source_event`, `error_code`, `final` (1 = resultado definitivo) y `test` (1 = modo de prueba). Desde la 0.80.0 `status` también es `processing` (Google la recibió y no ha dicho si la cuenta) y `not_counted` (no encontró un clic de un anuncio). `events` tiene índices bloom en `contact_id` y `anonymous_id` (migración `0006`) para el perfil 360.

**Reglas para ClickHouse**
- Toda consulta pasa por `App\Analytics\Ch::forWorkspace($ws)`, que inyecta `workspace_id` y no permite consultas sin él.
- Las inserciones usan `async_insert=1, wait_for_async_insert=1` o lotes desde el worker (cada 1 s o cada 5.000 filas).
- Para borrar a un contacto (habeas data) se usa `DELETE FROM events WHERE workspace_id = ? AND (contact_id = ? OR anonymous_id IN (...))` (lightweight delete) y se registra en `data_requests`.

---

## 11. Columnas agregadas al implementar la Fase 1

Se agregaron en `2026_11_19_000100_create_phase1_tables` junto con las tablas de §2, §3, §5, §6, §7 y §9:

| Tabla | Columna | Para qué |
|---|---|---|
| `contacts` | `rfm_computed_at` | cuándo se calculó el RFM (el job nocturno lo actualiza) |
| `custom_attribute_defs` | `is_sensitive` | un atributo sensible no se usa en segmentos de marketing (`cumplimiento.md` §2) |
| `legal_texts` | `channel` | el texto de consentimiento es por canal (WhatsApp, correo) |
| `segments` | `system_key`, `channel_counts`, `created_by`, `deleted_at` | segmentos de la biblioteca, conteo por canal disponible y borrado lógico |
| `ad_destinations` | `name`, `mode` (`server_only`, `with_pixel`, `full`), `test_event_code`, `last_delivered_at` | modos de M06 y modo de prueba de Meta |
| `ad_destinations` | `spend_account`, `spend_from`, `spend_through`, `spend_tried_at`, `spend_filled_at`, `spend_error` | qué días de gasto ya se trajeron de esa cuenta publicitaria y si los 90 días de historia terminaron (0.75.0, `2027_09_07_750500`); sin cubrir el periodo no hay retorno |
| `ad_destinations` | `deliveries` (json) | lo último de cada envío, `{envío: {delivered_at, error, error_at}}` (0.77.0, `2027_09_21_770500`), y desde la 0.80.0 `sent_at` (Google la recibió) y `rejected` (el error es un rechazo de Google después de recibirla); `last_error` sigue siendo el resumen: el error de un envío o, si no hay, el del gasto |
| `workspaces.settings` | `measurement.whatsapp_ads` (bool, opcional) | el interruptor de los avisos a Meta de los chats de anuncios de WhatsApp (0.75.0); sin valor sigue a los destinos de Meta |
| `insights` | `fingerprint`, `dismissed_at` | no repetir un hallazgo descartado durante 30 días salvo que empeore (`inteligencia.md` §5) |
| `report_deliveries` (nueva) | id, workspace_id, kind (`weekly`, `monthly`), period_start, period_end, facts, recipients, delivered_at | registro de los informes enviados al dueño (M05) |

## 12. Tablas y columnas de la Fase 2

Migración `2026_11_20_000100_create_phase2_tables`. Diferencias con §3 a §5, con su motivo:
- `carts`: `order_id` (el pedido que lo cerró, convertido o recuperado) además de `recovered_order_id` (solo si se recuperó tras abandonarse), `items_count` y `subtotal_ws` (moneda del espacio de trabajo, para sumar entre sitios), y `restored_from_id`: el enlace de restauración arma un carrito nuevo en el sitio (otro `cart_token`) y esta columna lo une al abandonado, que queda recuperado cuando llega el pedido.
- `coupons_issued`: `rules` (mínimo, productos, categorías, uso individual; desde la 0.84.0 también `description` y `any_email`, para volver a pedirlo con los mismos datos), `redeemed_at` y `last_error`; estado `pending` mientras el sitio lo crea (`FinishCoupon` insiste en la cola hasta tres días) y `failed` si no pudo.
- `channel_accounts`: `identity` (dominio o número visible, no secreto), `last_error` y `risk_accepted_at`/`risk_accepted_by` (Zender e Imagina Whats: el `owner` aceptó el aviso de riesgo, cumplimiento.md §5.2; Imagina Whats guarda en `config` la clave de API, el número elegido `wa_account_id` y el `webhook_id` y `webhook_secret` de su webhook). En coexistencia, `config` guarda además `synced` y `sync_requests` (la copia pedida a Meta y su `request_id`), `history` (fase, `progress`, mensajes copiados y `declined`) y `contacts` (creados y actualizados desde la libreta). `alert_state`/`alert_sent_at` (lote 4): `disconnected` cuando Meta sacó el número y ya se avisó, `reconnecting` cuando lleva horas sin volver (0.75.0). `status`: `pending`, `active`, `reconnecting` (0.75.0: Meta lo pasa a otro celular; recibe y los envíos esperan; `config.reconnect` guarda desde cuándo), `paused` (recibe, no envía), `error` o `disconnected` (no recibe ni envía). Al desconectar se borran las credenciales y quedan los ajustes y los identificadores (`ChannelAccount::configToKeep()`), para reactivar la misma fila al volver a conectar (0.77.0).
  - Salud del canal (0.77.0, `2027_09_21_770201`): `send_failures` (fallas seguidas de la cuenta), `problem` y `problem_since` (código de `ChannelFault`; null: envía bien), `restriction` (json: qué prohibió Meta y hasta cuándo) e `inbound_synced_at` (hasta cuándo se trajo lo recibido por Imagina Whats).
- `platform_alerts` (0.77.0, `2027_09_21_770202`; de la plataforma, sin `workspace_id`): un problema abierto por fila: `key` (`backups`, `horizon`, `queues`; desde la 0.84.0 también `scheduler`, `clickhouse`, `ingest` y `tasks`), `reason`, `since`, `notified_at` (ya salió el correo) y `tried_at`. Se borra al resolverse.
- `platform_task_failures` (0.84.0, `2027_11_09_840601`; de la plataforma, la escribe `TaskFailures`): una tarea programada que falla, entera (`workspace_id` vacío) o en un negocio: `task`, `label` (qué hace, en palabras), `failures` (vueltas seguidas), `since`, `last_at`, `error` (la clase y la línea, nunca el mensaje: puede traer datos de personas) y `notified_at`. Única por tarea y negocio; se borra cuando la tarea sale bien.
- `channel_account_merges` (prefijo `cam`, 0.77.0, `2027_09_21_770101`): cada unión de una conexión que quedó partida al reconectar: la que queda, la que sobra y qué filas pasaron, para deshacerla. `Messaging\Actions\JoinSplitAccounts` tiene **la** lista de qué pasa con cada tabla que apunta a una cuenta: una nueva entra ahí.
- `templates`: `editor_state` (el proyecto de GrapesJS para volver a editar), `library_key`, `status` y `created_by`.
- `wa_templates`: `rejected_reason`.
- `messages`: `flow_id` y `campaign_id` (para la atribución sin unir con `source_id`), `idempotency_key` única por espacio de trabajo (un reintento nunca reenvía), índice (`workspace_id`, `campaign_id`, `status`) para pausar y contar lo que espera de una campaña (`2027_09_07_750201`, 0.75.0), `policy_reason` y `deferred_until` (lo que dijo SendPolicy), `error_code` y `payload` cifrado (asunto y vista previa para auditoría). **Sin partición mensual por ahora**: MariaDB exige la clave de partición en cada clave única y aquí son ULID; la purga a los 24 meses la hace `igr:retention:purge` (§18).
- `flow_runs`: `trigger_key` única por flujo (el mismo evento nunca crea dos runs) y `waiting_for` (el evento que espera un nodo «esperar hasta»). `context.site_id` (0.84.0) es la tienda del evento: el número de un pedido o de un producto es de su tienda, y con dos conectadas puede repetirse.
- `flow_run_steps`: `attempt` (intento lógico) en la clave única (run_id, node_id, attempt). Sin partición mensual, por el mismo motivo que `messages`.
- `flows`: `exclusions`, `holdout_pct`, `test_recipients` y `activated_at` como columnas propias en lugar de dentro de `trigger`.
- `campaigns`: `ab_config`, `winner_variant`, `started_at` y `finished_at`. Desde la 0.77.0, `channel_account_id` (char 26, null = automático): el número de WhatsApp elegido para la campaña; migración `2027_09_21_770301_add_channel_account_to_campaigns`. Desde la 0.78.0, `send_until` («No enviar después de…») y `daily_cap` (personas por día); migración `2027_09_28_780701_add_limits_to_campaigns`. En una automatización va en la configuración del paso (`flow_versions.graph`). Desde la 0.93.0, `pace` (json, null = sale de una vez): `{size, every, hours, pause_at, resume_at}`, con `hours` en `legal`, `team` o `{from, to}` y `pause_at` null en tandas fijas; y `pace_state` (json), en qué va: `batch {n, at}`, `waiting {since, chats}`, `ignore {at, by}`, `trial {accepted_at, by}`, `pauses {count, last}` y `told {chats}`; migración `2027_11_24_930301_add_pace_to_campaigns`. Desde la 0.94.0, `coupon_need` (json, null = el cupón va para todas las personas): `{share, min_orders, days, template_id, later, wait {since, code, message, told}}`, la regla de quién compra sin descuento, el mensaje sin cupón de esas personas y, si Meta todavía no lo aprueba, en qué va la espera; migración `2027_11_25_940501_add_coupon_need_to_campaigns`.
- Nuevas:
  - `campaign_recipients`: un destinatario por campaña, con variante, grupo de control, estado y mensaje. Sirve para el envío por lotes, la idempotencia y el incremento. Desde la 0.34.0 (revisión de módulos M13), `coupon_id` (char 26: el cupón de `coupons_issued` de esa persona, guardado antes de enviar para no crear dos) y `coupon_attempts` (cuántas veces la tienda no lo creó; con 4 el destinatario queda `failed` con `coupon_failed`); migración `2027_01_04_340101_add_coupon_to_campaigns`. Desde la 0.78.0, `attempts`: cuántas veces falló algo inesperado al preparar su mensaje (con 3 queda `failed` con `dispatch_error`). Desde la 0.94.0, `coupon_group` (varchar 8, null = la campaña no reparte el cupón): `plain`, le toca el mensaje sin cupón, o `coupon`; se decide al armar la lista y no cambia aunque la persona compre después.
  - `contact_preferences`: la frecuencia del centro de preferencias (y los temas que se eligieron hasta la 0.77.0; ya no se preguntan).
  - `holiday_overrides`: excepciones de festivos que edita el admin de la plataforma en Plataforma → Ajustes → Festivos (cumplimiento.md §4.2).
  - `conversations`: se adelanta de la Fase 4 porque la ventana de 24 h de WhatsApp la necesita SendPolicy.
- `send_deferral_days` (`2027_01_04_340100`, 0.34.0, revisión de módulos M10, modulos.md M20): id, workspace_id, day (el día en la zona del negocio), reason (`outside_hours`, `sunday`, `holiday`, `frequency_day`, `frequency_week`, `frequency_channel_week`, `frequency_preference` o `account_cap`), n; única (`workspace_id`, `day`, `reason`). Cuenta cada aplazamiento del despachador y de `SendMessageJob` (sin las pruebas) para «Lo que se aplazó esta semana» de Reglas de envío: el mensaje aplazado por SendPolicy no crea fila en `messages` y el paso de una automatización se sobrescribe al reintentar, así que sin este conteo no queda historia. Sin datos de personas; se purga a los 180 días (`igr:retention:purge`).

## 13. Tablas y columnas de la Fase 3

La base es la migración `2026_11_21_000100_create_phase3_tables`; cada módulo agrega lo suyo en su rango (`1xxxxx` captación, `2xxxxx` fidelización, `3xxxxx` referidos, `4xxxxx` reseñas, `5xxxxx` comercio en el sitio y audiencias). Diferencias con §6 y §7, con su motivo:

**Captación (M12)**
- `onsite_widgets`: `name`, `priority`, `coupon_config` (el regalo del widget, o los premios de la ruleta con sus probabilidades, que nunca llegan al navegador), `starts_at`/`ends_at` y `created_by`. `site_id` es opcional: sin sitio, el widget aplica a todos los del espacio de trabajo.
- `widget_captures` (nueva): quién dejó sus datos en qué widget y variante, con el cupón y las respuestas del quiz. Sirve para las estadísticas, el «un cupón por persona» y la atribución de captación (hub/CLAUDE.md §9, paso 4). `was_known` separa a quien ya era contacto. `updated_at` (`2026_11_21_100100`) es el último paso o reenvío; `captured_at` queda como la primera captura.
- `orders.attributed_widget_id` y `attributed_widget_variant` (`2026_11_21_100100`): el widget y la variante del paso 4 de la atribución; los leen las estadísticas del widget.
- `widget_captures.via` (`2026_12_25_510100`, 0.30.0): por dónde dejó sus datos, `form` o `whatsapp` («Recíbelo por WhatsApp»); null en las capturas de antes (formulario). Las estadísticas del widget cuentan `whatsapp` aparte.
- `widget_wa_claims` (`2026_12_25_510100`, 0.30.0, modulos.md M12): id, workspace_id, widget_id, site_id, variant?, code (`W` + 7, el de «(ref: …)»; único por (workspace_id, code)), anonymous_id?, page_url? (solo http(s), hasta 500), referral_code?, status (`pending`, `delivered`, `already` —ya tenía el cupón—, `failed` —no se pudo generar— o `expired` —el widget ya no está—), contact_id?, message_id? (el mensaje que llegó), coupon_id?, consent_asked_at?, consent_granted_at?, claimed_at?, created_at. Índices (workspace_id, widget_id, created_at) y (workspace_id, contact_id). Un toque a «Recíbelo por WhatsApp»; la supresión los borra (también los del navegador que aún no escribió) y el acceso los exporta.
- `orders.attributed_reco_kind` (string 32) y `attributed_banner_id` (char 26, índice `orders_attributed_banner` con `workspace_id`) (`2026_12_24_330100`, 0.30.0): el tipo de recomendación y el banner de la tienda que la persona tocó antes de comprar (paso 5 de la atribución, hub/CLAUDE.md §9); `MoneyGenerated` los cuenta al final del orden.

**Fidelización (M13)**
- `loyalty_programs`: uno por espacio de trabajo, con `wallet_rules` (cashback y vencimiento del saldo). Desde la 0.30.0 (W6), `storefront` (json, nulo = lo de fábrica): `{launcher: bool, position: left|right}`, el botón flotante de recompensas en la tienda (`Loyalty\Support\Storefront`).
- `loyalty_tiers`: `wc_role`, el rol de WooCommerce del nivel para los precios VIP con el comando `customer.set_tier`.
- `loyalty_rewards`: el catálogo de canje (cupón fijo o porcentual, envío gratis, producto gratis o saldo) con su costo en puntos.
- `loyalty_ledger`:
  - Solo inserción: confirmar, revertir o vencer agrega una entrada nueva enlazada con `parent_id`.
  - `delta` y `balance_after` son decimales para servir a puntos (enteros) y a billetera (dinero, con `currency`).
  - `idempotency_key` es única: nunca se acredita dos veces lo mismo.
- `loyalty_settlements` (nueva, `2026_11_21_200100`): cuándo se confirman los puntos pendientes de una referencia (pedido completado + días de devolución). Como el libro es solo de inserción, la fecha prevista vive aquí y un job la revisa cada 15 minutos.
- `contacts.points_expiring` y `points_expiring_at` (`2026_11_21_200100`): cuántos puntos vencen y cuándo es el próximo vencimiento. Los usa el disparador por fecha del flujo 15 «Puntos por vencer».

**Referidos y afiliados (M14)**
- `referral_programs`: uno por espacio de trabajo, con `share_text`.
- `referrals`:
  - `friend_coupon_id`, `reward_ledger_id` y `review_status` (revisión manual de los sospechosos).
  - Único (workspace_id, friend_contact_id): una persona solo puede ser referida una vez.
  - `2026_11_21_300100`: `site_id`, `ordered_at`, `order_amount_ws`, `qualifies_at` (pedido completado + días de devolución), `rewarded_at`, `reward` y `reward_cost_ws` (la recompensa entregada y su costo) y `rejected_reason`.
- `affiliates`: `email` cifrado con índice ciego, para el enlace mágico del panel del creador; `material`, y `portal_nonce`/`portal_sent_at` (`2026_11_21_300100`: cambiar el nonce invalida los enlaces anteriores).
- `affiliate_conversions`: `via` (cupón o enlace), `approved_at` y `paid_at`; `qualifies_at` y `void_reason` (`2026_11_21_300100`); `held_at` (`2027_09_28_780201`): `pending` de un pedido viejo que espera la aprobación del negocio (en `referrals`, `review_status = held`).
- `contacts.referral_code`: único por espacio de trabajo (`2026_11_21_300100`). Se crea la primera vez que se pide.
- `referral_fingerprints` (nueva, `2026_11_21_300100`): HMAC (con la clave del índice ciego) de la IP y del destinatario de envío de quienes refieren, para las señales de fraude. Nunca guarda el dato en claro.

**Reseñas y NPS (M15)**
- `reviews`:
  - `product_id` es el interno y `external_product_id` el de la tienda (null = reseña de la tienda).
  - `author_name` es lo que se publica (nombre e inicial).
  - Columnas de moderación y respuesta; `media` con la ruta, la URL, el tipo y la miniatura.
  - `2026_11_21_400100`: `request_id`, `published_at`, `reject_reason`, `external_reply_id`, `sync_status`/`sync_error` (la publicación en WooCommerce) e `import_key` (CSV y Judge.me no se duplican).
- `review_requests`: `scheduled_for` y `message_id`, único por pedido; `site_id`, `kind` (clase legal del mensaje: marketing por defecto, cumplimiento.md §4.1), `skip_reason`, `attempts` y `expires_at` (`2026_11_21_400100`).
- `product_review_summaries` (nueva, 0.34.0, W10, `2027_01_04_340201`): «Lo que dicen los clientes» de un producto, uno por (`site_id`, `external_product_id`): `summary` (texto), `positives` y `negatives` (JSON, hasta 3 cada uno), `reviews_count`, `average`, `fingerprint` (cuántas publicadas y cuándo cambió la última: si no cambia, no se vuelve a llamar a la IA) y `generated_at`. Lo escribe `RefreshProductReviewSummaries`; la ficha lo lee sin llamar a la IA.
- `products.gtin` (0.56.0, `2027_06_01_560100`): string 14, null; el GTIN, UPC, EAN o ISBN del producto (solo dígitos, de 8 a 14; eventos.md v15) para el feed de reseñas de Google Shopping. El feed vive en `workspaces.settings.reviews.google_feed` (`enabled`, `token` `grf_…`).
- `product_questions` (nueva, 0.56.0, `2027_06_01_560110`, prefijo `pq_`, `BelongsToWorkspace`): las preguntas de la ficha de un producto. `site_id`, `product_id` (el `products.id` del hub), `question` (300), `answer` (1.000, null en un borrador), `status` (`draft`, `published`, `hidden`), `position`, `source` (`chat`, `manual`), `conversation_id` y `message_id` (null; de qué chat salió), `created_by` y fechas. Índices (`workspace_id`, `product_id`, `status`, `position`), (`workspace_id`, `status`, `updated_at`) y (`workspace_id`, `conversation_id`). Sin datos personales: borrar el contacto deja la pregunta y pone en null `conversation_id` y `message_id`.
- `survey_requests` (nueva, `2026_11_21_400100`): los envíos de NPS y CSAT por pedido o, desde la 0.78.0 (`2027_09_28_780603`), por cita cumplida (`appointment_id`) o lead ganado (`lead_id`), uno por encuesta y cada uno.
- `survey_responses.comment` (`2026_11_21_400100`): el comentario libre del NPS, cifrado porque puede tener datos personales.

**Comercio en el sitio y audiencias (M16 y M06)**
- `product_watches`: `site_id`, `external_product_id`, `channel` y `message_id`; `price_at_subscribe`, `notified_price`, `next_attempt_at`, `attempts` y `last_reason` (`2026_11_21_500100`: un aviso aplazado por la política de envío se reintenta a la hora que esta indica).
- `product_associations` (nueva): las reglas de «comprados juntos» (soporte, confianza y *lift*), que calcula un job nocturno.
- `products.purchases_7d`, `purchases_90d`, `trend_score` y `stats_computed_at` (`2026_11_21_500100`): ventas por ventana y tendencia para las recomendaciones (`views_30d` y `purchases_30d` ya existían y ahora se llenan).
- `commerce_settings` (nueva, `2026_11_21_500100`): ajustes de recomendaciones y avisos por espacio de trabajo.
- `onsite_banners` (nueva, `2026_11_21_500100`): banners por audiencia (segmento, puntos, carrito pendiente, en riesgo). No van en `onsite_widgets` porque se resuelven por visitante en `/banner`, sin caché; `text` puede usar nombre y puntos solo con token, `text_public` nunca.
- `audience_syncs` y `audience_members` (nuevas): la sincronización de un segmento con un destino de anuncios y el último conjunto enviado, para mandar solo las altas y bajas. `2026_11_21_500100`: `purpose` (público, exclusión o semilla de similares), `last_added`, `last_removed`, `skipped_no_consent`, `last_attempt_at` y `created_by` en las sincronizaciones; `identifiers` (los hashes enviados, cifrados) en los miembros, para sacar a alguien aunque cambie o se borre su perfil. `2027_10_12_800301` (0.80.0): `platform_account` (la cuenta de anuncios donde vive la lista), `match_rate` (% que reconoció Google) y `match_checked_at`.

**Supresión (cumplimiento.md §9):** al borrar un contacto se borran sus mensajes, conversaciones, recorridos de flujos, destinatarios de campañas, preferencias, libro de puntos, referidos, huellas, solicitudes de reseña y NPS, avisos y capturas; se desvinculan los carritos, cupones, afiliados y reseñas publicadas (sin nombre del autor), y sale de las audiencias con los hashes guardados.

## 14. Tablas y columnas de la Fase 4

La base es la migración `2026_11_22_000100_create_phase4_tables`; cada módulo agrega lo suyo en su rango (`1xxxxx` predicciones, `2xxxxx` hallazgos, `3xxxxx` analista y «Pregúntale», `4xxxxx` copiloto y contenido, `5xxxxx` bandeja, `6xxxxx` agente de ventas). Diferencias con §1 y §5, con su motivo:

**IA**
- `ai_usage`: además de tokens y costo, `requests`, `cache_read` y `cache_write` (la caché de prompts cambia el costo). Clave (workspace_id, date, feature, model, source); `source` es `platform` (lo paga la plataforma y cuenta en el cupo del plan) u `own` (con la clave del negocio, 0.70.0).
  Desde la 0.71.0 lleva `provider` (16: `anthropic`, `openai`, `gemini`, `openrouter`; lo de la plataforma siempre `anthropic`) y la clave pasa a (workspace_id, date, feature, model, source, provider).
- `ai_model_prices` (0.71.0, sin `workspace_id`: es una lista pública): `provider`, `model` (160; único con el proveedor), `input`, `output` y `cache_read` (USD por millón de tokens, `decimal(14,6)`, el último puede ser nulo), `source` (`openrouter`) y `synced_at`. Los precios propios de cada negocio van en `workspaces.settings.ai.prices`.
- `ai_reports`: `period_start`/`period_end` (único por espacio de trabajo, tipo e inicio del periodo), `actions` (las 3 acciones con su botón), `source` (`ai` o `fallback`: el texto sin IA cuando la validación numérica falla dos veces).
- `ai_drafts` (nueva): las propuestas del copiloto (campaña o flujo) y del contenido, que siempre esperan aprobación humana; `applied_type`/`applied_id` enlazan con lo que se creó.
- `ask_data_queries` (nueva): cada pregunta de «Pregúntale a tus datos» con la consulta estructurada que armó el modelo, la respuesta y si se guardó como segmento o en el tablero. Desde la 0.3.0 también las del asistente «Pregúntale a la IA», con `context` (JSON: solo el tipo de pantalla, `{kind}`; nunca los hechos que se le pasaron al modelo) y `actions` (JSON: el siguiente paso que propuso, `[{kind: campaign|flow|page, prompt, page}]`). Desde la 0.4.0, `steps` (JSON: los pasos de la respuesta con su pantalla, `[{text, page, ref, path}]`, `page` del catálogo `resources/assistant/pages.json`).

**Predicciones**
- `contacts`: `p_alive`, `expected_orders_90d`, `expected_orders_365d` (BG/NBD), `propensity_30d`, `brand_affinity` (top 5, como `category_affinity`) y `predictions_at`.
- `product_transitions` (nueva): «siguiente producto», la probabilidad de pasar de un producto o categoría del pedido N a otro del pedido N+1.

**Bandeja**
- `conversations`: `unread_count`, `last_message_at`, `resolved_at`, `intent` (la del último entrante) y `handoff_reason` (por qué la IA pasó a un humano).
- El texto de los mensajes entrantes va cifrado en `messages.payload.text`. Lo que el cliente comparte sin ser texto también va en el `payload` cifrado (0.10.2): `location` (`lat`, `lng`, `name`, `address`), `contacts` (lista de `name`, `phones`, `email`, `company`) y, en el mensaje al que reaccionó, `reaction` (`emoji`, `at`).
- Nuevas: `conversation_notes` (notas internas, cifradas; desde la 0.16.0 `for_ai` —instrucción para la IA en ese chat— y `ai_cleared_at` —cuándo dejó de regir: la quitaron o se cerró el chat—), `conversation_events` (asignaciones, estados, etiquetas, modo de IA, traspasos y ventas, para las métricas por agente; desde la 0.87.0, en `data.file` del tipo `message`, qué archivo de la biblioteca salió y en qué versión), `quick_replies`, `message_attachments` y `push_subscriptions` (notificaciones de la PWA, cifradas).

- «Recuérdame» y «Enviar más tarde» (0.32.0, migración `2026_12_31_320100`, modulos.md M11): `inbox_reminders` (ID `irm_…`; `workspace_id`, `conversation_id`, `user_id` —solo lo ve quien lo pidió—, `remind_at`, `cancel_on_reply`, `note` cifrada de hasta 200, `status` `pending`|`done`|`cancelled`, `cancel_reason` `manual`|`replied`|`replaced`, `fired_at`, `cancelled_at`; desde la 0.88.0 `snooze` —«Posponer»: tiene el chat en espera hasta esa hora, hay uno por chat y posponerlo otra vez deja el anterior con `replaced`; el aviso es de quien tenga el chat y no cuenta entre los 3 de cada persona; migración `2027_11_19_880103`—) e `inbox_scheduled_messages` (ID `ism_…`; `workspace_id`, `conversation_id`, `user_id`, `send_at`, `type` `text`|`media`|`template`, `payload` cifrado —el texto, el archivo subido o la plantilla con sus variables; `mediumText` desde la 0.85.0, migración `2027_11_16_850201`: cinco mensajes con muchas tildes o emojis, ya cifrados, no cabían en `text`—, `keep_ai`, `cancel_on_reply` —no sale si el cliente escribe antes, 0.84.0, migración `2027_11_09_840401`; queda `cancelled` con `reason` `replied`—, `status` `scheduled`|`sending`|`sent`|`failed`|`cancelled`, `locked_until` —el alquiler de quien lo está enviando—, `attempts`, `message_id`, `reason`, `sent_at`, `cancelled_at`). `conversation_events` suma `reminder`, `scheduled`, `scheduled_failed` y `scheduled_cancelled`. Las dos se borran con los datos del contacto; los programados pendientes y fallidos entran en su exportación.
- Bienvenida y ausencia sin IA (0.32.0, sin migración, modulos.md M11): `workspaces.settings.inbox.auto_reply` = `{welcome: {enabled, text}, away: {enabled, text}, reply_minutes}` (texto null = el de fábrica; minutos de 5 a 1.440). Lo que sale es un `messages` de servicio con `source_type = inbox` e `idempotency_key` `auto:{conversación}:{mensaje}`, y su evento `message` en `conversation_events` lleva `actor = auto` y `data.auto` = `welcome`|`away`.

**Agente de ventas**
- `ai_agent_settings` (una fila por espacio de trabajo): alcance del negocio, tono, ficha del negocio (`profile`, 0.5.0; antes, las políticas de envíos, cambios, medios de pago y horarios), reglas de traspaso y de descuentos (el agente nunca promete otros) y el límite de pasos.
- `ai_agent_turns`: cada turno del agente con las herramientas que usó, la validación de sus cifras contra lo que devolvieron (y en `validation.sources`, las fuentes de la biblioteca que leyó; en `validation.files`, los archivos que eligió mandar, con `source`, `name` y `status` `pending` | `sent` | `skipped` | `failed`, 0.87.0), el modelo, los tokens y la revisión humana.

**Base de conocimiento del agente (0.5.0, migración `2026_12_03_100100`, inteligencia.md §6.8)**
- `ai_agent_settings.profile` (JSON): la ficha del negocio por partes (`about`, `offer`, `shipping`, `hours`, `contact`, `payment_methods`, `returns`, `faq`, `other`). La migración copia ahí las `policies` que tenían texto; `policies` queda solo para volver atrás.
- `knowledge_sources` (ID `kns_…`): una fuente por fila con `workspace_id`, `kind` (`faq`, `text`, `file`, `web`), `title`, `status` (`processing`, `ready`, `failed`), `error` (la clave del motivo), `url`, `file_path` (disco privado `knowledge/{espacio}/…`), `file_name`, `mime`, `bytes`, `question` y `body` (pregunta y respuesta, texto o, en una foto, «Qué trae»), `content_hash`, `chunks_count`, `words`, `synced_at` y `created_by`. **Archivos que manda el agente (0.87.0):** `sendable` (apagada de fábrica: un archivo es solo del negocio hasta que lo marca), `send_when` (cuándo mandarlo, en sus palabras, hasta 200 letras) y `send_name` (con qué nombre le llega al cliente, hasta 80; vacío, con el título); solo cuentan en un PDF o una foto. Índices por espacio de trabajo y estado, por tipo y por `sendable`. Lo que se muestra en la página de ayuda (`public_*` y `from_chat`), en «La página de ayuda (0.91.0)».
- `knowledge_chunks`: los trozos de cada fuente (`workspace_id`, `source_id`, `position`, `heading`, `text`, `search_text` normalizado con índice **FULLTEXT** y `tokens` estimados). Se reemplazan completos al volver a leer la fuente.
- `knowledge_gaps` (ID `kng_…`): preguntas sin responder con `question` cifrada (sin correos ni teléfonos), `question_hash` (sha1 del texto normalizado, único por espacio de trabajo), `times`, `last_asked_at`, `status` (`open`, `answered`, `dismissed`) y `source_id` (la pregunta y respuesta que la resolvió).

**Migraciones de los módulos**
- `2026_11_22_100100` (predicciones): `prediction_runs.status` de 24 caracteres (`insufficient_data` no cabía) e índice por espacio de trabajo, modelo y fecha.
- `2026_11_22_200100` (hallazgos): `insight_assumptions` (nueva), los supuestos editables del impacto por espacio de trabajo (los valores por defecto viven en `config/igr-insights.php`); `insights.valid_until` (vigencia de 7 días los nocturnos y 14 los semanales) e índice por huella.
- `2026_11_22_500100` (bandeja): `conversations.opened_at` (inicio del ciclo actual, para la resolución) y `awaiting_since` (el primer entrante sin responder; en un chat que la IA pasó manda `person_since`, 0.88.0), e índice por persona asignada y estado.
- `2026_11_22_600100` (agente): `ai_agent_turns.conversation_id` opcional (los turnos de «Probar el agente»), `is_test`, `handoff_reason` y `cart_id` (el carrito que armó el agente, para medir sus ventas).
- `2026_12_05_100100` (biblioteca, 0.7.0): `knowledge_chunks.embedding` (BLOB, el vector del trozo en float32, 1.536 bytes con el modelo de fábrica) y `embedding_model` (con qué modelo se calculó; los de otro modelo se recalculan), con índice (`workspace_id`, `embedding_model`).
- `2026_12_04_100100` (agente, 0.6.0): `ai_agent_settings.persona_name` (el nombre con el que se presenta, hasta 40 letras; vacío, «del equipo de …») y en `ai_agent_turns` `tokens_cached` (lo leído de la caché) y `cost_usd` (lo que costó la respuesta con su corrección).
- `2026_12_06_100100` (agente y bandeja, 0.8.0): `ai_agent_settings.attention` (JSON: `when` `always` | `no_reply` | `out_of_hours`, `wait_minutes`, `instant_out_of_hours`, `who` `everyone` | `new_contacts`, `resume_hours` o null) y en `handoff_rules` `on_sale` y `on_booking` (las palabras e intenciones de fábrica se quitan: lo decide la IA); en `conversations`, `ai_hold` (`person` | `team` | `handoff` | null: por qué el chat no sigue los ajustes del agente), `ai_resume_at` (cuándo vuelve la IA tras la pausa del equipo) y `handoff_summary` (cifrado: el resumen que deja la IA al pasar el chat), con índice (`workspace_id`, `ai_hold`, `status`) para la vista «Necesitan a una persona». La migración pasa «solo fuera de horario» a `attention.when`, deja en `handoff` los chats que la IA ya había pasado, en `person` los que alguien cambió a mano y en `team` los que se pausaron por escribir desde el celular.
- `2026_12_07_100100` (agente, 0.10.0): en `ai_agent_settings`, `personality` (JSON: `style` `warm` | `professional` | `cheerful` | `direct`, `address` `tu` | `usted`, `emojis` `none` | `few` | `some`, `length` `short` | `normal` | `detailed`, `greeting`), `avatar` (un emoji), `instructions` (texto del negocio, hasta 2.000 caracteres), `skills` (JSON: `products`, `cart`, `orders`, `loyalty`, `booking`, `qualification`, `knowledge`; null: todas prendidas) y `follow_up` (JSON: `enabled`, `after_hours`, `max`; desde la 0.73.0 `enabled`, `steps`, `team`, `best_hour`, `ask_permission`, `other_channels` y `paid_templates`, sin migración: `FollowUpRules` lee las dos formas). Todo nullable: sin valores el agente sigue como antes. Los seguimientos quedan como evento `follow_up` de la conversación (desde la 0.73.0 con `step`, `total`, `via`, `channel`, `elsewhere` y `team`; `follow_up_off` con `reason` y `follow_up_on` cuando se detiene o se retoma) y el turno que no envió nada, con estado `skipped`.
- `2026_12_09_100100` (agente, 0.12.0, inteligencia.md §6.9): `ai_agent_settings.learning` (JSON: `mode` `auto` | `review` | `off`, `memory` true | false; null: aprende solo y recuerda). `ai_agent_lessons` (`agl_`): `lesson` (la regla, hasta 280 caracteres, sin datos de la persona), `kind` `behavior` | `fact`, `status` `active` | `pending` | `dismissed`, `source` `correction` | `team_reply` | `edited` | `manual`, `turn_id` y `conversation_id` opcionales, `example` (cifrado: lo que escribió el cliente, lo que dijo la IA y lo que respondió el equipo; se vacía a los 180 días y con el contacto), `lesson_hash` (sha1 del texto normalizado, único por espacio de trabajo: une las repetidas y una descartada no vuelve), `times`, `created_by`, `reviewed_by`, `reviewed_at`; índices (`workspace_id`, `status`, `updated_at`) y (`workspace_id`, `turn_id`). `ai_contact_memories` (`acm_`, una por contacto, único (`workspace_id`, `contact_id`)): `facts` (cifrado: hasta 12 `{text, quote}`, cada dato con la frase del cliente que lo respalda), `pending` (cifrado), `conversation_id` y `last_message_id` (hasta dónde leyó). Se exporta y se borra con el contacto, se une al fusionar contactos y se purga a los 730 días sin cambios (`igr:retention:purge`). Los turnos que no salieron porque la persona siguió escribiendo quedan con estado `superseded`.
- `2026_12_10_100100` (agente, 0.13.0, inteligencia.md §6.10): `ai_agent_questions` (`aqs_`): lo que el agente le pregunta al dueño. `question` (cifrado, hasta 300 caracteres, sin datos de clientes), `context` (cifrado: `why`, `situation`, `examples` y `team`), `kind` `unknown` | `confirm` | `behavior` | `profile`, `target` `faq` | `lesson` | `profile:<parte>`, `proposed_answer` (cifrado), `status` `pending` | `answered` | `dismissed`, `answer` (cifrado), `saved_as` `faq` | `lesson` | `profile` | `handoff`, `result_id` (la fuente, la lección o `profile:<parte>`), `refs` (JSON: `gaps` y `turns` de los que salió, que no se vuelven a usar), `asks` (cuántas veces lo preguntaron), `origin` `ai` | `rules`, `question_hash` (sha1 del texto normalizado, único por espacio de trabajo), `answered_by`, `answered_at`; índice (`workspace_id`, `status`, `updated_at`). `ai_agent_settings.learning` suma `ask` (true | false; sin valor, pregunta) y `ai_agent_lessons.source` suma `question`.
- `2026_12_12_100100` (agente, 0.14.0, inteligencia.md §6.11): `ai_agent_proposals` (`akp_`): lo que el agente propone cambiar en lo que sabe (la ficha, las preguntas frecuentes, los textos, las reglas y las instrucciones). `kind` `conflict` | `duplicate` | `move` | `clarify` | `taught` (0.38.0) | `page` (0.78.0) | `hidden_order` (0.87.0: una fuente que intenta darle órdenes al agente; `options[0].source` dice cuál, `{type, ref, name, url, text}`), `impact` `high` | `medium` | `low`, `title`, `summary`, `question` y `options` (cifrados; cada opción `{label, note?, changes: [...]}`), `refs` (lo que toca: `profile:<clave>`, `kns_…`, `agl_…`, `instructions`, `chk_…`) y `versions` (la huella de cada una al proponer; si cambia, la propuesta queda `stale`), `status` `pending` | `applied` | `dismissed` | `stale`, `chosen` (la opción elegida), `origin` `ai` | `rules`, `fingerprint` (único por espacio de trabajo: lo mismo sobre las mismas versiones no se propone dos veces), `resolved_by`, `resolved_at`; índice (`workspace_id`, `status`, `updated_at`). Las resueltas se purgan a los 180 días. Sin columnas nuevas en `ai_agent_settings`: `learning.organize` y `handoff_rules.notify_sale` van en sus JSON (null: prendidos).
- `2026_12_13_100100` (enfoque, 0.15.0, docs/diseno/enfoque-v3.md §3): `onboarding_user_states.nav_pins` (JSON, lista de claves de `NavTools::KEYS` que la persona fijó en el menú con «Fijar en el menú»; null: nada fijado).
- `2026_12_13_100200` (enfoque, 0.15.0, enfoque-v3.md §4.2): `home_dismissals` (por espacio de trabajo y persona; clave primaria `workspace_id`, `user_id`, `item_key`): lo que la persona descartó de «Para hoy», `reason` `done` | `not_relevant` | `later` y `until` («Deshacer» borra la fila; desde la 0.89.0, 30, 90 y 3 días según el motivo, y las vencidas se borran a los 7 días). En `onboarding_user_states`, `home_seen_at` (la última vez que abrió el Inicio) y `away_from` (desde cuándo cuenta «Mientras no estabas»: la visita anterior si pasaron más de 30 minutos). Sin migración: `ai_agent_questions.origin` suma `setup` (lo que «Tu agente aprende» no supo, inteligencia.md §6.12) y `NoticePreferences` el grupo `daily_summary`.
- `2026_12_15_100100` (agente, 0.17.0, inteligencia.md §6.14): en `ai_agent_settings`, `instruction_sections` (JSON: hasta 10 `{key, title, body, conditions}`; null: el texto de `instructions` es la primera sección) y `draft` (JSON: solo lo que cambió en el estudio y no se publicó: ajustes de «Cómo atiende», secciones y ficha; null: nada por publicar). `ai_agent_procedures` (`apr_`): `key` (única por espacio de trabajo), `name`, `trigger`, `steps`, `cautions`, `handoff`, `tools` (JSON), `conditions` (JSON: `hours`, `channels`, `customer`, `source`), `status` `active` | `off`, `origin` `own` | `template` | `ai`, `template_key`, `example`, `position`, `uses_count`, `last_used_at`, `reviewed` (false: lo redactó la IA y espera en «Por revisar»), `published` (JSON: la foto que lee el agente; null: nunca publicado), `pending_delete`, `created_by`, `updated_by`; índice (`workspace_id`, `status`, `position`). `ai_agent_versions` (`agv_`): `number` (único por espacio de trabajo; 0 es la foto de antes de la primera publicación), `snapshot` (cifrado: la configuración completa, `AgentConfig::SNAPSHOT_SCHEMA` 1), `changes` (JSON), `published_by`, `published_at`. Los turnos guardan los procedimientos que abrieron en `ai_agent_turns.validation.procedures`.
- `2026_12_16_100100` (agente, 0.18.0, inteligencia.md §6.15): en `ai_agent_settings`, `quality` (JSON: `score_chats`, prendido de fábrica, y `test_before_publish`, apagado). En `ai_agent_versions`, `source` (`publish` | `restore` | `undo`) y `restored_from` (el número de la versión a la que se volvió). `ai_agent_test_cases` (`atc_`): `name`, `messages` y `criteria` (cifrados: lo que escribe el cliente y las frases «Debe…» / «No debe…»), `situation` (JSON: horario, canal, cliente, si llega de un anuncio), `expect` (JSON: `handoff`, `procedure`, `tools`), `status` `active` | `off` | `suggested`, `origin` `own` | `chat` | `sandbox` | `ai`, `source_conversation_id`, `last_result` `pass` | `fail` | `error`, `last_run_at`, `created_by`, `updated_by`. `ai_agent_test_runs` (`atr_`): `target` `draft` | `published` | `compare`, `purpose` `manual` | `before_publish`, `status` `queued` | `running` | `done` | `failed`, `case_ids` (JSON), `cases_total`, `passed`, `failed`, `errors`, `regressions` (pasaba con lo publicado y falla con el borrador), `version_number`, `draft_changes`, `cost_usd`, `started_by`, `started_at`, `finished_at`. `ai_agent_test_results` (`atx_`): `run_id`, `case_id`, `target`, `status`, `transcript` y `verdicts` (cifrados), `checks` y `summary` (JSON, lo revisado sin IA), `error`, `cost_usd`. `ai_conversation_topics` (`act_`): `name`, `slug` (para reconocer el mismo tema escrito parecido), `merged_into_id`, `last_seen_at`. `ai_conversation_scores` (`acs_`): `conversation_id`, `contact_id`, `latest` (la más nueva del chat), `score` (1 a 5), `reason` (cifrado), `resolution` `ai` | `team` | `unresolved`, `sentiment` `positive` | `neutral` | `negative`, `topic_id`, `flagged_message_id`, `outcome` `sale` | `booking` | `lead` y `outcome_value_ws` (de los datos, no de la IA), `ai_involved`, `messages`, `window_from`, `window_until`, `source`, `review_status` `pending` | `taught` | `procedure` | `test_case` | `dismissed` («Experiencia»), `reviewed_by`, `reviewed_at`, `scored_at`.
- `2026_12_18_100100` (agente, 0.22.0, inteligencia.md §6.17, docs/diseno/acciones-revisor.md): `ai_agent_actions` (`aga_`, borrado suave para conservar el historial): `key` (la herramienta es `action_<key>`; única entre las no borradas del espacio de trabajo), `name`, `kind` `read` | `write`, `when`, `fields` (JSON: hasta 8 `{key, label, type, required, description, options, from_customer}`), `request` (JSON: `method`, `url`, `headers`, `body`, `test_url`), `auth_type` `none` | `bearer` | `header` | `basic`, `auth_header`, `auth_secret` (cifrado; nunca sale por la API), `response_fields` (JSON: `{path, label}`), `confirm_template` (obligatorio en `write`), `done_template`, `status` `draft` | `active` | `paused`, `version_hash` (sha1 de la llamada, el secreto incluido) y `tested_hash` (solo se activa si coinciden), `tested_at`, `test_result` (JSON, sin datos del cliente), `uses_count`, `last_used_at`, `created_by`, `updated_by`; índices (`workspace_id`, `key`) y (`workspace_id`, `status`). `ai_agent_action_runs` (`aar_`): `action_id`, `action_key` y `action_name` (se conservan aunque se borre la acción), `kind`, `conversation_id`, `contact_id`, `turn_id`, `status` `succeeded` | `failed` | `awaiting_confirmation` | `confirmed` | `declined` | `expired` | `simulated` | `rejected`, `input` y `output` (cifrados; la salida recortada a 4 KB), `http_status`, `ms`, `error`, `expires_at` (30 min para confirmar), `confirmed_at`, `executed_at`, `confirmation_message_id` (el mensaje del cliente que confirmó o rechazó), `is_test`; se purgan a los 180 días. En `ai_agent_settings`, `review` (JSON: `enabled`, `topics`, `custom`, `timeout_minutes`, `on_timeout` `handoff` | `send`, `hold_message`, `hold_text`; null: apagado). En `ai_agent_turns`, `status` crece a 20 caracteres (`awaiting_approval`) y suma `approval_status` (`pending` | `approved` | `edited` | `discarded` | `expired` | `replaced`), `approval_topic`, `approval_due_at`, `approved_by`, `approved_at`; índice (`approval_status`, `approval_due_at`). Sin migración: `ai_agent_turns.validation.review` guarda el tema (`topic`, y `title` en los propios) y, en los que esperaron de verdad, `why` (sin correos ni teléfonos) y `prior_hold`. En `conversations`, `ai_review_turn_id` (el turno que espera aprobación; con `ai_hold = review`); índice (`workspace_id`, `ai_review_turn_id`).
- `2026_12_20_100100` (agente y contactos, 0.24.0, inteligencia.md §6.19): en `custom_attribute_defs`, `ai_fill` (booleano, apagado), `ai_hint` (hasta 200), `position` y `created_by` (el orden en que se crearon; los campos se crean, cambian y borran desde el perfil; borrar uno deja sus valores en `contacts.custom_attributes`). En `contacts`, `ai_attributes` (JSON `{clave: {v, at, c}}`: el valor que guardó el agente, cuándo y en qué chat; si el valor de hoy no es ese, lo puso una persona y el agente no lo toca). En `ai_agent_settings`, `organize` (JSON en el borrador que se publica: `labels {enabled, list: [{name, when}]}`, `fields {enabled}`, `notes {enabled, when}`, `close {enabled, when}`; null: todo apagado). Sin migración: `ai_agent_turns.validation.organize` guarda las etiquetas, las claves de los campos, si dejó nota y si cerró (sin valores ni texto), y `conversation_events` suma el tipo `contact_field` (`keys`, `labels`) y la IA deja `label` con actor `ai`.
- `2027_02_01_380100` (agente, 0.38.0, inteligencia.md §6.20): `ai_agent_trainings` (`ats_`): una conversación de «Entrenar» de una persona. `user_id`, `status` `open` | `closed` (empezar otra cierra la abierta de esa persona), `context` (cifrado: `kind` `interview` | `free` | `turn` | `question`, `turn` y `question` de donde salió, y al corregir una respuesta `customer` y `reply` sin correos, teléfonos ni el nombre del contacto), `conversation_id` (el chat de la respuesta a corregir; `DeleteContactData` quita el contexto de esa persona), `last_message_at`; índices (`workspace_id`, `user_id`, `status`, `updated_at`) y (`workspace_id`, `conversation_id`). `ai_agent_training_messages` (`atm_`): `training_id`, `role` `agent` | `owner`, `text` (cifrado), `ask` (JSON: lo que preguntó el agente, `kind` `profile` | `question` | `turn` | `free` con `key` o `question`, y `answering`), `changes` (cifrado: `[{op, ref?, target?, key?, question?, text?}]`, los de `KnowledgeChanges`), `versions` (JSON: la huella de cada `ref` al proponer; si cambia, `stale`), `change_status` `pending` | `applied` | `sent` | `dismissed` | `stale`, `origin` `ai` | `rules`, `proposal_id` (la propuesta de «Por revisar» de quien no administra la bandeja), `resolved_by`, `resolved_at`; índices (`training_id`, `id`) y (`workspace_id`, `change_status`). Las conversaciones sin actividad se purgan a los 180 días. Sin migración: `ai_agent_proposals.kind` suma `taught` (lo enseñado por quien no administra la bandeja, `origin` `training`), `ai_agent_lessons.source` suma `training`, y `ai_agent_turns.validation.taught_training` guarda el mensaje que corrigió la respuesta.
- `2027_02_08_390100` (bandeja, 0.39.0, modulos.md M11): `inbox_teams` (`itm_`): `name` (60, único por espacio de trabajo en la aplicación), `member_ids` (JSON: los `usr_` de las personas del equipo), `method` `round_robin` | `least_busy`; índice (`workspace_id`, `name`). `conversations.team_id` (nullable, después de `assignee_id`): el equipo del chat; sin dueño, el chat espera en su cola. Índice `conversations_team_queue_index` (`workspace_id`, `team_id`, `assignee_id`). Sin migración: `workspaces.settings.inbox` suma `rules` con la forma `{when: {channel?, account?, intent?, label?, from_ad?, hours?}, to: {user} | {team}}` (las de antes, `{intent?, label?, user}`, se leen igual) y `routing {method, max_open, sticky, reopen_offline}`; `conversation_events` suma el tipo `team` (`{team}` o vacío al salir) y `assigned` suma `via` y `team`.
- `2027_02_15_400100` (IA, 0.40.0, modulos.md M21, inteligencia.md §6.1): `ai_usage_users`: `workspace_id`, `date` (UTC, como `ai_usage`), `user_id` (la persona con la sesión abierta), `feature` (32), `requests`, `tokens_in`, `tokens_out`, `cache_read`, `cache_write` y `cost_usd` (12,6); clave (`workspace_id`, `date`, `user_id`, `feature`). Solo la parte que pidió una persona: lo automático es `ai_usage` menos esta tabla.
- `2027_02_23_420100` (rendimiento, 0.42.0, docs/rendimiento.md §8.2): índices `contacts (workspace_id, merged_into_id)`, `conversations (workspace_id, contact_id, last_message_at)`, `(workspace_id, status, awaiting_since)`, `(workspace_id, last_inbound_at)` y `(workspace_id, created_at)`, `carts (workspace_id, recovered_order_id)` y `(workspace_id, order_id)` y `ai_agent_turns (workspace_id, cart_id)`. En `conversation_events`, la columna virtual `message_id` (varchar 64, `utf8mb4_bin`, nula: `LEFT(JSON_UNQUOTE(JSON_EXTRACT(data, '$.message')), 64)`, el ID público del mensaje de un evento `message`; MariaDB la calcula y no se escribe, así una copia se restaura sin problema) con el índice (`workspace_id`, `message_id`): quién escribió un mensaje se busca por ella, nunca con `JSON_VALUE(data, '$.message')`.
- `2027_02_23_420200` (rendimiento, 0.42.0, docs/rendimiento.md §8.3): `orders.attribution_attempted_at` (`timestamp(3)`, nula, después de `wc_attribution`): la última vez que `OrderAttributor` calculó los canales del pedido; índice `orders_ws_attribution_pending` (`workspace_id`, `channel_last`, `attribution_attempted_at`) para el backfill nocturno de la atribución, que sin `--force` solo toma los pedidos sin canal que nunca se intentaron o de los últimos 7 días.
- `2027_03_01_420210` (seguridad, 0.42.0): `appointments.manage_token` pasa a `text` cifrado y suma `manage_token_hash` (sha256, índice `[workspace_id, manage_token_hash]`); cifra los tokens de antes con `ManageToken::sealPlain()` (idempotente) y los enlaces que ya se enviaron siguen sirviendo.
- `2027_03_08_430100` (bandeja, 0.43.0, modulos.md M11 «Tableros con columnas propias»): `contact_boards` y `contact_board_cards` (ver «Tableros (0.43.0)» abajo).
- `2027_07_26_700100` (IA, 0.70.0, inteligencia.md §6.1, modulos.md M21): `ai_provider_keys` (`aik_`): `workspace_id`, `provider` (16: `anthropic`, `openai`, `gemini`, `openrouter`; única por espacio de trabajo), `secret` (texto cifrado; nunca sale por la API), `hint` (los últimos 4), `models` (JSON, los modelos que la clave puede usar), `status` (`active`|`error`), `last_error` (400, sin la clave ni datos de contactos), `checked_at`, `failed_at`, `created_by`. En `ai_usage`, `source` (8, `platform` por defecto) entra en la clave primaria.
- `2027_08_02_710100` (IA, 0.71.0, inteligencia.md §6.1, modulos.md M21): `ai_usage.provider` (deduce el de las filas `own` que ya había por el nombre del modelo y entra en la clave primaria) y `ai_model_prices`.
- `2027_08_09_711100` (bandeja, 0.71.1, modulos.md M11): `channel_accounts.removed_at` (`timestamp`, nula, después de `last_error`): la cuenta la quitó una persona (el canal o su conexión) y no se avisa como desconectada; se borra sola cuando la cuenta vuelve a otro estado. La migración la llena en las cuentas `disconnected` que ya existían: la última acción del registro de actividad de esa cuenta es `channel.disconnected` de una persona, o hubo un `connection.disconnected` de una persona en ese espacio de trabajo a menos de 2 minutos de su último cambio.
- `2027_11_18_870301` (agente, 0.87.0, inteligencia.md §6.25): `ai_agent_turns.basis` (texto **cifrado**; null en los turnos de antes y en un mensaje fijo): en qué se basó esa respuesta. `{items: [{kind, name?, id?, count?, state?}], memory, base: {profile, instructions, rules}}`: hasta 12 cosas, solo con nombres y cantidades; `memory`, una huella por cada dato que recordaba de la persona, nunca el dato. La escribe y la lee `Agent\Support\ReplyBasis`.
- `2027_11_18_870302` (agente, 0.87.0, inteligencia.md §6.25): corregir una respuesta desde el chat es un mensaje de «Entrenar». En `ai_agent_training_messages`, `undo` (**cifrado**: cómo estaba cada parte y la huella de cómo quedó, el antes y el después que se muestra, la prueba y lo que decía el turno; null si la aplicó otra pantalla), `test_case_id` (la prueba que guardó), `test_run_id` (la corrida que la comprobó), `undone_by` y `undone_at`; `change_status` suma `undone`. En `ai_agent_test_runs`, `baseline` (JSON `{case_id: {status, at}}`: cómo había salido cada prueba antes de la corrección) y `purpose` suma `correction`. Sin migración: `ai_agent_trainings.status` suma `chat` (va aparte: no cierra la de «Entrenar» ni sale ahí), su `context` suma `used` (lo que leyó para responder) y `alone` (escribió sin que el cliente escribiera), `ai_agent_test_cases.situation` suma `agent` (el que atendió ese chat) y `ai_agent_turns.validation.taught_training` dice la corrección vigente, aplicada o en revisión.

## 15. Tablas y columnas de la Fase 5

La base es la migración `2026_11_23_000100_create_phase5_tables` (más `2026_11_23_000050_create_features_table`, la tabla de Laravel Pennant); cada módulo agrega lo suyo en su rango (`1xxxxx` leads, `2xxxxx` agenda y cotizador, `3xxxxx` agencia y marca blanca, `4xxxxx` planes y facturación, `5xxxxx` API, MCP y webhooks, `6xxxxx` Instagram y Messenger). Diferencias con §8, con su motivo:

**Leads (M18)**
- `lead_pipelines`: las etapas son JSON con su tipo (`open`, `won`, `lost`), para pipelines propios además del simple.
- `leads`: además de §8, `pipeline_id`, `site_id`, `service` (lo que pidió), `temperature` (frío, tibio o caliente), `score_reasons` (cada señal con sus puntos; la de IA con su razón visible), `origin` y `origin_ref` (formulario, chat —`web_chat` es el de la web, 0.76.0—, cotización, cita, panel o API: la entrada es idempotente por ese par), `first_response_at` y `external_crm_id` (Imagina CRM, Base o Proposals). `brief_temperature` (0.84.0, `2027_11_09_840504`): el interés de la ficha (frío, tibio o caliente), fuera del cifrado para que «Hoy» lo busque; lo llena el modelo al guardar la ficha.
- `lead_activities` (nueva): la historia del lead (creado, etapa, nota, puntaje, aviso, llamada, mensaje, vendedor). Desde la 0.84.0, un cambio de etapa que hizo una persona guarda en `before` cómo estaba el lead para «Deshacer», y al deshacerlo pasa a `stage_undone`.
- Lote 4 de la auditoría (`2026_11_26_500100`, «filtra a los curiosos»): `lead_qualification_sets` (prefijo `lqs`) con las preguntas de calificación del chat por pipeline (`pipeline_id`) o por palabras del servicio (`services`), `questions` (JSON: clave, texto, tipo `choice`/`yes_no`/`number`/`text`, obligatoria, opciones con puntos y si descalifican, rango del número), `routing` (reglas en orden y la acción por defecto: dueño, vendedor, agente o web con su enlace), `active` y `position`. En `leads`, `qualification` (cifrada: cada respuesta con la frase del cliente, el puntaje, si quedó descalificado y la derivación) y `qualified_at` (cuándo se derivó).

**Agenda y cotizador (M18)**
- `booking_staff` (nueva): las personas que atienden, con o sin usuario del panel; `calendar` guarda cifrada la conexión con Google Calendar.
- `booking_services`: `slug` (la página de reservas), `min_notice_hours`, `max_days_ahead` y `active`.
- `booking_availability`: el día es ISO (1 = lunes); sin `staff_id`, es el horario del negocio para las citas. Si no hay (o la fila es `dates_only`: solo trae las fechas especiales), la semana es la de Tu negocio, `workspaces.settings.business_hours` (0.84.0).
- `appointments`: `lead_id`, `channel` (página, bandeja, agente, panel o API), `manage_token` (reprogramar o cancelar desde el enlace; cifrado, `text`) y `manage_token_hash` (sha256 para buscarlo, índice con `workspace_id`) y `notes` cifradas.
- `quote_calculators` y `quotes` (nuevas): el cotizador genérico y cada estimado que se pidió, con su rango de precio.

**Agencia y marca blanca (M22)**
- `account_branding` (nueva): nombre, logo, color, remitente y si oculta «Imagina Growth».
- `custom_domains` (nueva): dominios propios del panel, de los enlaces, de la página de reservas o de seguimiento, con su verificación (los atiende Caddy con TLS bajo demanda).
- `agency_templates` (nueva): las plantillas maestras de la agencia (flujos, segmentos, widgets, plantillas y campañas) en forma portable. Desde la 0.94.0, `version` (la última «Guardar esta mejora») y `source_piece_id` (de qué pieza salió: ahí se mejora).
- `agency_template_versions`, `agency_installs`, `agency_rollouts` y `agency_rollout_clients` (0.94.0): las versiones de cada plantilla, qué tiene cada cliente y cada vez que se les llevó una mejora (al final, «Mejorar una vez y llevarlo a todos»).
- `monthly_reports` (nueva): el reporte mensual con marca (hechos, resumen, PDF y envío).
- `monthly_report_reviews` (0.29.0): por cliente y mes (único por `workspace_id`, `period`), la nota de la agencia que va en el PDF (`note`, cifrada; `note_by`, `note_at`) y el estado de «Enviar a todos» (`send_status` `queued`|`failed`, `send_queued_at`, `send_queued_by`, `send_error`).
- `agency_alerts` (0.87.0): lo que se le cayó a cada cliente de una agencia, mientras siga caído y 90 días después (más abajo, «Lo que se le cae a los clientes de una agencia»).
- `support_sessions` (nueva): cada entrada de soporte o de la agencia a un espacio de trabajo, con su motivo; además queda en `audit_logs`. Desde la 0.44.0 `kind` (`agency` por defecto, o `platform`: quien administra la plataforma entra desde Plataforma → Clientes) y `closed_at` («Salir del soporte»); índice `(user_id, kind, ended_at)`. Una entrada `platform` vale mientras no tenga `closed_at`, con `ended_at` (la última actividad) en la última hora y `started_at` en las últimas 8 horas.

**Planes, uso y facturación (M21)**
- `plans` (nueva): por pedidos al mes o contactos activos, con los módulos (Pennant) y los límites. Desde la 0.72.0 (`2027_08_16_720100`, modulos.md M21) `metric` puede ser `either`, con `included_contacts`; `clients_included`, `extra_client_usd` y `extra_client_cop` son el precio de agencia y `ai_by_consumption` cobra la IA aparte.
- `usage_counters`: además de §9, `api_requests`, `computed_at` y `alerts_sent` (avisos al 80 % y al 100 %).
- `billing_invoices` (nueva): la facturación manual o con enlace de pago de la v1. Desde la 0.72.0, `months` (1 o 12: cuántos meses del plan paga) y `businesses` (cuántos negocios cubre); `plan_change_requests.billing_cycle` es la forma de pago que se pidió. Desde la 0.74.0, `source` (`manual` | `subscription` | `adjustment`), `subscription_id`, `charge_id` (el cobro que la creó) y el estado `refunded`. Desde la 0.81.0 (`2027_10_19_810202`), `paid_method` (`transfer` | `cash` | `card` | `other`), `settled_by` y `settled_at`: quién la marcó pagada o anulada a mano, y cómo.
- `billing_subscriptions` (0.74.0, `2027_08_30_740100`): el cobro automático del plan de una **cuenta** (`account_id`, no de un espacio de trabajo; `workspace_id` solo dice a dónde volver). `provider` (`mercadopago` | `paypal`), `external_id` (único por pasarela), `status` (`pending` | `active` | `past_due` | `cancelled` | `expired`), plan, `cycle`, `months`, `currency`, `amount`, `lines` (el precio que autorizó), `businesses` y `extras` que cubre, `adjustment` (la diferencia al subir de plan), `payer_email` cifrado, `start_at` (primer cobro), `apply_at`/`applied_at` (cuándo rige el plan), `next_charge_at`, `failed_at`, `cancel_mode` (`invoices` | `plan`), `cancel_reason`, `ends_at`, `provider_ended_at` (la pasarela confirmó que no cobra más), `replaces_id`, `missing_since` (0.74.1, `2027_09_06_740200`: activa, pero sin el cobro que tocaba en esa fecha) y `told_charge_at` (0.87.0, `2027_11_18_870501`: de qué cobro ya se avisó por correo).
- `billing_payments` (0.74.0): cada pago o intento. `kind` (`checkout` | `payment` | `charge`), `external_id` (único por pasarela y tipo: así un aviso repetido no paga dos veces), `status` (`started` | `pending` | `approved` | `rejected` | `reversed` | `abandoned`), `method` y `review`/`reviewed_at` (lo que debe mirar una persona: `duplicate`, `unapplied`, `after_cancel`, `mismatch`, `reversed` y, desde la 0.74.1, `partial`). `refunded_amount` (0.74.1) es cuánto se ha devuelto y `detail` el código del rechazo que da la pasarela. Nunca datos de tarjeta.
- `accounts.billing_status` (`trial`, `active`, `grace`, `suspended`), `trial_ends_at` y `grace_ends_at`: sin cortes bruscos. Desde la 0.81.0 (`2027_10_19_810201`) es solo lo de toda la cuenta (factura vencida o prueba terminada): el freno por volumen es del negocio (`workspaces.usage_status`, null | `grace` | `suspended`, y `usage_grace_ends_at`). `billing_manual_at`, `_until`, `_reason` y `_by` guardan el estado puesto a mano y `trial_notice_at` que ya se avisó del fin de la prueba. `2027_10_19_810203` pasa a los negocios los frenos por volumen que había.

**API y webhooks (M19)**
- `webhook_subscriptions`: además de §7, `consecutive_failures`, `last_success_at` y `created_by`. Desde la 0.80.0 (migración `2027_10_12_800501`), lo de un corte: `failing_since` (primer fallo sin un éxito después), `holding_since` (desde cuándo guarda en vez de enviar), `next_probe_at`, `backlog_since` (desde cuándo hay entregas guardadas; índice), `warned_at` (ya se avisó) y `paused_reason` (`failing` si se pausó sola). Desde la 0.81.0 (`2027_10_19_810102`), `previous_secret` (cifrado) y `previous_secret_expires_at`: el secreto anterior, que sirve 24 horas después de cambiarlo.
- `webhook_deliveries` (nueva): cada intento de entrega con su código, duración y siguiente intento (registro visible). `error = held` y sin código es una entrega guardada mientras el sistema no responde; `contact_id` (0.80.0, con índice) es para borrar las de una persona. El texto de un mensaje nunca se guarda aquí.
- `api_clients` (nueva): los clientes de la API y del servidor MCP con sus alcances; los tokens son de Sanctum. El vencimiento de un token (0.81.0) es el `expires_at` de Sanctum en `personal_access_tokens`.

## 16. Conexiones con un clic (lote 3 de la auditoría)

| Tabla | Columnas clave |
|---|---|
| `oauth_connections` (prefijo `oac`) | id, workspace_id, provider (`meta`, `meta_whatsapp`, `google`, `tiktok`), subject (`''` = el espacio de trabajo, `staff:{id}` = una persona de la agenda, `waba:{id}` = una cuenta de WhatsApp, `sheets` = la cuenta de Google de las hojas, 0.90.0), status (`active`, `expired`, `revoked`, `error`), external_id?, account_name?, scopes (json), credentials (cifrado: access_token, refresh_token), assets (json: cuentas autorizadas, sin secretos), expires_at?, refreshed_at?, checked_at?, last_error?, alert_state? (`expires_7d`, `expires_1d`, `expired`: el último estado avisado por correo; lote 4), alert_sent_at?, connected_by?, connected_at? (0.81.0: la última vez que alguien autorizó la cuenta; `updated_at` la mueve la revisión de cada noche), revoked_at?; único por (workspace_id, provider, subject) |
| `oauth_states` | id (sha256 del nonce), workspace_id, user_id, provider, payload (cifrado: uso, sujeto, retorno, verificador PKCE), expires_at. Se borra al usarse: un solo uso |

- `ad_destinations.oauth_connection_id` y `channel_accounts.oauth_connection_id`: el destino o la cuenta toma el token de la conexión (siempre del mismo espacio de trabajo) y cae al pegado a mano si la conexión se cierra.
- `booking_staff.calendar.connection_id`: la persona de la agenda usa la conexión de Google con sujeto `staff:{id}`.

## 17. Columnas e índices de la estabilización (noviembre de 2026)

- `carts.contact_captured_at` y `contacts.early_capture_at` (`2026_11_25_400100`): captura temprana del checkout
  (`eventos.md` §4.2, `cumplimiento.md` §3.2). El contacto con `early_capture_at` existe solo por esa captura: no entra en
  audiencias de anuncios ni suma puntos hasta que compra, se registra o deja un formulario.
- Índices para las tareas programadas que buscan en todos los espacios de trabajo (`2026_11_25_400200`, R12):
  `carts (status, last_activity_at)`, `messages (status, deferred_until)`, `webhook_deliveries (next_attempt_at)` y
  `(created_at)`, `review_requests (status, scheduled_for)`, `survey_requests (status, scheduled_for)` y
  `appointments (status, starts_at)`.
- ClickHouse `0301_events_received_at_index.sql`: índice de salto minmax `idx_received_at` en `events` para «eventos de
  las últimas 24 horas».
- `contact_imports.kind` (`csv` o `history`) y `contact_imports.site_id` (`2026_11_25_400300`, F7): la declaración del
  consentimiento del historial que importó el plugin queda como una «importación» de ese sitio, con sus totales.
  `consent` guarda además `legal_basis` (cómo se obtuvo la autorización, `cumplimiento.md` §3.1).

## 18. Costo de los mensajes, tasas de cambio y archivo (lote 4 de la auditoría)

- `fx_rates.source` y `fx_rates.fetched_at` (`2026_11_26_200100`, F11): `igr:fx:update` guarda cada día las unidades de
  cada moneda por 1 USD (`base` = USD, `quote` = COP, MXN, VES, PEN, CLP, ARS, EUR) con la fuente. Si la fuente falla, se
  usa la última tasa conocida (`App\Support\Money\ExchangeRates`).
- `fx_rate_overrides` (`2026_11_26_200100`): currency (PK), rate (por 1 USD), effective_from, note?, set_by?, timestamps.
  La tasa manual del superadmin (Plataforma → Tasas de cambio); manda desde su fecha hasta que se quita.
- `wa_rates` con la tabla de Meta vigente desde el 1 de octubre de 2026 (`2026_11_26_200200`, solo las filas que
  falten): mercados `CO`, `MX`, `AR`, `BR`, `CL`, `PE`, `NA` (Norteamérica), `LA` (resto de América Latina, con
  Venezuela) y `ZZ` (otros), y el servicio cobrado. La que rige desde el 1 de enero de 2027 se carga antes, con su
  fecha (`2027_11_17_860201`, tampoco pisa lo puesto a mano): cada mensaje usa la vigente el día en que sale.
- `message_archive_daily` (`2026_11_26_200300`, R14): id, workspace_id, date (UTC), channel, direction, kind,
  source_type, flow_id (`''` sin flujo), campaign_id (`''` sin campaña), total, sent, delivered, read_count, opened,
  clicked, replied, bounced, failed, cost_usd, timestamps; único por (workspace_id, date, channel, direction, kind,
  source_type, flow_id, campaign_id). Lo llena `igr:retention:purge` antes de borrar los mensajes de más de 24 meses (se
  suma, no se reemplaza); sin contacto, destino ni contenido. El tablero de Mensajería y los informes de campañas y flujos
  lo suman a lo que sigue en `messages`.

## 19. Ajustes de la plataforma (F17)

- `platform_branding` (`2026_12_22_600100`): id (siempre 1), name?, logo_light?, logo_dark?, icon?, icon_192?,
  icon_512?, favicon? (nombres de archivo versionados en el disco privado, `brand/`), primary_color?, accent_color?
  (`#RRGGBB`), radius (`sharp`|`soft`|`round`), default_theme (`light`|`dark`|`system`), updated_by?, timestamps. La
  marca de la plataforma (Plataforma → Marca, hub/CLAUDE.md §16); sin fila, la de fábrica.
- `platform_settings` (`2026_11_27_100100`): key (PK, la clave del registro `PlatformSettingsRegistry`, p. ej.
  `mail.smtp_host`), value (JSON; si `encrypted`, cifrado con la llave de la app), encrypted, updated_by?, timestamps.
  Lo que antes iba en el `.env` del servidor y ahora se edita en Plataforma → Ajustes (hub/CLAUDE.md §16): sin fila, rige
  el `.env`. La fila `_generation` no es un ajuste: cambia cuando algo que los procesos guardan en memoria cambió (los
  festivos) para que lo vuelvan a leer sin reiniciar. Las tarifas de WhatsApp (`wa_rates`) y los festivos
  (`holiday_overrides`) también se editan ahí, cada uno en su tabla.
- `platform_deletion_requests` (`2027_02_23_420300`, 0.42.0): id (`pdr_`), provider (`meta`), subject_hash (HMAC-SHA256
  de `proveedor:identificador` con la llave de la app; **nunca** el identificador de Facebook), confirmation_code (único,
  `XXXX-XXXX-XXXX` sin letras ni números confundibles), status (`received`|`completed`), connections (cuántas conexiones
  se borraron), completed_at?, timestamps; índice (provider, subject_hash). Los pedidos de borrado que manda Meta a la
  devolución de llamada `/legal/meta/borrado` (docs/guias-conexiones.md §5): de la plataforma, sin `workspace_id`, porque
  una persona de Facebook puede haber conectado cuentas en varios espacios de trabajo.

## 20. Captación sin tienda (rediseño v2 §11.3)

Migraciones `2026_11_28_500100_create_capture_pages_tables` (páginas de captura, QR y chats de WhatsApp con atribución;
modulos.md M12 «Páginas de captura y QR») y `2026_11_28_500200_create_lead_ad_tables` (leads de anuncios, M18):

- `landing_pages` (prefijo `lp`): id, workspace_id, site_id? (el sitio con el que se registran los contactos; sin él,
  el primero conectado o ninguno), slug (**único en toda la plataforma**: la página vive en `/p/{slug}`), name (interno),
  status (`draft`, `published`, `archived`), content (JSON: `title`, `body`, `logo_key`/`image_key` de las imágenes
  subidas o `logo_url`/`image_url` https, `color`, `button`, `success_title`, `success_message`, `redirect_url` https,
  `whatsapp` `{enabled, label, message}` y, desde la 0.3, `template` (`split`, `hero`, `centered`), `eyebrow`, `benefits`
  (hasta 6 frases), `faq` (`[{q, a}]`, hasta 8) y `reviews` (bool); sin migración: las páginas de antes las toman por
  defecto), fields (JSON: `[{key, label, type, required, options?, placeholder?}]` con
  `name`, `email`, `phone`, `message`, `service` y propios `custom_*`), consent_channels (JSON: los canales con casilla),
  settings (JSON: `indexable`, falso por defecto), wa_link_id? (su botón de WhatsApp), published_at?, created_by?,
  timestamps. Índice (workspace_id, status).
- `landing_submissions` (prefijo `ls`): id, workspace_id, page_id, contact_id?, lead_id?, via (`qr` o `link`), source
  (JSON sin datos personales: canal, UTM, `referral_code`, identificadores de clic, página, formulario), data (**cifrado**:
  lo que escribió la persona), consents (JSON: los canales que marcó), was_known, created_at. Índices (workspace_id,
  page_id, created_at) y (workspace_id, contact_id). La supresión los borra y el acceso los exporta.
- `whatsapp_links` (prefijo `wl`): id, workspace_id, page_id? (el botón de una página), channel_account_id? (sin él, el
  número de WhatsApp por defecto), kind (`qr` o `page`), name, code (7 caracteres, único en la plataforma: `Q…` para el QR
  impreso y `P…` para el botón de una página; va en el mensaje como «ref: CÓDIGO»), message (el mensaje de alta), status
  (`active`, `archived`), settings (JSON: `create_lead` y `ask_consent`, sí por defecto, y `service`), created_by?,
  timestamps.
- `whatsapp_link_hits`: id, workspace_id, link_id, contact_id, message_id, was_new, lead_id?, consent_asked_at?,
  consent_granted_at?, created_at; único por (link_id, message_id). Un chat que llegó con el código.
- `capture_daily`: workspace_id, subject_type (`page` o `wa_link`), subject_id, day (UTC), via (`qr` o `link`), views,
  visitors, submissions; clave primaria compuesta. Sin datos personales: el visitante único se reconoce con un hash de
  la IP y del día que vive un día en la caché (la IP nunca se guarda).
- `lead_ad_sources` (prefijo `las`, `2026_11_28_500200`): id, workspace_id, platform (`meta`, `google`), external_id?
  (Meta: el ID de la página), name?, token? (Google: `glf_…` de la URL del webhook, único), secret? (**cifrado**: el token
  de la página o la clave de Google; nunca sale en la API), status (`active`, `error`, `disabled`), last_error?, settings
  (JSON: `forms` → por formulario `{name, consent: [{key, channel, text}], service_key}`), oauth_connection_id?,
  last_lead_at?, test_received_at?, timestamps. Índices (workspace_id, platform) y (platform, external_id).
  **LinkedIn (0.66.0):** platform `linkedin`, external_id = el ID de la cuenta publicitaria, token `lin_…` (interno),
  oauth_connection_id = la conexión de LinkedIn (el token vive cifrado en la conexión, no en `secret`) y en settings
  `cursor_ms` (hasta dónde se revisó, en milisegundos), `last_sync_at`, `last_sync_new`, `sync_error` (en palabras) y
  `webhook` (`{id}` de la suscripción a `leadNotifications`, o el motivo por el que no se pudo).
- `lead_ad_leads` (prefijo `lal`, `2026_11_28_500200`): id, workspace_id, source_id, platform, external_id (leadgen_id o
  lead_id), form_id?, campaign_id?, adset_id? (conjunto o grupo), ad_id? (anuncio o creatividad), is_test, status
  (`received`, `processed`, `failed`, `test`), error?, attempts, contact_id?, lead_id?, data (**cifrado**: respuestas sin
  los datos sensibles y los nombres de la campaña, el conjunto y el anuncio), consents (JSON), received_at, processed_at?,
  timestamps. Único por (workspace_id, platform, external_id). La supresión los borra y el acceso los exporta.
- `leads.origin` pasa de 16 a 24 caracteres (`2027_07_20_660100_widen_leads_origin`, 0.66.0) por `linkedin_lead_form`.
- Imágenes de las páginas: disco `igr-capture.disk` (`capture/{espacio}/{página}/{logo|image}-{al azar}.{jpg|png}`),
  vueltas a codificar con GD (sin metadatos).

## 21. Negocios sin tienda: verticales, calendario y biblioteca (rediseño v2 §11)

- `commercial_calendar_overrides` (`2026_11_28_400100`): id, event_key (la clave del momento de `CommercialCalendar`),
  country (CO, MX o VE), year, starts_on?, ends_on?, disabled, note?, created_by?, timestamps; único por (event_key,
  country, year). Las fechas del calendario comercial que el organizador fija cada año (Hot Sale, El Buen Fin,
  CyberLunes) o que ese año no se hacen; las edita el superadmin en Plataforma → Calendario comercial
  (`/api/platform/calendar`). Sin fila rige la regla del código. Es de la plataforma, no de un espacio de trabajo.
- `workspaces.settings` (sin columnas nuevas): `vertical_defaults` ({vertical, pipeline, industry, applied_at}: lo último
  que dejó ApplyVerticalDefaults) y `calendar_campaigns` ({«clave:año»: id de la campaña} de las campañas creadas desde
  el calendario comercial, para no crearlas dos veces).
- `lead_pipelines.stages`: sin cambio de esquema; el principal nace con el embudo de la vertical (`VerticalCatalog`).
- `templates`: las de WhatsApp de la biblioteca (`library_key` `wa_*`) quedan en `status = draft` con `body_text` (el
  texto propuesto) y `variables` (el mapeo) hasta enlazarse con la aprobada (`wa_template_id`); por clave, los flujos
  solo usan una lista o enlazada con una `wa_templates.status = APPROVED`.

## Avisos (lote 0.4.0, docs/avisos.md)

| Tabla | Para qué | Columnas clave |
|---|---|---|
| `notices` | Centro de avisos de la app, por persona | `workspace_id`, `user_id`, `kind`, `title` y `body` (cifrados), `url`, `subject_type`/`subject_id`, `read_at`; índice (`workspace_id`, `user_id`, `read_at`, `created_at`) |
| `notice_log` | Qué se avisó por cada cita o lead y por qué no salió | `subject_type` (appointment, lead), `subject_id`, `audience` (customer, team), `event`, `channel`, `recipient` (cifrado, enmascarado), `status`, `reason`, `message_id`, `user_id` |
| `notice_preferences` | «Mis avisos» | `user_id` (único por espacio de trabajo), `settings` (JSON por grupo y canal), `phone` (cifrado) |

Retención: 180 días (`igr:retention:purge`). La supresión de un contacto borra los avisos y el registro de sus leads y citas.

## Relación del contacto y leads de los chats (lote 0.4.2)

Un familiar, un amigo, alguien del equipo o un proveedor que escribe por WhatsApp no es un lead (`modulos.md` M03, M11 y M18).

| Tabla | Columna | Para qué |
|---|---|---|
| `contacts` | `relationship` (string 16, null) | Qué es para el negocio: `customer`, `personal` (familia o amigos), `team`, `supplier` o la clave de un tipo propio (`c_…`, 0.11.0); null = sin marcar. Índice (`workspace_id`, `relationship`) |
| `contacts` | `relationship_set_by` (char 26, null), `relationship_set_at` (timestamp, null) | Quién la marcó y cuándo (la auditoría guarda el cambio: `contact.relationship_changed`) |
| `conversations` | `intent_confidence` (decimal 3,2, null) | Confianza de la intención que dejó la clasificación con contexto (`ClassifyInboundMessage`); la intención por palabras del webhook la deja en null |
| `conversations` | `lead_suggested_at` (timestamp, null) | El chat espera «Es lead» o «No es lead» en Leads (modo `suggest`). Índice (`workspace_id`, `lead_suggested_at`) |
| `lead_settings` | `chat_leads` (string 8, `auto`) | «Crear leads de los chats»: `auto`, `suggest` u `off`. La migración deja `off` donde `whatsapp_leads` estaba apagado; `whatsapp_leads` se conserva igual a `chat_leads != off` |

### Embudo para todos (0.41.0)

Migración `2027_02_22_410100_add_lead_won_order` (`modulos.md` M18 «Embudo para todos»).

| Tabla | Columna | Para qué |
|---|---|---|
| `leads` | `won_order_id` (char 26, null) | El pedido pagado que ganó el lead solo (`WinLeadFromOrder`) o que se pagó después de ganarlo a mano (`HandWonLead`, 0.76.0). Con valor, el lead no suma en «Leads ganados» de «Dinero generado» ni manda la conversión offline: la venta ya cuenta como pedido. Índice (`workspace_id`, `won_order_id`) |
| `leads` | `last_win` (json, null; 0.84.0, `2027_11_09_840503`) | La venta de un lead que salió de una etapa ganada, mientras está fuera: `{at, left, value, order?, by_payment?}` (cuándo se ganó, cuándo salió, cuánto valía y el pedido que la pagó). Sirve para saber si al volver a ganarse es la misma venta. Sin datos personales |
| `leads` | `won_by_payment` (boolean, falso; 0.85.0, `2027_11_16_850401`) | Lo ganó un pago: en las ventas cuenta lo que ha pagado, cada cobro en su fecha, y no `value_ws`. Falso si lo ganó el equipo a mano (cuenta su valor en `won_at`) o un pedido (cuenta el pedido). La migración lo prende en los que ya tenían cobros pagados (`counts_in = lead`) y el equipo no había ganado antes |
| `lead_settings` | `win_on_order` (boolean, `true`) | «Pasa a «Compró» cuando paga un pedido» |

### El agente por etapa del embudo (0.46.0)

Migración `2027_03_30_460100_add_lead_stage_rules` (`modulos.md` M18 «El agente por etapa del embudo»). Sin datos personales.

| Tabla | Columna | Para qué |
|---|---|---|
| `lead_pipelines` | `stage_rules` (json, null) | `{stages: {clave: {goal, questions, advance_when, stale_days}}, qualified?}`: lo de cada etapa abierta —qué hace la IA, las preguntas en orden, cuándo pasa un lead a ella y a los cuántos días está quieto— y la etapa que cuenta como lead calificado para los anuncios (`qualified`; `none` = ninguna; sin la clave, `qualified` si el embudo la tiene). Aparte de `stages`, así editar las etapas no lo pierde (`StageRules::keepFor` deja solo las que siguen abiertas). Desde la 0.92.0 también `asks`: `{clave: [{field, must, since}]}`, los datos que pide la etapa a quien mueve un lead (`Close\StageAsks`) |
| `leads` | `qualified_conversion_at` (timestamp, null) | Cuándo salió el aviso de lead calificado (`QualifiedLead`, `Jobs\SendQualifiedLead`): una vez por lead |

`conversation_events` suma el tipo `lead_stage` (`{from, to, label, reason}`, actor `ai`) y `lead_activities` el `why` del tipo `stage` y la actividad `conversion` con `kind = qualified`.

### Pedidos desde el chat (0.48.0)

Migración `2027_04_13_480100_create_order_actions` (`modulos.md` M11 «Pedidos desde el chat»). El modelo usa `BelongsToWorkspace`.

`order_actions` (prefijo `oac`): lo que el equipo, el agente con IA o la respuesta automática de la contraentrega piden hacer con un pedido y que el cliente confirma con un botón antes de que el sitio lo haga.

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | `oac_…` (también en los botones: `oac:{id}:y\|n`) |
| `workspace_id`, `order_id` | char 26 | Índice `order_actions_ws_order_idx` (con `kind` y `status`): una sola abierta por pedido y tipo |
| `contact_id`, `conversation_id` | char 26, null | La persona y el chat por donde se preguntó. Índice `order_actions_ws_contact_idx` |
| `kind` | varchar 12 | `cancel`, `address` o `prepay` (contraentrega a pago anticipado) |
| `status` | varchar 12 | `asked` → `done`, `declined`, `expired`, `failed` o `withdrawn`; en `prepay`, `asked` → `link_sent` → `paid` o `reverted`. Índice `order_actions_status_expires_idx` (con `expires_at`) |
| `requested_by` | varchar 40 | `usr_…`, `ai` o `auto` |
| `payload` | text, null, **cifrado** | La dirección nueva o el descuento del pago anticipado; se borra al terminar |
| `total`, `discount` | decimal 14,2, null | El total del pedido al pedirlo y el descuento del pago anticipado (las cifras de `OrderActionStats`) |
| `currency` | char 3, null | — |
| `message_id` | char 26, null | La pregunta con los botones |
| `reason` | varchar 64, null | Por qué falló (el código del plugin, p. ej. `shipped`, `paid` o `not_allowed`; `site_off`, `window` o `send` del hub) |
| `expires_at`, `answered_at`, `done_at` | timestamp, null | Cuándo vence la pregunta o el enlace, cuándo respondió el cliente y cuándo terminó |

Sin migración: `workspaces.settings.orders` guarda `{prepay: {enabled, discount_type: percent|fixed|none, discount_value, hours}, cod_cancel}` (`OrderActions::DEFAULTS`). `conversation_events` suma `order_action` (`{action, kind, status, number, reason?}`). La exportación de una persona incluye sus `order_actions` sin el `payload`; borrarla las borra y fusionar contactos las pasa al que queda.

### Cobros sin WooCommerce (0.51.0)

Migración `2027_05_11_510100_create_payment_links` (`modulos.md` M11 «Cobrar sin tienda» y M18). Los dos modelos usan
`BelongsToWorkspace`.

`payment_accounts` (prefijo `pya`): la cuenta de Mercado Pago o de Wompi de cada negocio, una por pasarela (único
`payment_accounts_ws_provider_unique`: `workspace_id`, `provider`).

| Columna | Tipo | Para qué |
|---|---|---|
| `id`, `workspace_id` | char 26 | `pya_…` |
| `provider` | varchar 20 | `mercadopago` o `wompi` |
| `name` | varchar 120, null | El nombre de la cuenta en la pasarela (el apodo de Mercado Pago o el comercio de Wompi) |
| `mode` | varchar 12 | `production` o `test`, según la llave |
| `config` | text, cifrado | Las llaves: `access_token` (Mercado Pago) o `public_key`, `private_key` y `events_secret` (Wompi). Nunca salen en la API |
| `external_id` | varchar 64, null | El usuario de Mercado Pago o el comercio de Wompi |
| `currency`, `country` | char 3, char 2 null | La moneda y el país de la cuenta; la moneda debe ser la del negocio |
| `is_default` | bool | La que se usa si no se elige otra; la primera que se conecta |
| `status`, `last_error` | varchar 12, varchar 255 null | `active` o `error` (la pasarela rechazó la llave al cobrar o en un aviso) |
| `last_event_at` | timestamp, null | El último aviso de la pasarela que llegó a la URL de la cuenta |
| `created_by` | char 26, null | Quién la conectó |

`payment_links` (prefijo `pyl`): cada enlace de pago o anticipo que salió desde un chat o un lead. Índices
`payment_links_ws_contact_idx` (`workspace_id`, `contact_id`), `payment_links_ws_lead_idx` (`workspace_id`, `lead_id`),
`payment_links_ws_status_idx` (`workspace_id`, `status`, `paid_at`), `payment_links_status_created_idx` (`status`,
`created_at`, para la revisión periódica), `payment_links_account_external_idx` (`payment_account_id`, `external_id`) y
`payment_links_ws_id_idx` (`workspace_id`, `id`, la pantalla «Cobros», 0.81.0).

| Columna | Tipo | Para qué |
|---|---|---|
| `id`, `workspace_id`, `payment_account_id` | char 26 | `pyl_…` y la cuenta que lo creó (null solo en los `manual`) |
| `provider` | varchar 20 | La pasarela, o `manual` (0.82.0: pagado en el negocio; nace pagado, sin enlace ni cuenta) |
| `contact_id`, `conversation_id`, `lead_id`, `message_id` | char 26, null | La persona, el chat, el lead y el mensaje con el enlace |
| `kind` | varchar 10 | `payment`, `deposit` (anticipo) o `balance` (0.82.0: lo que faltaba de una cita que se reservó con un anticipo) |
| `concept` | varchar 120 | Qué se cobra; lo escribe el equipo |
| `amount`, `currency` | decimal 14,2, char 3 | El valor pedido, en la moneda de la cuenta |
| `url`, `external_id` | varchar 500, varchar 64, null | El enlace y la preferencia de Mercado Pago o el enlace de Wompi |
| `status` | varchar 12 | `pending`, `paid`, `expired`, `cancelled` o `refunded` (0.69.9: pagado y después devuelto, anulado o con contracargo; deja de contar como venta y conserva `paid_*`) |
| `expires_at` | timestamp, null | Hasta cuándo se puede pagar (72 horas por defecto, hasta 30 días) |
| `paid_at`, `paid_amount`, `provider_payment_id`, `payment_method` | null | Lo que dice la pasarela al consultar el pago: fecha, monto, ID y medio (PSE, Nequi, tarjeta…) |
| `counts_in` | varchar 8, null | Dónde cuenta el dinero al pagarse: `lead` (es de ese lead: si lo ganó un pago, suma en la fecha del pago; si lo ganó el equipo a mano, ya va en su valor, 0.85.0) o `charge` (venta desde conversaciones sin lead). Un `lead` cuyo lead ya no está ganado, o que lo ganó un pedido, cuenta como cobro (0.84.0) |
| `created_via`, `created_by` | varchar 10, char 26 null | `inbox`, `lead` o `api` (0.80.0: otro sistema), y quién lo creó |
| `checked_at` | timestamp, null | La última vez que el hub buscó el pago en la pasarela sin aviso |
| `review_reason`, `received_amount` | varchar, decimal 14,2, null | Por qué hay que revisarlo a mano (llegó un pago por menos o repetido) y cuánto llegó (0.81.0, `2027_10_19_810301`) |
| `refunded_amount` | decimal 14,2, null | Lo que se devolvió a medias de un cobro que sigue pagado (0.84.0, `2027_11_09_840506`): `paid_amount` es lo que queda, que es lo que cuenta como venta. Null si no se devolvió nada o si se devolvió completo (ahí manda `status = refunded` y `paid_amount` guarda todo lo que pagó) |
| `reminded_at` | timestamp, null | El último «Recordar» (0.81.0): uno por enlace y por día |
| `balance_for`, `note` | char 26 null, text null | La cita cuyo saldo paga (0.82.0, índice con `status`; nunca lleva `booking_id`) y la nota de un pago en el negocio, cifrada |
| `package_purchase_id` | char 26, null | El paquete de sesiones que paga (0.83.0): es la única fila de dinero de ese paquete |
| `sales_quote_id`, `sales_quote_version` | char 26, smallint, null | La cotización que paga y en qué versión iba (0.92.0, índice `payment_links_sales_quote`). Los crea solo `SalesQuotes\QuoteCharge`; `created_via = quote` si lo pidió el cliente en su página o si el equipo anotó lo que pagó por fuera |

No guarda datos del pagador. `conversation_events` suma `payment_link` (`{link, status, amount, currency, kind,
provider, concept, method?, left?}`; `left` es lo que queda si devolvieron solo una parte, 0.84.0). La exportación de una persona incluye sus `payment_links` sin la URL; borrarla quita la
persona, el chat, el lead, el mensaje y la URL, deja el concepto en «—» y cancela los pendientes (el dinero ya pagado
sigue contando); fusionar contactos los pasa al que queda. Desde la 0.69.9, borrar a la persona o desconectar la cuenta
también desactiva en la pasarela los pendientes sin vencer (`CancelLinksAtGateway`, sin frenar si no responde), y
`conversation_events.payment_link` puede llevar `status = refunded`.

### Formularios de WhatsApp (0.52.0)

Migración `2027_05_18_520100_create_chat_forms` (`modulos.md` M11 «Formularios de WhatsApp»). Los dos modelos usan
`BelongsToWorkspace`.

`wa_forms` (prefijo `wfm`): cada formulario publicado en Meta (WhatsApp Flows) por número oficial. Índice
`wa_forms_lookup_idx` (`workspace_id`, `channel_account_id`, `kind`, `source_id`).

| Columna | Tipo | Para qué |
|---|---|---|
| `id`, `workspace_id`, `channel_account_id` | char 26 | `wfm_…` y el número oficial donde se publicó |
| `kind` | varchar 12 | `booking` (uno por número), `quote` (uno por cotizador) o `qualify` (uno por juego de preguntas) |
| `source_id` | char 26, null | El cotizador o el juego de preguntas; null al agendar (el servicio va en cada envío) |
| `fingerprint` | char 64 | La huella del JSON publicado: si cambia, se publica uno nuevo y el anterior pasa a `retired` |
| `meta_flow_id` | varchar 64, null | El ID del formulario en Meta |
| `status`, `last_error` | varchar 12, varchar 500 null | `published`, `failed` (Meta lo rechazó; el motivo en palabras) o `retired` (dado de baja en Meta) |
| `published_at` | timestamp, null | Cuándo quedó publicado |

`chat_form_sends` (prefijo `cfs`): cada formulario que salió en un chat. Su ID público es el `flow_token` con el que
Meta devuelve la respuesta: una respuesta con el código de otra persona o de otro negocio no se aplica. Índices
`chat_form_sends_ws_conversation_idx` (`workspace_id`, `conversation_id`) y `chat_form_sends_ws_contact_idx`
(`workspace_id`, `contact_id`).

| Columna | Tipo | Para qué |
|---|---|---|
| `id`, `workspace_id`, `conversation_id`, `contact_id`, `wa_form_id` | char 26 | `cfs_…`, el chat (null si salió en una plantilla y todavía no hay chat, 0.81.0), la persona y el formulario publicado |
| `kind`, `source_id` | varchar 12, char 26 null | El tipo y el servicio, el cotizador o el juego de preguntas |
| `message_id` | char 26, null | El mensaje con el formulario |
| `data` | text, cifrado | Lo que se le mostró: el servicio y los horarios ofrecidos, o las preguntas con sus opciones |
| `status` | varchar 12 | `sent`, `answered` o `failed` (no salió) |
| `result` | json, null | Sin datos personales: `{outcome, quote?, lead?}` (`booking`, `no_slot`, `quoted`, `qualified`, `invalid`, `no_lead`, `source`, `error`) |
| `actor`, `created_by` | varchar 8, char 26 null | `team` (y quién lo mandó) o `auto` (una automatización o una plantilla, 0.81.0); la IA no manda formularios |
| `answered_at` | timestamp, null | Cuándo llegó la respuesta |

Lo que respondió la persona queda en el mensaje entrante (`messages.payload.form`, cifrado como todo el `payload`), con un
resumen legible en el texto. `conversation_events` suma `chat_form` (`{kind, status, name, send, outcome?}`). La
exportación de una persona incluye sus formularios (tipo, estado y fechas); borrarla los borra; fusionar contactos los
pasa al que queda.

### Comentarios (0.53.0)

`social_comments` (prefijo `smc`, migración `2027_05_19_530100_create_social_comments`): cada comentario de otra persona
en una publicación de la página de Facebook o de la cuenta de Instagram conectada, para la pantalla «Comentarios».
Columnas: `workspace_id`, `channel_account_id`, `network` (`facebook`|`instagram`), `external_id` (el ID del comentario
en Meta), `post_id`, `parent_external_id` (si responde a otro comentario), `author_id` (el ID de quien comenta en el
ámbito de la app), `author_name` y `body` (**cifrados**), `status` (`open`, `done`, `removed`), `hidden`, `keyword` (la
palabra de la regla que respondió por privado), `private_replied_at`, `private_replied_by` (null: la respuesta automática),
`contact_id` y `conversation_id` (desde que se le escribió por privado), `reply_body` (**cifrado**), `reply_external_id`,
`replied_by` (null: se contestó desde Facebook o Instagram), `replied_at`, `post` (JSON `{url, text, image}`: lo público de
la publicación), `commented_at` y las fechas. Única por (`channel_account_id`, `external_id`): un webhook repetido no
duplica y la misma página en dos espacios de trabajo deja una fila en cada uno. Índices (`workspace_id`, `status`,
`commented_at`), (`workspace_id`, `contact_id`) y (`channel_account_id`, `post_id`). Exportar, borrar y unir contactos
los incluyen (los ligados a la persona y los del mismo `author_id` en esas cuentas); se purgan a los 730 días, como los
mensajes. En `channel_accounts.config`: `comments.subscribed_at` (desde cuándo llegan) y nada de las preguntas
sugeridas, que viven en Meta. Lo de la IA (0.65.0): `ai_status`, `ai_reason`, `ai_intent`, `ai_public_draft` y
`ai_private_draft` (**cifrados**), `ai_at`, `reply_by_ai` y `private_by_ai`; qué hace en cada cuenta, en
`channel_accounts.config.comment_ai`; y desde la 0.86.0, cómo responde en todas, en `comment_ai_styles` (abajo).

### Avisos del navegador a compradores (0.57.0)

Migraciones `2027_06_15_570100_create_shopper_push_subscriptions` y `2027_06_15_570110_add_push_to_product_watches`
(`modulos.md` M07, M09 y M16; `cumplimiento.md` §10.8). No es la tabla `push_subscriptions` de la bandeja (los avisos de
la PWA a los asesores): esta es de los compradores de la tienda.

| Tabla | Columna | Para qué |
|---|---|---|
| `shopper_push_subscriptions` (nueva, ID `sps_…`, `BelongsToWorkspace`) | `site_id`, `contact_id?`, `anonymous_id?` | Una suscripción por navegador y sitio. `anonymous_id` es el `aid` del tracker; `contact_id` se liga cuando ese navegador ya es de alguien (al suscribirse o después, por la identidad) |
| | `endpoint` (text, **cifrado**) y `endpoint_hash` (char 64) | La dirección del servicio de push del navegador; el hash es su HMAC con la clave de la app, para encontrarla sin descifrar. Único (`site_id`, `endpoint_hash`). Solo se aceptan los servicios de `PushEndpoint::HOSTS` (Google, Mozilla, Microsoft y Apple), con https |
| | `keys` (text, **cifrado**) | `{p256dh, auth}` del navegador, para cifrar cada aviso (aes128gcm) |
| | `browser`, `platform` | La familia del navegador (`chrome`, `edge`, `firefox`, `samsung`, `opera`, `other`) y del sistema (`android`, `windows`, `mac`, `linux`, `other`). El user agent no se guarda |
| | `source` | Dónde dio el permiso: `cart`, `watch` o `prompt` |
| | `consent` (json) | La prueba del permiso: `{text, page_url, granted_at}` (el texto mostrado, la página sin consulta y la fecha) |
| | `status`, `ended_at?` | `active`, `expired` (el servicio respondió 404 o 410) o `unsubscribed` («No quiero más avisos» o el `/push/off` del navegador). Una baja no vuelve sola a `active` |
| | `last_sent_at?`, `last_clicked_at?`, `failures` | El último envío y el último clic (para el panel) y los fallos seguidos del servicio |
| | Índices | (`workspace_id`, `contact_id`), (`workspace_id`, `anonymous_id`) y (`workspace_id`, `status`, `created_at`) |
| `product_watches` | `contact_id` pasa a **opcional** | Un «Avísame» por el navegador puede no tener contacto: quien lo pidió no dejó correo ni WhatsApp |
| | `push_subscription_id` (char 26, null), índice (`workspace_id`, `push_subscription_id`) | La suscripción por la que se avisa cuando `channel = push`. Si al avisar la suscripción ya venció o se dio de baja, la vigilancia se cancela |

Sin migración:
- La cuenta de cada sitio va en `channel_accounts`: `channel = push`, `provider = web_push`, `external_id` = el sitio,
  `config` (cifrado) = `{vapid: {public, private}, subject, rate_limited_at?}`. Las llaves VAPID son propias de cada
  sitio y se crean la primera vez que hacen falta; la privada nunca sale del hub ni va a un log. No aparece en Ajustes →
  Canales.
- `workspaces.settings.push` = `{enabled, ask: {cart, watch}, prompt: {title, body, accept, dismiss}}` (apagado de
  fábrica; `ShopperPush::settings`).
- `commerce_settings.watches`: `channels` admite `push`, `templates.<tipo>.push` = `{title, body}` y `push_set` (con los
  ajustes de antes, sin `push_set`, `push` queda encendido; solo se usa si el sitio tiene los avisos prendidos).
- `messages` con `channel = push`: `to` es el ID de la suscripción (`sps_…`), no un dato personal; `contact_id` puede ser
  null (vigilancias sin contacto). El aviso que se mandó va en `payload.push` (`title`, `body`, `url` ya rastreada, `image?`,
  `ttl`, `topic?`) y el texto en `payload.text`.
- Consentimiento: `consent_events` y `contact_consents` con `channel = push`, `purpose = marketing`; fuentes `push:cart`,
  `push:watch` y `push:prompt` (permiso) y `push:off` (baja).
- Exportar, borrar y unir contactos incluyen las suscripciones (la exportación, sin el endpoint ni las llaves; el borrado,
  también las de sus navegadores por `anonymous_id` y los «Avísame» que iban por ellas); la retención borra las vencidas o
  dadas de baja a los 30 días de `ended_at` (`ShopperPush::RETENTION_DAYS`).

### Códigos únicos de afiliados y compras en el local (0.56.0)

Migración `2027_06_01_560200_add_affiliate_unique_codes` (`modulos.md` M13 y M14).

| Tabla | Columna | Para qué |
|---|---|---|
| `affiliates` | `unique_codes` (json, null) | «Un código distinto por cada visita»: `{enabled, kind: percent\|fixed_cart\|free_shipping, amount, expires_in_days}`. Null o `enabled: false` = apagado (por defecto). Lo lee `Referrals\Support\UniqueCodes` |
| `coupons_issued` | `visitor_hash` (char 64, null) | HMAC-SHA256 (con la clave de la app) del `anonymous_id` al que se le dio el código, nunca el valor en claro, para devolverle el mismo mientras siga activo y sin usar. Solo lo llenan los cupones `source_type: affiliate` (`source_id` = el afiliado); la búsqueda va por el índice (`workspace_id`, `source_type`, `source_id`) |

Sin migración:
- `loyalty_programs.earn_rules.in_store` `{enabled, max_amount}` (`Loyalty\Support\InStore`): «Sumar compra en el local» desde la bandeja. Apagado por defecto y no se enciende sin `max_amount`.
- `loyalty_ledger.reason`: `in_store` (la suma, confirmada, `ref_type: in_store`, clave `in_store:{contacto}:{clave del panel}`) e `in_store_void` (la anulación, un débito con `ref_type: ledger`, `ref_id` = la suma y clave `in_store_void:{id}`, sin `parent_id` para que se vea en el historial).
- El valor y la nota de la compra no tienen columna: van en el registro de actividad (`audit_logs`, `loyalty.in_store_credited`, la nota con `Pii::scrub`). La pantalla de puntos del contacto los lee de ahí.

### Ventas que se quedaron en los chats (0.50.0)

Migración `2027_05_04_500100_add_lost_sales` (`modulos.md` M11 «Ventas que se quedaron en los chats»).

| Tabla | Columna | Para qué |
|---|---|---|
| `conversations` | `purchase_intent_at` (timestamp, null) | La hora del último mensaje que el clasificador marcó con intención de compra y confianza de 0,6 o más (`ClassifyInboundMessage`); nunca se borra. La migración la llena con la intención guardada. Índice `conversations_ws_purchase_idx` (`workspace_id`, `purchase_intent_at`) |

`chat_recoveries` (prefijo `rcv`): cada mensaje enviado para recuperar una venta desde la lista (`SendOneByOne`). El modelo usa `BelongsToWorkspace`.

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | `rcv_…` |
| `workspace_id`, `contact_id` | char 26 | Índices `chat_recoveries_ws_sent_idx` (`workspace_id`, `sent_at`) y `chat_recoveries_ws_contact_idx` (`workspace_id`, `contact_id`) |
| `conversation_id` | char 26, null | El chat que se quedó |
| `cause` | varchar 20 | `no_reply`, `unpaid_order`, `cart_sent`, `slow_reply`, `complaint` o `went_quiet` |
| `value_ws` | decimal 14,2, null | Lo que valía, en la moneda del negocio |
| `channel` | varchar 12, null | Por dónde salió |
| `message_id`, `user_id` | char 26, null | El mensaje y quién lo envió |
| `sent_at` | timestamp | Cuándo salió. Lo recuperado es el primer pedido pagado en los 7 días siguientes (`LostSales::recovered`) |

La exportación de una persona incluye sus `chat_recoveries` (causa, valor, canal y fecha); borrarla las borra y fusionar contactos las pasa al que queda.

### Envíos (0.49.0)

Migración `2027_04_20_490100_create_order_shipments` (`modulos.md` M11 «Envíos»). El modelo usa `BelongsToWorkspace`.

`order_shipments` (prefijo `shp`): el envío de un pedido, con lo que mandó la tienda (`shipment.updated`) o el estado del pedido.

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | `shp_…` |
| `workspace_id`, `site_id` | char 26 (`site_id` null) | — |
| `order_id` | char 26, null | El pedido. Null mientras la guía no se une a su pedido (llegó antes que el pedido). Índice `order_shipments_ws_order_idx` |
| `order_external_id`, `order_number` | varchar 64, null | El ID del pedido en el sitio y su número visible |
| `contact_id` | char 26, null | La persona del pedido. Índice `order_shipments_ws_contact_idx` |
| `carrier`, `tracking_number`, `tracking_url` | varchar 100, 100 y 2048, null | La transportadora, la guía y su enlace (http o https) |
| `tracking_key` | varchar 100, null | La guía en mayúsculas y sin espacios, para encontrarla. Índice `order_shipments_ws_tracking_idx` |
| `status` | varchar 20 | `created`, `shipped`, `in_transit`, `out_for_delivery`, `delivered`, `exception`, `returned` o `canceled`. Nunca retrocede en el camino `created` → `delivered`; `exception`, `returned` y `canceled` pueden llegar en cualquier momento. Índice `order_shipments_ws_status_idx` (con `updated_at`) |
| `status_detail` | varchar 200, null | El estado original cuando no coincide |
| `source` | varchar 12 | `store` (el plugin de seguimiento) o `status` (el estado del pedido) |
| `events` | text, null, **cifrado** | Los movimientos `[{status, detail, at, source}]`, hasta 30 |
| `notified` | json, null | `{estado: hora}`: los estados que ya dispararon `shipment.status_changed` (uno por estado) |
| `last_event_at`, `shipped_at`, `delivered_at` | timestamp, null | — |

Sin migración: `workspaces.settings.shipping` guarda `{completed_means: none|shipped|delivered}` (`ShippingSettings`): qué significa «Completado» en la tienda. La exportación de una persona incluye sus envíos sin los movimientos; borrarla borra sus envíos y fusionar contactos los pasa al que queda.

### Atención medible (0.47.0)

Migración `2027_04_06_470100_add_attention_tracking` (`modulos.md` M11 «Atención medible»). Sin datos personales.

`inbox_presence_sessions`: cuándo cada persona tuvo la bandeja abierta y «Disponible» (`InboxPresence::track`; las horas conectadas de Métricas salen de `Queries\ConnectedTime`). Se borra a los 400 días de `last_seen_at` (`igr:retention:purge`).

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | bigint | — |
| `workspace_id`, `user_id` | char 26 | Índices `presence_sessions_open` (`workspace_id`, `user_id`, `ended_at`) y `presence_sessions_period` (`workspace_id`, `started_at`) |
| `started_at` | timestamp | El primer latido de la sesión |
| `last_seen_at` | timestamp | El último latido; se escribe como mucho cada 50 s |
| `ended_at` | timestamp, null | Cuándo terminó: al quedar «No disponible» o, si pasan 3 minutos sin latido, en su `last_seen_at`. Abierta, cuenta hasta `last_seen_at` |

| Tabla | Columna | Para qué |
|---|---|---|
| `conversations` | `response_late_at` (timestamp, null) | La espera en curso pasó el tiempo máximo de respuesta (`WatchResponseTime`); la marca vale mientras la espera (`WaitingChats::clock`) sea anterior (`ServiceLevel::isLate`) |
| `conversations` | `person_since` (timestamp, null; 0.88.0, `2027_11_19_880304`) | Con `ai_hold = handoff`: desde cuándo espera a una persona el chat que la IA pasó, aunque ella le siga contestando y quite `awaiting_since`. Fuera de un traspaso no dice nada: se lee con `WaitingChats::clock` (el reloj de la respuesta) o `WaitingChats::sinceSql` (el orden de la bandeja, «Ahora», el Inicio y la agencia) |
| `conversations` | `idle_reminded_at` (timestamp, null) | Cuándo salió «¿Sigues ahí?» (`CloseIdleChats`); uno posterior al último mensaje del cliente cuenta como ya recordado. Índice `conversations_idle_scan` (`workspace_id`, `status`, `awaiting_since`, `last_outbound_at`) |

Sin migración: `workspaces.settings.inbox.service` guarda `{response: {enabled, minutes, hours_only, reassign}, rating: {enabled}, idle: {enabled, remind, remind_hours, close_hours, text}}` y `settings.frequency` suma `skip_complaints` y `pause_active_chat` (`ChatGuard`, los dos encendidos si faltan). `conversation_events` suma `response_late` (`{minutes, user?}`, actor `system`) y `rating_asked`; `visitor_rating` suma `user` (a quién se atribuye), `ai` y `via` (`web` en el chat de la web); el cierre por inactividad es `status` con `reason = idle`.

### El equipo en orden (0.88.0)

`inbox_statuses` (migración `2027_11_19_880301`): en qué anda cada persona que atiende (`Support\TeamStatus`). Una fila por persona y negocio que **se reemplaza** con cada cambio: no hay historial ni duración de las pausas (docs/cumplimiento.md §10.10). Sin fila, manda el latido de la app. Se borra cuando la persona sale del equipo (`ReleaseMember`).

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | — |
| `workspace_id`, `user_id` | char 26 | Única `inbox_statuses_person` |
| `status` | varchar 16 | `available`, `pause`, `lunch`, `meeting`, `off` o `absent` («Ausente», que solo pone la app) |
| `back_at` | timestamp, null | A qué hora dijo que volvía (`pause`, `lunch` y `meeting`) |
| `set_by` | char 26, null | Quién lo puso: ella, alguien que administra, o null si fue la app |
| `since` | timestamp | Desde cuándo vale lo de ahora: con `status` y `back_at` da la versión que evita pisar un cambio que no se había visto |

`inbox_transfers` (migración `2027_11_19_880302`): cada vez que en «Ahora» se pasan los chats de una persona o se reparte la cola (`Actions\TransferChats`). Guarda la lista para hacerlo por tandas y poder deshacerlo; solo identificadores. Se borra a los 30 días (`igr:retention:purge`): la historia de cada chat ya dice quién lo pasó.

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | Público `itr_…` |
| `workspace_id` | char 26 | Índice `inbox_transfers_recent (workspace_id, created_at)` |
| `from_user_id`, `team_id` | char 26, null | De quién eran, o de la cola de qué equipo; los dos vacíos: de los que esperaban sin asignar |
| `to_user_id` | char 26, null | A quién se le pasan; vacío: se reparten |
| `status` | varchar 12 | `running`, `done`, `failed` (se cortó: los que faltaban siguen como estaban), `undoing` o `undone` |
| `conversation_ids`, `total`, `position` | json, int, int | Los chats, fijos desde que se pide, y por cuál va |
| `moved`, `moved_count` | json, int | Con quién quedó cada uno y su línea en la historia: con eso se sabe si alguien lo tocó antes de deshacer |
| `unplaced`, `undone` | int | Los que no cupieron con nadie y los que volvieron al deshacer |
| `requested_by`, `finished_at` | char 26; timestamp, null | Quién lo pidió y cuándo terminó |

`inbox_queue_watches` (migración `2027_11_19_880303`): quién pidió «Avísame» en «Ahora». Una fila por persona y negocio (`inbox_queue_watches_person`): `chats` (5), `minutes` (15) y `notified_at` (como mucho un aviso por hora). Sin fila no hay aviso. Se borra al apagarlo, cuando la persona deja de ver todos los chats o sale del equipo.

`inbox_bulk_sends` (migración `2027_11_19_880102`): cada respuesta rápida que se manda a varios chats (`Actions\SendToChats`). Dice en qué va para seguir donde iba si el servidor se cae, y a quién no le llegó. **Sin datos de los clientes:** los identificadores de los chats y de los mensajes; el texto guardado es el de la respuesta, con sus variables sin llenar. Se borra a los 30 días (`igr:retention:purge`).

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | Público `ibs_…` |
| `workspace_id`, `user_id` | char 26 | Quién la mandó. Índice `inbox_bulk_sends_recent (workspace_id, user_id, created_at)` |
| `quick_reply_id`, `reply` | char 26, null; json | Qué respuesta y cómo era al enviarla: `{title, body, attachment, location, steps}`. En «Responderles a todos» (0.93.0, `2027_11_24_930203`) la primera va vacía y `reply` lleva el mensaje escrito en el momento y el problema (`incident`) |
| `request_key` | char 36, null | La clave del panel: dos toques son un solo envío. Única `inbox_bulk_sends_once` con `workspace_id` |
| `status` | varchar 12 | `running`, `done` o `stopped` («Parar») |
| `items`, `total` | json, int | Por chat: `state` (`waiting`, `sending`, `sent` o `skipped`), `reason` y `detail` si no salió (`Support\BulkRecipients`), `message`, lo que faltó de los pasos (`missing`), a quién pasó (`to`, `queued`) y, mientras espera, `account`, `seen` y `attempts` |
| `next_at` | timestamp, null | Hasta cuándo se le espera: si pasó, `igr:inbox:later` lo retoma. Índice `inbox_bulk_sends_due (status, next_at)` |
| `finished_at` | timestamp, null | Cuándo terminó; parado, cuando acaba el que iba saliendo |

Sin migración: en `conversation_events`, `status` suma `until` (hasta cuándo se pospuso el chat; si ya estaba en espera, `from` y `to` son `pending`) y `survey: false` (se cerró junto con otros: no se le pregunta cómo lo atendimos). Cómo estaba cada chat antes de cambiar varios a la vez no va en una tabla: queda 2 minutos en caché, para «Deshacer» (`Support\ChatSnapshot`).

`conversation_mentions` (migración `2027_11_19_880201`, prefijo `cmt`): a quién nombraron con «@» en una nota interna. Mientras no venza, esa persona puede abrir **ese** chat (`Inbox\Support\ChatAccess`, la única que lee la tabla para eso). Se une y se borra con el chat (`ContactTables::CHATS`, `DeleteContactData`); no entra en la exportación de la persona, como las notas internas.

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | Público `cmt_…` |
| `workspace_id`, `conversation_id`, `note_id` | char 26 | El chat y la nota. Índice `conversation_mentions_chat (conversation_id)` |
| `user_id` | char 26 | A quién. Única `conversation_mentions_person (note_id, user_id)`: una vez por nota, aunque la nombren a ella y a su equipo |
| `mentioned_by`, `team_id` | char 26, null | Quién la nombró, y el equipo si le llegó por él |
| `seen_at` | timestamp, null | Cuándo tuvo el chat a la vista: el número de «Te nombraron» |
| `expires_at` | timestamp, null | 30 días; se adelanta a hoy cuando sale del equipo o deja de atender. Índice `conversation_mentions_active (workspace_id, user_id, expires_at)` |

`conversation_notes.mentions` (json, null): los nombres como quedaron escritos, `[{label, user}|{label, team}]`, para resaltarlos aunque la persona cambie de nombre o se vaya.

`conversations` gana cómo terminó el chat (migración `2027_11_19_880202`): lo de su **último** cierre, que se conserva si se vuelve a abrir hasta que se cierra de nuevo. Solo lo escribe `UpdateConversation`.

| Columna | Tipo | Para qué |
|---|---|---|
| `outcome` | varchar 24, null | La clave del resultado (`Inbox\Outcomes\CloseOutcomes`); null con `outcome_at` = se cerró sin decirlo. Índice `conversations_outcome (workspace_id, outcome, outcome_at)` |
| `outcome_at` | timestamp, null | Cuándo se cerró; null = se cerró antes de la 0.88.0 y no sale en las cifras. Índice `conversations_closed (workspace_id, outcome_at)` |
| `outcome_by` | varchar 32, null | Quién lo cerró: una persona, `ai`, `system` (la inactividad) o `flow` (una automatización, 0.93.0) |

Sin migración: `workspaces.settings.inbox.close` guarda `{mode: ask|skip|required, outcomes?: [{key, name?, color, archived?}]}`; sin `outcomes` valen los seis de fábrica, y el nombre de fábrica no se guarda. `conversation_events` suma en `status` el resultado (`outcome`, y `outcome_name` con el nombre de ese día) y `outcome_before` (lo que decía antes, para «Deshacer»), y el tipo `outcome` (alguien lo corrigió en un chat ya cerrado).

`ai_conversation_scores`, desde la 0.88.0 (migración `2027_11_19_880402`, `Inbox\Quality`): de quién es la nota de cada chat y lo que se conversó sobre ella. Va en la exportación (la nota y su motivo; del comentario, solo que existe) y se borra con los datos de la persona.

| Columna | Tipo | Para qué |
|---|---|---|
| `user_id`, `people_at` | char 26, null; timestamp, null | A nombre de quién queda (`ScorePeople`) y cuándo se supo. Con `people_at` y sin `user_id`, no es de nadie; sin `people_at`, es de antes de la 0.88.0 y la completa `igr:quality:people` |
| `evidence_message_id` | char 26, null | El mensaje que explica la nota. Nunca una copia de lo que dice |
| `comment`, `commented_by`, `commented_at` | text cifrado; char 26; timestamp | Lo que le escribió quien administra. Se borra a los 180 días |
| `reply`, `replied_at` | text cifrado; timestamp | Lo que contestó la persona. Se borra con el comentario |
| `recheck`, `recheck_note`, `recheck_at`, `rechecked_by`, `rechecked_at` | varchar 8; text cifrado; timestamp; char 26; timestamp | Si pidió que la revisaran: `asked`, `kept` (se queda) o `removed` (ya no cuenta). La nota de texto se borra a los 180 días |
| `excluded_by`, `excluded_at` | char 26; timestamp | «Esta nota no cuenta»: fuera de todo promedio (`ConversationScore::counted()`) |

`inbox_held_sends` (migración `2027_11_19_880401`): lo que alguien mandó desde el editor y todavía puede deshacer (`Actions\HeldSends`). Va en la unión de contactos, la exportación y el borrado de los datos de la persona. Se borra al día siguiente de salir o deshacerse y a la semana si no pudo salir, con su archivo si ningún mensaje lo usa (`igr:inbox:held`).

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | Interno `ihs_…`; la pantalla usa `client_id` |
| `workspace_id`, `conversation_id`, `user_id` | char 26 | De quién y en qué chat. Índice `(workspace_id, conversation_id, status)` |
| `client_id` | char 36 | El que le puso la pantalla. Único con `workspace_id`: el mismo pedido dos veces guarda uno solo |
| `items` | mediumtext, cifrado, null | Las partes que faltan (texto, archivo o ubicación), con el `client_id` de cada una. Se vacía al salir |
| `keep_ai` | bool | «Que siga la IA» |
| `quick_reply_id` | char 26, null | La respuesta rápida que se usó (migración `2027_11_19_880403`): lo que hace además con el chat corre cuando salió todo |
| `status` | varchar 12 | `held` (esperando), `releasing` (saliendo), `sent`, `undone` o `failed` |
| `clicked_at`, `release_at` | timestamp(3) | La hora del clic, con la que queda en el chat, y cuándo sale. Índice `(status, release_at)` |
| `locked_until` | timestamp(3), null | El proceso que lo está mandando lo tiene hasta esa hora; si se cae, otro termina |
| `problem` | text, cifrado, null | Por qué no pudo salir |

**Un archivo del cliente que se borró** (`Erase\EraseClientFile`, sin migración): su fila de `message_attachments` desaparece y `messages.payload` queda con `type`, lo que el cliente escribió si se conservó (`text`), la cita y `erased` (`what`: `image`, `document`, `audio`, `video`, `sticker` o `file`; `reason`: `id_document`, `card`, `private_photo`, `mistake` u `other`; `note`, hasta 80 letras con «Otro motivo»; `text`, si también se borró lo que escribió; `by` y `at`), todo cifrado. `conversation_events` suma `file_erased` (`{message, what, reason}`, sin la nota), que sirve para quitarlo también de los mensajes viejos que alguien ya tenía cargados. Un mensaje con `erased` no vuelve a bajar su archivo, ni a transcribirse, ni a mirarse.

### Imagina Base de ida y vuelta (0.64.0)

Migración `2027_07_10_640100_create_imagina_base_sync_tables` (`modulos.md` M19, `hub/CLAUDE.md` §21). Los tres modelos usan `BelongsToWorkspace`.

`proposal_connections` (prefijo `prc`; una por espacio de trabajo, `2027_10_12_800603`): secret? (cifrado), stages? (JSON `{viewed, signed, paid}` con etapas del embudo principal), last_event_at?, last_result? (`test|moved|noted|no_contact|no_lead`), created_by?. Los avisos de Imagina Proposals (0.80.0, api-publica.md §8.4); lo que llega queda en `lead_activities` con `kind = proposal`.

`base_connections` (prefijo `ibc`; una por espacio de trabajo):

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | `ibc_…`; va en la URL del aviso de Base |
| `workspace_id` | char 26 | Única |
| `base_url` | string 255 | La instalación de Base (por defecto `https://base.imagina.cloud`) |
| `config` | text, cifrado | `token` (la llave `ib_pat_…`) y `webhook_secret` (el que Base devuelve una sola vez). Nunca sale en la API |
| `token_hint` | string 8, null | Los últimos 4 caracteres de la llave, para mostrarla |
| `token_scope` | string 16, null | El permiso de la llave según Base |
| `tenant_id`, `tenant_name`, `connected_as` | string, null | La empresa de Base y la persona dueña de la llave (de `GET /whoami`) |
| `webhook_id` | string 40, null | El aviso creado en Base |
| `webhook_status` | string 16, null | `active`, `unavailable` (sin URL https pública del hub), `failed` o null (nada vuelve de Base) |
| `status`, `last_error` | string | `active` o `error` (la llave ya no sirve) con el motivo en palabras |
| `last_event_at` | timestamp, null | El último aviso recibido (se anota como mucho una vez por minuto) |
| `created_by` | char 26, null | Quién conectó |

`base_syncs` (prefijo `ibs`; una por fuente y espacio de trabajo, única `workspace_id` + `source`; una lista lleva una sola fuente):

| Columna | Tipo | Para qué |
|---|---|---|
| `connection_id` | char 26 | La conexión |
| `source` | string 16 | `contacts`, `leads` u `orders` |
| `list_id`, `list_name`, `list_slug` | | La lista de Base |
| `fields` | json | `[{growth, field_id, direction}]`: el dato de Growth (`GrowthFields`), el campo de Base y `out` o `both` |
| `field_meta` | json, null | Tipo, nombre, opciones y lista de destino de cada campo (`{f{id}: …}`), para convertir valores sin volver a pedirlos |
| `options` | json, null | `segment_id`, `pipeline_id` u `only_paid` |
| `stats` | json, null | Totales creados, actualizados y enlazados, y `last_run` con lo de la última vuelta (también los fallidos) |
| `enabled`, `create_from_base` | boolean | Encendida; crear en Growth lo nuevo de Base (nunca pedidos) |
| `status`, `last_error` | string | `pending`, `syncing`, `ok` o `error` |
| `cursor_at` (ms), `cursor_id` | | Por dónde va el envío sobre `updated_at` (`projected_at` en pedidos); null = desde el principio |
| `segment_cursor_at` | timestamp, null | Hasta cuándo se revisaron las entradas al grupo elegido |
| `caught_up_at`, `last_run_at`, `last_synced_at` | timestamp, null | Cuándo quedó al día, la última vuelta y el último envío |
| `paused_until` | timestamp, null | Base pidió esperar (429) |

`base_records` (id numérico): qué registro de Base es cada contacto, lead o pedido. Única (`sync_id`, `source_id`); índices (`sync_id`, `record_id`), (`workspace_id`, `source_id`) y (`sync_id`, `failed_at`).

| Columna | Tipo | Para qué |
|---|---|---|
| `sync_id`, `source_id` | char 26 | La sincronización y el contacto, lead o pedido de Growth |
| `record_id` | bigint, null | El registro en Base (null si aún no está o si lo borraron allá) |
| `field_hashes` | json, null | Una huella por campo (`{dato@campo: huella}`, 16 caracteres de un SHA-1 del valor normalizado) de lo último que quedó igual en los dos lados: solo va lo que cambió y el eco de lo que se mandó no vuelve |
| `origin` | string 8 | `growth` o `base` (nació en Base y lo creó en Growth) |
| `synced_at` | timestamp, null | El último envío |
| `error`, `failed_at`, `failures` | | El motivo en palabras, cuándo y cuántas veces seguidas; `deleted_in_base` = alguien lo borró en Base y no se vuelve a crear solo |

Índices nuevos para leer lo que cambió sin recorrer la tabla: `contacts_ws_updated` y `leads_ws_updated` (`workspace_id`, `updated_at`) y `orders_ws_projected` (`workspace_id`, `projected_at`). Sin datos personales en claro: los valores se leen de Growth al enviar y solo se guardan sus huellas. Borrar a una persona borra sus `base_records` y los de sus leads; fusionarla pasa el del perdedor al ganador.

### Tableros (0.43.0)

Migración `2027_03_08_430100_create_contact_boards` (`modulos.md` M11 «Tableros con columnas propias»). Los dos modelos usan `BelongsToWorkspace`.

`contact_boards` (prefijo `brd`; hasta 50 por espacio de trabajo):

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | `brd_…` |
| `workspace_id` | char 26 | Índice (`workspace_id`, `created_at`) |
| `name` | string 60 | El nombre que le pone quien lo arma |
| `columns` | json | Las columnas en su orden: `[{key, label, color}]`; `key` de 6 a 16 letras o números que no cambia al renombrar (`BoardColumns::normalize`), `label` hasta 40 y `color` de `BoardColumns::COLORS` |
| `shared` | boolean, `true` | Compartido con el equipo; si no, solo existe para `created_by` |
| `created_by` | char 26, null | Quien lo creó (lo puede editar, además de quien administra la bandeja) |

`contact_board_cards` (prefijo `bcd`; hasta 2.000 por tablero): una persona en un tablero.

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | `bcd_…` |
| `workspace_id`, `board_id`, `contact_id` | char 26 | Única (`board_id`, `contact_id`): una persona está una vez por tablero. Índices (`workspace_id`, `contact_id`) y (`board_id`, `column_key`, `position`) |
| `column_key` | string 16 | La columna donde está |
| `position` | integer | El orden dentro de la columna, de 1.024 en 1.024 (`PlaceCard::STEP`); sin hueco, la columna se renumera |
| `added_by`, `moved_by` | char 26, null | Quién la agregó y quién la cambió de columna por última vez |
| `moved_at` | timestamp, null | Desde cuándo está en esa columna (no cambia al reordenar dentro de ella) |

Sin datos personales: el nombre y el teléfono salen del contacto al mostrarlo. `conversation_events` suma el tipo `board` (`{board, column}` o `{board, removed: true}`, con los nombres de cuando se movió) para lo que se movió desde el chat.

### Tipos de contacto propios (0.11.0)

`contact_relationship_types` (prefijo `crt`, `BelongsToWorkspace`; hasta 20 por espacio de trabajo): los tipos de «¿Quién es?» que crea cada negocio (`modulos.md` M03).

| Columna | Tipo | Para qué |
|---|---|---|
| `id` | char 26 | `crt_…` |
| `workspace_id` | char 26 | Índice único (`workspace_id`, `key`) |
| `key` | string 16 | `c_` + 10 letras o números; lo que guarda `contacts.relationship`. No cambia |
| `name` | string 60 | Nombre que le pone el negocio (único sin importar mayúsculas, lo revisa `SaveRelationshipType`) |
| `icon` | string 24, `tag` | Uno de `ContactRelationshipType::ICONS` |
| `is_business`, `marketing`, `ai_replies`, `alerts` | boolean | Las cuatro opciones: cuenta como cliente o lead, recibe marketing, la IA le responde, se asigna y avisa |
| `position` | integer | Orden en el menú |
| `created_by` | char 26, null | Quién lo creó |
| `created_at`, `updated_at` | timestamp | |

Un lead que sale con «No es un lead» o al marcar la relación se **borra** (`DismissLead`, con sus actividades, tareas, marcas del asistente y avisos; las citas, cotizaciones y envíos que lo referían quedan con `lead_id` en null), así no cuenta como perdido en el embudo ni en los indicadores. La auditoría `lead.dismissed` guarda el motivo, el origen y la etapa.

### Escucha, ve y cobra (0.16.0, migración `2026_12_14_200100`)

- `conversation_notes.for_ai` (bool) y `ai_cleared_at` (fecha), con índice `(conversation_id, for_ai)`: una nota «Para la
  IA» es una instrucción que el agente sigue en ese chat hasta que la quitan o se cierra (inteligencia.md §6.13).
- `orders.pay_url` (texto, cifrado): el enlace «pagar este pedido» de WooCommerce (`order.payment_pending`).
- Sin columnas nuevas en `messages`: van en `payload` (cifrado) `transcript` (`status`, `text`, `language`, `duration`,
  `provider`, `model`, `reason`, `at`), `vision` (`status`, `kind`, `description`, `receipt {amount, currency, reference,
  date, bank}`, `reason`, `at`) y, en los salientes, `sell` (`kind`: `cart`, `payment` o `pending_payment`; `order` con
  el pedido pendiente).

### Unir perfiles sin dejar nada atrás (0.75.0)

`2027_09_07_750301`: `contact_merges.data_moved_at` (con índice): cuándo pasó todo lo del absorbido; vacío en las uniones de antes, que repara
`igr:contacts:repair-merges`. `App\Domain\Contacts\Support\ContactTables` es **la** lista de qué pasa con cada tabla que tiene `contact_id` o
`conversation_id` al unir dos perfiles: una tabla nueva tiene que entrar ahí (si no, falla `MergeContactsTest`). `contact_merges.snapshot` guarda
los ids que pasaron (`moved`), las filas que sobraban (`dropped`) y los chats que se juntaron (`chats`), para deshacer.

Desde la 0.78.0 guarda además lo que tomó del otro el perfil que queda (`winner_set`), lo que tenía (`winner_own`, cifrado), la memoria de la IA (`memory`),
los registros de Imagina Base (`base_records`) y los referidos entre los dos (`referrals_between`).

### Importaciones que siguen donde iban (0.78.0)

`2027_09_28_780301`: `contact_imports.cursor` (última fila que entró, para seguir después de un corte) e `issue_parts` (los tramos del archivo cifrado
con las filas para corregir, `ImportIssues`, 7 días). `2027_09_28_780302` marca como `erased` los bloqueos que dejó el borrado de una persona; los que
no se distinguen de uno puesto a mano se quedan como estaban.

### Respuestas de los formularios del sitio (0.75.0)

`2027_09_07_750302`:

- `site_forms` (prefijo `sf`): id, workspace_id, site_id, form_plugin, form_id, name, questions (JSON: `key` y `label`, hasta 60), skip (JSON: las
  claves que no se guardan), last_at. Único por (sitio, plugin, formulario); hasta 200 por sitio. Solo preguntas, ninguna respuesta.
- `form_submissions` (prefijo `fs`): id, workspace_id, site_id, contact_id, lead_id?, event_id (único por espacio), form_plugin, form_id, form_name,
  page_path, data (**cifrado**: lista de `key`, `question` y `answer`), created_at. La supresión las borra y el acceso las exporta. Lo de los anuncios
  sigue en `lead_ad_leads.data` y lo de las páginas de captura en `landing_submissions`; `FormAnswers` junta las tres para mostrarlas.

### Avisos del navegador del equipo, por negocio (0.78.0)

`2027_09_28_780402`: `push_subscriptions` (la de la bandeja) es única por (`workspace_id`, `user_id`, `endpoint_hash`) en vez de (`user_id`,
`endpoint_hash`): el mismo navegador recibe los avisos de cada negocio donde la persona los activó. Al activarlos otra persona en ese navegador se
borran los de quien lo usaba antes.

### Acciones del chat (0.79.0)

`2027_10_05_100600` y `2027_10_05_100700` (docs/diseno/acciones-chat-citas-pago.md §10):

- `chat_question_sets` (prefijo `qs`): las preguntas del equipo para pedir datos (`name`, `shortcut` único por espacio, `intro`, `outro`, `questions`
  JSON con hasta 8: `id`, `text`, `type`, `options`, `optional`, `field`).
- `chat_tasks` (prefijo `ctk`): una acción que inició el equipo en un chat (`kind`, `status`, `end_reason`, `step`, `prior` con cómo estaba la IA).
  `active_conversation_id` es única y se vacía al terminar: una sola viva por chat. `data` (lo que respondió) y `summary` van cifrados; `data` se borra
  a los 90 días de terminar. Mientras corre, `conversations.ai_hold` vale `task`. Desde la 0.87.0, `end_reason` suma `other_assistant`.

### Plantillas, leads de anuncios y consumo de Meta (0.80.0)

- `2027_10_12_800201`: índice de `wa_templates.meta_template_id` (varios números comparten una plantilla de Meta).
- `2027_10_12_800202`: `lead_ad_leads.recovered` (Meta no lo entregó y se trajo después; `status` suma `skipped`: pidió borrar sus datos) y
  `lead_ad_sources.checked_at` (hasta cuándo se revisó que no faltara ninguno).
- `2027_10_12_800203`: `wa_meta_costs`: workspace_id, phone (solo números), month (`Y-m`), messages, cost (null si Meta no lo muestra), currency y
  synced_at. Único por (espacio de trabajo, teléfono, mes): un número que se vuelve a conectar no se cuenta dos veces.
- `2027_10_12_800602`: `ai_agent_settings.charges` (JSON: `{enabled, currency, per_person, per_day, items: [{key, concept, amount, kind, when}]}`;
  null = apagado; inteligencia.md §6.21).

### Anticipos (0.82.0)

`docs/diseno/anticipos-citas.md`. Solo agregan columnas; lo que ya existía sigue cobrando todo.

- `2027_10_26_820101`: `booking_services.deposit_type` (`full` de fábrica, `percent` o `fixed`) y `deposit_value` (null con `full`): cuánto se paga para reservar. La cuenta la hace `Bookings\Rules\DepositAmount`.
- `2027_10_26_820102`: `booking_holds.total`: lo que vale la cita si el enlace cobra solo una parte (`price`); null si cobra todo.
- `2027_10_26_820103`: `appointments.total` (null: no hubo anticipo), `balance_due` (lo que falta), `balance_paid` (lo que ya pagó del saldo) y `balance_waived` (lo que el negocio decidió no cobrar); índice (`workspace_id`, `balance_due`). `price` sigue siendo lo que pagó para reservar. Las tres últimas solo las escribe `Bookings\Balance\BalanceBook`.
- `2027_10_26_820104`: `payment_links.balance_for`, `payment_links.note` y `payment_account_id` acepta null (arriba).
- `2027_11_09_840506` (0.84.0): `appointments.refunded_amount`: lo que se devolvió a medias de los pagos de esa cita que siguen recibidos (también de una sin anticipo). La escribe `BalanceBook`; no reabre lo que falta.
- `2027_11_16_850301` (0.85.0): `appointments.refund_agreed`: lo que el equipo acordó devolver **en total** al cancelar una cita pagada, contando lo que ya se hubiera devuelto; null: todo. La escribe solo `ChangeAppointment::cancel` y cuenta mientras la cita está `refund_due`; al cerrarse queda como lo que se acordó. Lo que falta por devolver sale de `RefundPolicy::pending`, nunca de restar columnas.

### Precios con IVA (0.98.0)

- `2027_11_28_980001`: `plus_tax` (bool, `false` de fábrica) en `plans`, `booking_services`, `booking_packages` y `products`: el precio se muestra con «+ IVA». No entra en ninguna cuenta. Los planes con precio quedan en `true`. `products.plus_tax` la escribe solo `Commerce\Support\ProductTax` según `workspaces.settings.product_tax` (`{mode: none|all|some, categories: [id], items: [id]}`, con los ID internos).
- `2027_11_28_980002`: el plan de 0 pesos se llama «Sin plan» y deja de ser público.

### Paquetes de sesiones (0.83.0)

`docs/diseno/paquetes-sesiones.md` §6 y §7. Sin paquetes creados, nada cambia.

- `2027_11_02_830101`: `booking_packages` (prefijo `pkg`): lo que se vende (`name`, `service_ids` JSON, `sessions`, `price`, `valid_days` null = no vence, `return_hours` null = no recupera la sesión, `book_after_expiry`, `on_page`, `on_chat`, `offer_when`, `active`, `archived_at`).
- `2027_11_02_830102`: `package_purchases` (prefijo `pku`): lo que compró cada persona, con su copia de las condiciones. `remaining` es una copia de la suma del libro y solo la escribe `Bookings\Packages\PackageLedger`. `status`: `pending` (tiene un enlace por pagar), `active`, `used`, `expired` o `refunded`. `counts`: si suma como venta; en `false` no hay fila en `payment_links`. `note` va cifrada. Única por (`workspace_id`, `client_id`).
- `2027_11_02_830103`: `package_movements` (prefijo `pkm`): el libro, que no se edita (`kind`: `purchase`, `use`, `return`, `adjust`, `expire`, `refund`; `amount` con signo; `appointment_id`, `user_id`, `reason` cifrado). Única por (`appointment_id`, `kind`): una cita gasta una sesión y la devuelve una vez.
- `2027_11_02_830104`: `appointments.package_purchase_id`; `payment_status` suma `package` (usó una sesión: sin `price` ni saldo).
- `2027_11_02_830105`: `payment_links.package_purchase_id` (arriba).

### Primera vez y conexiones (0.81.0)

- `2027_10_19_810401`: `onboarding_user_states.agent_draft` (JSON, null = sin borrador): lo que la persona escribió del negocio en el asistente y todavía no aplicó.
- `2027_10_19_810402`: las descripciones de fábrica de los grupos RFM (`segments`) dicen «Grupo según sus compras (RFM).».
- `2027_10_19_810403`: `oauth_connections.connected_at` (las que ya existían toman `created_at`).
- `2027_10_19_810501`: índice (`ai_status`, `ai_at`) en `social_comments`, para soltar los comentarios que la IA dejó a medias.
- `2027_10_19_810502`: `wa_templates.form` (JSON con el tipo, de dónde sale, su `flow_id` en Meta y qué pregunta es cada campo; null = sin formulario) y `chat_form_sends.conversation_id` admite null
  (un formulario que sale en una plantilla todavía no tiene chat; su actor es `auto`).

### Direcciones y ventas de una tienda (0.84.0)

Contrato: `api-connector.md` §4.3. Ninguna de estas filas cambia lo que ya estaba.

- `2027_11_09_840701`: `site_addresses` (prefijo `sad`): las otras direcciones desde las que llegaron datos con las claves de una tienda. `address` es lo que se muestra; `address_key`, el hash de la dirección ya normalizada (único por sitio); `environment`, lo que dice WordPress (`staging`, `development`, `local`); `status`: `pending` (falta la respuesta), `copy`, `allowed` (también es la tienda), `current` o `former` (`former_at`). `held_*` cuentan lo guardado y `lost_*`, lo que venció sin respuesta (para volver a pedirlo si se mudó).
- `2027_11_09_840702`: `site_held_batches`: los lotes que esperan la respuesta, cifrados. Se borran al responder o a los 30 días (`igr:sites:purge-held`).
- `2027_11_09_840703`: `site_connect_codes.replaces_site_id` (es esa misma tienda, con otra dirección) y `new_site` (la persona dijo que es otra).
- `2027_11_09_840704`: `sites.sales_excluded` (`repeated` o `all`: las ventas de una tienda eliminada que ya no cuentan; null = todas cuentan) con `sales_excluded_at`; `sites.alerts` (JSON: lo que ya se le avisó al dueño) y, en cada pedido excluido, `orders.excluded_status` y `excluded_paid`: cómo estaba, para volver a contarlo.

### La IA en los comentarios (0.86.0)

`docs/diseno/comentarios-ia.md` §4. Sin filas, la IA responde como antes; actualizar no enciende ninguna cuenta.

- `2027_11_17_860101`: `comment_ai_styles` (prefijo `cas`, única por `workspace_id`): cómo responde la IA en los comentarios de las redes. `settings` (JSON **cifrado**: los ejemplos los escribe la gente) y `updated_by`. La forma, los topes y los valores de fábrica los dice `Messaging\Comments\CommentStyle`: `{tone, linkedin_formal, address, length, emojis, signature, actions: {price, buy, info, availability, praise, other}, topics, topic_action, banned, examples: [{id, comment, reply}], use_knowledge}`. Lo que comentan en un ejemplo se guarda sin correos ni teléfonos.
- `2027_11_17_860102`: `social_comments.ai_topic` (**cifrado**, null): el tema que el negocio no trata en público y que tocaba ese comentario, con el nombre que él le puso. `ai_reason` suma `topic`, `chosen`, `words` y `long`.

### El agente le pregunta al equipo (0.87.0)

`docs/diseno/agente-pregunta-equipo.md` §2. Con esto los chats en los que la IA espera una respuesta cuentan en «Por atender» (`WaitingChats::asking`).

- `2027_11_18_870100`: `ai_team_questions` (prefijo `atq`): lo que la IA le preguntó al equipo desde un chat. `conversation_id`, `contact_id`, `turn_id` (el turno en que preguntó), `question`, `context`, `options` y `answer` (**cifrados**), `reusable` (la respuesta sirve otro día), `status` (`pending`, `answered`, `expired`, `taken`: la atiende una persona, `canceled`: se cerró el chat o se apagó la IA), `due_at` (hasta cuándo espera, contado en el horario del negocio), `answered_by`, `answered_at`; `outcome` (null: la IA se la está dando al cliente; `told`: se la dio; `team`: le toca enviarla a una persona; `closed`: ya no hace falta) con `outcome_reason` (`window`, `ai`, `channel` o `taken`), `reply_turn_id` (el turno que la dijo) y `learned` (`saved` | `proposed`) con `learned_id`. Los eventos del chat (`team_question`, `team_answered`, `team_question_expired`) y los turnos guardan solo su id. Se borra a los 180 días con los turnos, y con la persona.
- `2027_11_18_870101`: `ai_order_checks` (prefijo `aoc`, §3 del mismo documento): un pedido del que la IA quedó de avisar. `conversation_id`, `contact_id`, `turn_id` (el turno en que lo prometió), `site_id`, `order_id` (el del hub, si ya había llegado), `order_number` (el que ve la persona), `waiting_for` (`shipment`, `payment`, `status`), `seen` (JSON: cómo estaba al prometerlo, `{status, paid, shipment, guides}`), `news` (JSON, null: lo que contestó la tienda y el hub todavía no sabe, `{kind, order, at}`), `attempts` y `next_at` (cuántas veces se le preguntó a la tienda y cuándo toca otra vez), `telling_at` (cuándo se mandó a contárselo), `status` (`pending`; `told`: se la contó la IA; `already_told`: se la contó un flujo o una persona; `expired`: no hubo novedad y el chat pasó al equipo; `team`: se la cuenta una persona; `canceled`) con `reason` (`window`, `taken`, `channel`, `gone`, `same` o `unknown`) y `reply_turn_id`. No guarda nada escrito por la persona. Evento del chat: `order_check {number, waiting_for}`. Se borra a los 180 días con los turnos, y con la persona.

### Otro asistente en un número de WhatsApp (0.87.0)

`docs/diseno/agente-pregunta-equipo.md` §8. Los escribe `Messaging\OtherAssistant\OtherAssistantSignals` y los lee `OtherAssistant`.

- `2027_11_18_870401`: `conversations.other_assistant_at` (timestamp, null): la última vez que se supo que otro asistente tiene ese chat en Meta. Vence sola: vale mientras no pasen 24 horas desde esa
  hora o desde lo último que escribió la persona, y se vacía cuando un mensaje vuelve a llegar aquí.
- `channel_accounts.other_assistant` (JSON, null = nunca pasó): `since` (desde cuándo), `seen` (el último chat que se llevó otro), `direct` (el último chat libre que llegó aquí), `visible` (esos chats
  se ven en la bandeja), `quiet` («No avisarme más»), `told` y `back` (cuándo se avisó que empezó y que volvió). Se borra al desconectar el número o conectarlo con otra cuenta.
- `conversation_events.kind` suma `other_assistant` con `{state, role?, at?}`: `taken` (otro lo tomó), `returned` (volvió a llegar aquí) o `passed` (nos lo pasaron).

### Una acción propia que falla (0.87.0)

`docs/diseno/acciones-revisor.md` §3.5. Lo escribe `Agent\Support\ActionHealth`, sin tocar `updated_at` ni `status` (que es lo que decidió una persona).

- `2027_11_18_870402`: en `ai_agent_actions`, `fail_streak` (fallas seguidas del sistema del negocio, de fábrica 0), `fail_error` (`timeout`, `connection`, `unsafe_url`, `http_5xx`, `not_json`, `too_large`,
  `auth`, `unpaid`, `busy` o `changed`), `fail_status` (el código HTTP, si lo hubo), `failed_at`, `down_since` (desde cuándo está pausada porque falló; null = no lo está) y `down_until` (hasta cuándo no se ofrece).

### Lo que se le cae a los clientes de una agencia (0.87.0)

`docs/avisos.md` §2. Lo escriben `Agency\Alerts\AgencyAlerts` (se cayó) y `AlertWatch` (volvió, se contó).

- `2027_11_18_870403`: `agency_alerts` (prefijo `aal`), una fila por caída. `account_id` (la agencia), `workspace_id` (el cliente), `topic` (`channel`, `assistant`, `connection`, `leads`, `ai` o `site`),
  `subject` (el ID público de lo que se cayó), `state` (el del aviso del negocio), `label` y `detail` (**cifrados**: pueden llevar el número del negocio), `path` (a dónde lleva dentro del cliente),
  `open_key` (única mientras siga abierta: nunca dos de lo mismo), `opened_at`, `closed_at`, `told_at` (la última vez que se contó) y `tell_at`: desde cuándo falta contarlo, que se cayó si sigue abierta o que
  volvió si ya se cerró. Se borra a los 90 días de cerrarse (`igr:retention:purge`).
- `account_user.notices` (§1), en la misma migración.

### «Para hoy» (0.89.0)

`docs/diseno/se-mantiene-solo.md` §2. Sin datos de contactos: claves de puntos, personas del equipo y el texto que se preparó.

- `2027_11_20_890101`:
  - `home_brief_states` (clave `workspace_id`, `user_id`, `point_key`): por persona y punto, cuándo lo vio (`seen_at`), cuándo se le avisó (`noticed_at`) y con qué cifra (`noticed_value`): se avisa una vez y vuelve si creció la mitad o pasó una semana.
  - `home_brief_notices` (clave `workspace_id`, `user_id`): el día del último resumen de la mañana (`sent_on`, en la fecha del negocio). Se aparta antes de armarlo: nunca salen dos el mismo día.
  - `home_brief_fixes` (prefijo `hbf`, única por `workspace_id` y `point_key`): el arreglo preparado. `kind` (`campaign`, `answer`, `flow`, `flow_change`), `status` (`draft`, `requested`, `done`, `undone`), `content` (lo que se escribió, una vez para todo el equipo, y quién lo dejó para aprobación), `result` (qué quedó hecho y lo que hace falta para deshacerlo), `prepared_by`, `applied_by` y `applied_at`.
  - `home_brief_states` y `home_brief_fixes` que nadie toca se borran a los 180 días (`igr:retention:purge`).
- `2027_11_20_890102`: prende `daily_summary.push` en `notice_preferences` a los dueños y administradores que ya recibían el resumen y tenían activos los avisos del celular en ese negocio. A nadie más.

### Automatizaciones que dicen cómo están y cómo mejorarlas (0.89.0)

`docs/diseno/se-mantiene-solo.md` §3 y §4. Sin datos de personas: solo cifras y nombres de cosas del negocio.

- `2027_11_20_890201`: `flow_health` (una fila por automatización activa, llave `flow_id`): lo que encontró la última revisión. `state` (`working`, `review`, `stopped`, `waiting`), `cause` (las constantes de `Flows\Health\FlowSilence` y `FlowDelivery`; null = todo bien),
  `facts` (JSON con las cifras), `shared_key` (une a las que pararon por lo mismo), `alarm` (se rompió su ritmo: se avisa), `since` (desde cuándo no entra nadie), `checked_at`, `noticed_at` y `notice_id` (el aviso en el que salió, `notices.subject_id`), y `normal_since` con
  `normal_by`: alguien dijo «Es normal»; deja de valer cuando vuelve a entrar alguien. La escribe solo `ReviewFlowHealth` (y `AcceptFlowHealth`). Al pausar o archivar, su fila se va en la siguiente revisión.
- La misma migración suma `flows.resumed_at` (las que ya existían toman la última activación de `audit_logs` o, sin registro, `activated_at`) y dos índices de `flow_runs`: abrir la lista recorría la tabla entera dos veces.
- `2027_11_20_890202`: `flow_suggestions` (prefijo `fsg`; única por `workspace_id` y `week`, el lunes en la zona del negocio): la mejora de la semana. `rule` (la clave de `Flows\Suggestions\Rules\*`), `status` (`open`, `drafted`, `waiting` a Meta, `applied`,
  `dismissed`, `expired`, `reverted`), `base_version_id` (la versión sobre la que se pensó: si ya no es la que envía, la propuesta no vale), `applied_version_id` (la que salió de aplicarla, o el borrador), `change` (JSON: el recorrido como quedaría, qué es nuevo,
  cambió o se quitó, los mensajes por crear y, si la llevaron al borrador, los que se crearon; si se unen dos conexiones del mismo número, `JoinSplitAccounts` también lo pone al día aquí), `facts` (JSON con las cifras de donde salió), `score`, `problem` (por qué Meta no dejó publicarla), `applied_at` (desde cuándo se compara), `decided_at` y `decided_by`, `result` con `result_at` (cómo le fue,
  `MeasureSuggestion`) y `closed_at` (ya lo vieron).

### Negocio listo por oficio (0.89.0)

`docs/diseno/se-mantiene-solo.md` §5.3. Actualizar no aplica ningún oficio.

- `2027_11_20_890301`: `business_kits` (prefijo `bkt`): un oficio aplicado en un negocio. Una fila vigente por negocio y oficio (`undone_at` null); al deshacerla, la siguiente vez es otra. `kit` es la clave de `hub/resources/kits/<clave>.json` y `country`, con qué textos se aplicó. `created` (JSON): `[{part, item, type, id, hash}]`, lo que creó cada parte y la huella de cómo quedó: solo lo que conserva su huella se pone al día o se deshace. `answers` (**cifrado**): `values`, los datos que la persona escribió, y `before`, lo que decían la ficha y el tono antes del cambio. `applied_by`, `applied_at`, `undone_by`. No guarda datos de contactos.
- `ai_agent_questions.origin = setup` reúne lo de la primera vez y lo que deja preguntado un oficio; no cuenta para el tope de preguntas pendientes con el que el agente deja de proponer.

### Lo que más frena al agente (0.89.0)

`docs/diseno/se-mantiene-solo.md` §6, inteligencia.md §6.26. Sin tablas nuevas: es la misma lista de preguntas del agente.

- `2027_11_20_890401`:
  - `ai_agent_turns.friction_id` (char 26, nula) con el índice (`workspace_id`, `friction_id`, `created_at`, `conversation_id`): por qué la IA se quedó sin respuesta en ese turno. Es el ID de `ai_agent_questions` (lo que no sabe) o de `booking_services` (no había espacio), o una de dos
    marcas: `FrictionSignals::NOTHING` (no era de no saber) y `WAITING` (nadie más lo ha preguntado). Null: nadie lo ha mirado. Los chats se cuentan con esta columna; no se guarda el número en ningún lado.
  - `ai_agent_questions.theme` (**cifrado**): el nombre corto del asunto, «tus tiempos de entrega»; se pone una vez. `check_run_id`: la última prueba de la respuesta con lo que preguntaron esos chats (`ai_agent_test_runs`).
- `ai_agent_questions`: `origin` suma `friction` (la hizo la revisión de la noche). `context` suma `samples` (cómo lo preguntaron) y `replies` (lo que respondió el equipo), hasta 8 de cada uno como `{turn, text}`: con el turno del que salió, para borrar lo de una persona. `refs` suma `looked` (los turnos ya
  leídos sin una respuesta que sirva).
- `ai_agent_test_cases.status` suma `trial` (un caso suelto de esa prueba, con su chat en `source_conversation_id`) y `ai_agent_test_runs.purpose`, `friction`. No salen entre las pruebas del negocio y se purgan con los turnos (`ai_agent_turns` más un día).

### Se conecta con lo que ya usas (0.90.0)

`docs/diseno/conexiones-abiertas.md` §9 y §10. Actualizar no prende nada: las acciones que existían siguen igual.

- `2027_11_21_900001`: en `ai_agent_actions`, `type` (`http` de fábrica, `sheet_lookup`, `sheet_append`, `mcp`: quién la hace) y `permission` (`alone`, `customer` de fábrica, `team`: qué hace antes de usarla). Las que consultan y ya existían quedan
  `alone`; las que cambian algo, `customer`: como funcionaban. «Apagada» es `status = paused`.
- `2027_11_21_900401`: pedir permiso es otra forma de preguntarle al equipo. En `ai_team_questions`, `kind` (`question` de fábrica: un dato que no sabe; `approval`: algo que quiere hacer), `proposal` (**cifrado**: qué quiere hacer, con sus datos tal como se
  ven en la tarjeta; «Hacerlo» usa esto y no lo que la IA vuelva a escribir) y `run_id` (la ejecución, desde que alguien la autoriza). En una petición, `outcome` suma `doing` (se está haciendo) y `answer` guarda el motivo del «No». En `ai_agent_action_runs`,
  `decided_by` (quién del equipo la autorizó o dijo que no) y `action_id` puede ir vacío: lo que el agente ya sabía hacer no es una acción del negocio y se reconoce por `action_key` (`own:coupon`, `own:charge`,
  `own:package`, `own:cancel_appointment`, `own:reschedule_appointment`). Evento nuevo del chat: `team_question_withdrawn`. Entra en la exportación, la unión y el borrado de una persona como las preguntas al equipo.
- `2027_11_21_900402`: `ai_agent_settings.permissions` (JSON: `{coupon, charge, cancel_appointment, reschedule_appointment}` con `alone`, `customer`, `team` y, solo en las citas, `off`; y `coupon_from`, los agentes que daban el cupón cuando se apagó; null: como funcionaban). Se cambia al instante, fuera del borrador. El cupón y los
  cobros se apagan con el interruptor que ya tenían (`discount_rules.enabled`, `charges.enabled`), y ese cambio deja una versión con `source = switch` en `ai_agent_versions`, que no se puede deshacer. `onboarding_user_states.alone_understood_at`: cuándo leyó esa
  persona qué significa «La usa sola» en algo que cambia algo; se explica una vez.
- `2027_11_21_900002`: `sheet_links` (prefijo `shl`): una hoja de Google en uso. `use` (`export`: guardar en ella; `lookup`: el agente busca; `append`: el agente anota), `subject` y `subject_id` (qué se guarda), `file_id` y `file_name`, `tab_id` (el número de la
  pestaña: no cambia si le cambian el nombre) y `tab_name`, `columns` (JSON: el título de cada columna y qué va en ella), `options` (JSON: filtros), `status` (`on`, `off`: la apagó una persona, `broken`: espera a que alguien la arregle), `problem`
  (`auth`, `gone`, `tab`, `forbidden`, `setup` o `column_missing`; en las de guardar, también `column_twice`, `rejected` y `full`, y `busy` o `connection` mientras espera a Google sin dejar de estar prendida) con `problem_detail` y `problem_at`, `used_at` y
  `created_by`. La clave de la cuenta de Google vive en `oauth_connections` (`subject = sheets`), nunca aquí. En las de guardar, `options` lleva además unas marcas de la app: con qué cuenta de Google se hizo, si se llenó y a qué hoja sigue.
- `2027_11_21_900101`: `sheet_rows`: cada registro que se guarda en una hoja, y la cola de lo que falta escribir. `link_id`, `record` (`lead`, `order`, `charge`, `appointment`, `contact`, `submission`, `landing`, `widget`, `ad`) y `record_id` (único con la hoja),
  `contact_id` (de quién es), `state` (`new`; `sending`: se mandó y no se sabe si quedó; `written`; `gone`: la persona borró la fila y no vuelve), `pending`, `old` (de «Traer también lo anterior»: va después de lo nuevo), `erase` (hay que vaciar la fila:
  `deleted`, `merged` o `person`), `rev` (sube con cada cambio), `hash` (la huella de lo último que se escribió), `claim`, `sent_at` y `written_at`. **No guarda ningún dato de la persona.** Al borrar a alguien, sus filas se borran en cuanto se vacían en la hoja; las de sus pedidos y cobros se quedan sin decir de quién son.
- `2027_11_21_900102`: en `sheet_links`, cómo va cada hoja de guardar: `layout` (JSON: en qué fila están los títulos, dónde estaba cada columna, el título que le puso la persona y unas huellas para reconocerla), `since` (desde qué fecha entra un registro),
  `filled_at` (null: falta poner en la cola lo que ya existía), `next_at` y `tries` (cuándo se intenta otra vez) y `swept_at` (último repaso de lo que cambió sin avisar).
- `2027_11_21_900201`: en `ai_agent_actions`, `template` (la clave de `hub/resources/actions/<clave>.json` de la que salió; null: tu propio sistema), `template_setup` (JSON: lo que eligió la persona al armarla, sin claves, para volver a mostrarle sus pasos; null si después la cambió toda), `hidden_url` (**cifrada**: la dirección completa cuando ella misma es la clave, como la de Slack o Zapier;
  `request.url` guarda entonces solo `https://<dominio>/`) y `fail_hint` (qué fue exactamente lo que falló, con las palabras de esa hoja o de esa app: `column`, `repeated`, `invalid_token`…; se quita al volver a funcionar).
- `2027_11_21_900202`: `ai_agent_sheet_rows`: una fila que el agente anotó en una hoja, sin lo que dice. `id` (el de su ejecución, `ai_agent_action_runs`), `action_id`, `sheet_link_id`, `contact_id`, `conversation_id`, `code` (el que se ve en la hoja),
  `digest` (huella de quién lo pidió y con qué datos: lo mismo en 24 horas no se anota dos veces) y `status` (`writing`, `written` o `unknown`: Google no contestó y no se sabe si quedó). Se borra a los 24 meses, como los mensajes; al borrar a la persona, sus
  filas se vacían en la hoja (cumplimiento.md §9). Un `sheet_links` con `subject = action_before` es la hoja que una acción usaba antes y en la que dejó algo anotado.
- `2027_11_21_900301`: `agent_apps` (prefijo `apg`): otra app conectada con su enlace para que el agente use lo que sabe hacer. `name`, `service` (`zapier`, `make`, `n8n`, `notion` u `other`), `host` (lo único del enlace que se muestra), `auth` (`none`, `key` o
  `login`), `secrets` (**cifrado**: el enlace entero, la clave y su encabezado, y los permisos de la entrada con cuenta), `protocol`, `tools` (JSON: lo que sabe hacer, limpio y recortado, con su huella), `tools_count` y `tools_complete`, `status` (`on`, `login`: hay
  que volver a entrar, `down`: no contesta), `problem` y `problem_at`, `failures` (revisiones seguidas que fallaron), `expires_at`, `checked_at` y `next_check_at`, y `created_by`. No guarda datos de contactos.
- La misma migración agrega `agent_app_id` a `ai_agent_actions`: de qué app es una acción `mcp`. Solo tienen fila las que alguien prendió alguna vez; `request` lleva lo que aprobó (`{app, tool, seen, labels, fill, change}`), `fields` va vacío y «apagada» es
  `paused`. Una apagada no cuenta para el tope de 20 acciones ni para el de 15 prendidas entre todas las apps.
- `2027_11_21_900500`: `web_chat_checks` (prefijo `wcc`): comprobar quién es en el chat de la web (`docs/diseno/chat-web.md` §10). Una fila por cada vez que se le pide, que pasa a ser el primer código, y otra por cada código que pida después. `site_id`, `conversation_id`, `contact_id` (la persona a la que se le mandó, o null si ese dato no
  es de nadie: solo lo sabe el hub), `asked_by` (`agent`, `team`, `visitor`: su comprobación venció y la hace otra vez) con `asked_user_id`, `message_id` (lo que había preguntado), `channel` (`email`, `whatsapp` o null: todavía no escribe su dato), `to_bidx` (índice ciego) y `to_mask`
  (`a•••@correo.co`), `code_hash` (HMAC: el código no se guarda), `attempts`, `send_error` (por qué no salió), `sent_at`, `expires_at`, `verified_at`, `valid_until` (24 horas), `from_message_id` (desde qué mensaje ve el chat ese navegador) y `ended_at` (la cerró, entró con otro código
  o salió). Las escriben solo `ChatChecks` y `SendCheckCode`. Las que nadie terminó se borran a los 31 días; las comprobadas duran lo que los mensajes, porque dicen de quién es ese chat (`igr:retention:purge`). Entran en la unión, la exportación (`identity_checks`) y el borrado de una persona.

### Casos y reclamos (0.91.0)

`docs/diseno/casos-pqr-ayuda.md` §2 y §8. Los modelos usan `BelongsToWorkspace`. Los cambia solo `Cases\CaseDesk`.

- `2027_11_22_910001`: `support_cases` (prefijo `case`): un caso. `number` es seguido por negocio desde 1001 (único por `workspace_id`) y la fila no se borra nunca, para que no se repita. `kind`: `request`, `complaint`, `claim`, `return`, `warranty` o `suggestion`. `status`: `received`, `reviewing`, `waiting` (con `waiting_on`, `customer` u `other`, y `check_on`, el día para volver a mirarlo), `resolved` o `cancelled`. `subject`, `what`, `answer` y `cancel_reason` van **cifrados**. `contact_id` y `known` (sabemos que es esa persona: mientras no, a un teléfono escrito en un formulario no se le escribe), `conversation_id`, `order_id`, `appointment_id`, `reference` (el número de pedido tal como lo escribió) y `parent_id` (de cuál viene). `created_via` (`chat`, `form`, `agent`, `team` o `api`), `created_by`, `owner_id` y `team_id`. El plazo: `received_at` (cuándo lo dijo, de ahí se cuenta), `days`, `due_at` (el final de ese día en la hora del negocio, en UTC), `first_due_at` (la que tenía antes de darle más tiempo) y `warned` (el último aviso que salió). `steps` (JSON): los pasos de una devolución o una garantía y cuándo se hizo cada uno. `rating` de 1 a 5, `reopened` (cuántas veces) y `news_at` (desde cuándo hay algo del cliente que nadie ha visto: con lo primero que agregó, o al llegar solo, por el formulario, el agente o la API; se vacía al abrir el caso). `client_id`: repetirlo es el mismo caso.
- `2027_11_22_910002`: `support_case_events` (prefijo `cev`): la historia, que solo se agrega: `kind` (`opened`, `edited`, `assigned`, `reviewing`, `waiting`, `note`, `told`, `added`, `step`, `extended`, `resolved`, `reopened`, `cancelled`, `rated`), `actor` (`team`, `customer`, `agent` o `app`) con `user_id`, `visible` (el cliente lo ve en su página; una nota, nunca), `body` **cifrado** y `data` sin datos personales. `sent_by` dice por dónde le llegó al cliente: nace en `pending` y termina en `chat`, `whatsapp`, `template`, `email` o `page` (no había cómo escribirle); null si no había nada que mandar. Es lo único que se completa después, con `message_id`.
- `2027_11_22_910003`: `support_case_files` (prefijo `cfi`): los archivos, en el disco privado (`cases/{espacio}/`) y aparte de los del chat, que vencen antes. `event_id`, el paso con el que llegaron; `visible`; `name` va **cifrado**, porque suele traer el nombre de la persona.
- `2027_11_22_910101`: `support_cases.took`: en cuántos días hábiles se respondió, con el calendario del país de ese día. Se anota al resolver y se vacía al volver a abrir; de ahí sale «lo que tardan». Con el índice `support_cases_resolved` para las cifras del periodo y la lista de resueltos.
- `2027_11_22_910201`: `support_cases.sender` **cifrado**: el nombre, el correo y el teléfono que alguien escribió al abrir el caso en el formulario público, sin comprobar. La ficha del contacto no cambia por eso: si ya existía con otro correo o sin ninguno, las novedades del caso van al que escribió (`CaseMessenger`), y el equipo ve los dos. Se borra y se exporta con el caso.
- `2027_11_22_910301`: `contacts.case_open`: si esa persona tiene un caso abierto (0 no; 1, una solicitud o una sugerencia; 2, una queja, un reclamo, una devolución o una garantía). Con un 2 no le llegan promociones y así `SendPolicy` lo sabe sin una consulta por persona. Lo escribe solo `Cases\Support\CaseMark`, contando otra vez sus casos; cada noche `igr:cases:marks` lo corrige. Desde la 0.94.0 también la leen los grupos («tiene un caso abierto»).
- Los ajustes van en `workspaces.settings.cases` (`Cases\Support\CaseSettings`): `kinds` (qué tipos usa y en cuántos días hábiles responde cada uno), `owner` o `team` (a quién le quedan los nuevos; sin ninguno, a quien los abre), `steps`, `template`, `quiet` y `menu` («Casos» en el menú antes del primero); y en `form`, la página pública (`CaseForm`): `on` (apagada hasta que el negocio la prende), `title` e `intro` (null, los de siempre), `index` (que salga en Google) y `chat` (el enlace al pie del chat de la web).
- Lo que alguien sube antes de enviar el formulario no toca la base: queda en `cases-tmp/` del disco privado y se borra a las 6 horas (`igr:cases:sweep-uploads`, cada hora).

La exportación de una persona incluye los suyos sin las notas del equipo. Al borrarla quedan el número, el tipo y las fechas; el que seguía abierto se anula. Fusionar contactos los pasa al que queda.

### La página de ayuda (0.91.0)

`docs/diseno/casos-pqr-ayuda.md` §6. Actualizar no publica nada: todo nace sin mostrarse y la página, apagada.

- `2027_11_22_910401`: en `knowledge_sources`, `public_at` (desde cuándo se muestra; null, no se muestra), `public_topic` (la clave del tema; null u `otras`, «Otras preguntas»), `public_slug` (el final de su dirección, único por negocio: se pone la primera vez que se muestra y no cambia
  más, tampoco al quitarla), `public_checked` (JSON: las huellas de lo que parecía interno y una persona ya leyó) y `from_chat` (salió de un chat con un cliente; la migración marca lo que ya se le había enseñado desde uno). En `ai_agent_settings`, `public_profile` (JSON: lo mismo para
  las políticas de la ficha, `{"shipping": {"at", "topic", "checked"}}`). **Que esté a la vista no es una columna:** es `public_at` y que no traiga nada sin leer (`HelpItem::visible`).
- `2027_11_22_910402`: `help_feedback`: lo que buscaron sin encontrar y si cada respuesta sirvió, **sumado por día y sin nada de la persona**. `kind` (`search`, `yes` o `no`), `ref` (`kns_…` o `profile:…`; vacío en una búsqueda), `query` **cifrada** y sin correos ni teléfonos, `query_hash` (la huella de
  sus palabras: «cambio de talla» y «cambios de tallas» son la misma), `times`, `last_at` y `done_at` (la respondieron o la descartaron). Única por negocio, día, tipo, respuesta y huella. Se borra a los 180 días.
- Los ajustes van en `workspaces.settings.help_page` (`HelpPage\Support\HelpSettings`): `on`, `title`, `intro`, `index` (en Google) y `topics` (`[{key, name}]`, en su orden; sin guardar, los de fábrica según el negocio).

### La cotización (0.92.0)

`docs/diseno/venta-en-el-chat.md` §2 y §10. Los modelos usan `BelongsToWorkspace`. Las cambia solo `SalesQuotes\QuoteDesk`.

- `2027_11_23_920001`: `sales_quotes` (prefijo `sqt`): la cabecera de una cotización o de una plantilla (`is_template`, sin persona). `number` es seguido por negocio (único por `workspace_id`) y se pone al mandarla: los borradores no dejan huecos. `version` sube cuando cambia algo de lo que ve el cliente; `revision`, con cada cambio, para que dos personas no se pisen. `status`: `draft`, `sent`, `viewed`, `accepted`, `declined`, `expired` o `cancelled` (la retiró el negocio); vencida es también la que pasó `expires_at` aunque la fila todavía no lo diga (`SalesQuote::state`). Lo que se ofrece: `currency`, `taxes` (`included`, `added` o `none`) con `tax_rate`, `deposit_type` y `deposit_value`, `terms`, `valid_days` o `valid_until` (el día en la hora del negocio; `expires_at` es el final de ese día en UTC). Los totales (`subtotal`, `saved`, `tax`, `total`, `deposit`) son una copia de lo que calcula `QuoteTotals`. Lo que pasó: `sent_at`, `first_viewed_at`, `last_viewed_at`, `views`, `warned_at` (ya se avisó que se vence), `reminded_at`, `accepted_at` con `accepted_by` (`contact`, `staff` o `payment`), `accepted_version`, `accepted_name` y `signature` (**cifrados**), `signature_kind` (`drawn` o `typed`) y `accepted_hash` (la huella de lo que aceptó); `declined_at`, `decline_reason` y `decline_note` (**cifrada**). `client_id` evita que dos toques hagan dos. El enlace del cliente no se guarda: va firmado.
- `2027_11_23_920002`: `sales_quote_items` (prefijo `sqi`): los renglones, en orden (`position`): `name`, `detail`, `unit`, `quantity` (3 decimales), `price` (null: falta ponerlo; 0: sin costo), `discount_type` y `discount`, `tax_rate` (null: el de la cotización), `optional` y `chosen` (si lo dejó marcado el cliente). `source` con `product_id` o `booking_service_id` dice de dónde salió y `source_price` cuánto valía ese día, para señalar el que ya cambió.
- `2027_11_23_920003`: `sales_quote_events` (prefijo `sqe`): la historia, que solo se agrega: `kind` (`created`, `sent`, `changed`, `viewed`, `accepted`, `declined`, `expired`, `renewed`, `cancelled`, `reminded`, `asked`), `version`, `user_id`, `data` sin datos personales y `snapshot` (**cifrada**): la copia de lo que veía el cliente en esa versión y de lo que aceptó.
- `2027_11_23_920004`: `payment_links.sales_quote_id` y `sales_quote_version` (arriba).
- Sin migración (0.92.0): `ai_agent_settings.permissions` suma `quote` (`off` si no está) y `quote_limit` (`{amount, currency}`: hasta cuánto la manda sola). Lo que alguien firmó y espera su código no es una tabla: vive cifrado en Redis una hora (`quote-accept:*`, `AcceptCode`), como el código, del que solo queda la huella.
- Sin migración (0.93.0): `ai_agent_settings.permissions` suma `open_case` (`off` si no está) y `case_when` (cuándo abre un caso el agente, con las palabras del negocio; sin ella, las de siempre). En `support_case_events.data`, el paso `opened` de un caso que abrió el agente lleva `said` (se lo cuenta él en su respuesta: mientras nadie se lo diga sigue en `pending`) y `confirmed` (la persona leyó el resumen y dijo que sí: lo ve en su página como suyo).

La exportación de una persona incluye las que se le mandaron, con lo que contestó. Al borrarla quedan el número, las fechas y los totales, sin a quién, sin textos y sin firma; la que seguía abierta se retira y los borradores se van enteros. Fusionar contactos las pasa al que queda.

### El embudo que se llena solo (0.92.0)

`docs/diseno/venta-en-el-chat.md` §3 a §7 y §10 (`Services\Leads\Close`).

- `2027_11_23_920301`, en `leads`: `lost_reason_key` (varchar 40), el motivo de la lista del negocio (`lost_reason` sigue siendo lo que se escribió, ahora como detalle); `lost_reason_batch` (char 26), la vez en que se agruparon los textos viejos que le puso ese motivo, para deshacerla; `status_line` (**cifrada**), en qué quedó la conversación como dato y con su fecha, nunca como frase; `proposals` (**cifrada**), lo que la IA leyó en el chat y nadie ha confirmado, con la frase de donde salió.
- `2027_11_23_920302`: `lead_tasks.outcome` (`answered`, `no_answer`, `will_tell`, `other` o null): cómo le fue en esa llamada o tarea. `source` suma `call`: la llamada de WhatsApp que se hizo desde la app, con su id en `source_ref`.
- `2027_11_23_920303`, en `lead_settings`: `lost_reasons` (JSON `{on, list: [{key, label, off?}]}`; null: la lista de fábrica, apagada) y `ask_outcome` (preguntar «¿Cómo te fue?»; prendido).
- `2027_11_23_920304`: `lead_files` (prefijo `lfi`): los archivos de un lead, una copia aparte en el disco privado (`leads/{espacio}/`). `message_id` y `conversation_id` dicen de dónde salió (null si lo subió el equipo) y `added_by`, quién lo guardó; `name` va **cifrado**; `sha256` es único por lead: el mismo archivo no se guarda dos veces.
- Los datos que pide cada etapa van en `lead_pipelines.stage_rules.asks` (arriba).

La exportación de una persona incluye en qué quedó cada lead, el motivo, cómo fue cada llamada y sus archivos. Al borrarla se borran con sus leads, y los archivos también del disco. Fusionar contactos los pasa al que queda.

### Traer mi embudo (0.92.0)

`docs/diseno/venta-en-el-chat.md` §8. Las cambian solo `BringLeads`, `UndoImport` y `ReviewImport` (`Services\Leads\Import\Jobs`) y las rutas `leads/imports`.

- `2027_11_23_920401`: `lead_imports` (prefijo `lim`): una importación. `source` (`kommo`, `hubspot`, `pipedrive`, `zoho`, `bitrix24`, `clientify`, `sheet` u `other`), `filename`, `people_filename?` (el archivo de contactos), `file_hash` (para avisar si ya se trajo), `path` (la carpeta privada con sus filas, cifradas), `status` (`reading` → `draft` → `checking` → `ready` → `queued` → `running` → `completed` o `failed` → `undoing` → `undone`), `cursor` (la última fila guardada: va en la misma transacción que las filas), `totals`, `created_stages` (las etapas y los embudos que creó), `undo` (qué se quitó y qué se dejó), `issue_parts`, y `started_at`, `finished_at`, `settled_at` (los grupos ya se calcularon con esas personas, sin avisar) y `undone_at`. **Cifrado:** `facts` (lo que se leyó: columnas, etapas, responsables y motivos con sus conteos), `choices` (lo que se decidió), `preview` (cómo queda, con la muestra) y `errors` (las primeras filas por mirar). Índices (`workspace_id`, `status`) y (`workspace_id`, `file_hash`).
- `lead_import_rows` (misma migración): lo que hizo cada fila que entró: `line` (única por importación), `ref` (huella de la venta en el otro programa: no entra dos veces), `outcome` (`created`, `completed` o `joined`), `contact_id?`, `lead_id?`, `new_contact`, `lead_mark` y `contact_mark` (cómo quedaron: si cambian, alguien los tocó), `filled` (**cifrado**: lo que se completó en quien ya estaba, para devolverlo) y `undone` (`removed`, `restored` o por qué se dejó).
- `2027_11_23_920402`: `leads.imported_at` (cuándo llegó en un archivo; todo lo de antes es historia y no suma, `BroughtLeads`) e `import_id`, con índice (`workspace_id`, `import_id`). `leads.origin` es `import` y `source` dice de qué programa: `{channel: 'import', from: 'kommo'}`.

A los 7 días de terminar o deshacerse (`LeadImport::DAYS`, `igr:retention:purge`) se borran los archivos, lo cifrado y las marcas; quedan las cuentas y la huella de cada venta. La que nunca trajo nada se borra entera. Al borrar a una persona, sus filas quedan solo con la huella y su línea sale del archivo por corregir. Unir contactos las pasa al que queda (`ContactTables`).

### Cuando algo no pasa (0.93.0)

`docs/diseno/reglas-y-ritmo.md` §2 y §9. Las escribe solo `Flows\Watches` (`WatchList` y `ReviewWatches`). No guardan datos de nadie: solo qué chat o qué cita y desde cuándo espera.

- `2027_11_24_930001`: `flow_watches` (una fila por automatización prendida que espera algo, llave `flow_id`): `moment` (la clave de `WatchedMoment`), `signature` (la huella de lo que espera y cuánto: si cambia, la regla es otra y vuelve a contar), `counts_from` (desde cuándo cuenta: solo
  entra lo que **cumpla su tiempo** después; null, también lo que ya estaba así, porque la persona lo pidió) y `next_at` (cuándo se vuelve a mirar: cada 1 % de su tiempo, entre 1 y 15 minutos). Nace al prenderla y se va al pausarla, archivarla o borrarla.
- `2027_11_24_930002`: `flow_watch_hits` (llave `flow_id` y `thing_id`, el ULID del chat o de la cita): `since`, el comienzo de la espera con la que entró (otra espera del mismo chat tiene otro comienzo y vuelve a contar), `entered_at` (null: no pudo entrar, se intenta hasta
  cinco veces) y `tries`. Se purga a los 90 días de haber entrado; nunca antes de 60, porque la revisión mira hasta 30 días atrás.
- `flow_runs.context.watch`: con qué espera entró el recorrido (`moment`, `subject`, `thing`, `since`, `settings` y `settled`, cuando fue la propia automatización la que cerró la espera).
- `2027_11_24_930101`: dos relojes del chat. `conversations.answered_at`, cuándo le contestó de verdad una persona o el agente (`last_outbound_at` también lo mueve lo que sale solo: la bienvenida, «¿Sigues ahí?» o la propia automatización), y
  `conversations.pending_since`, desde cuándo está en espera (lo escribe `UpdateConversation::status`; fuera de `pending` queda vacío). Quien le conteste a un cliente por un camino nuevo escribe `answered_at` junto con `last_outbound_at` y quita `awaiting_since`. Índice `conversations_answered` (negocio, estado,
  respuesta). Los abiertos toman lo último que salió y los que están en espera, cuándo los dejaron así.
- `2027_11_24_930102`: `conversation_notes.flow_id`, la automatización que dejó la nota (sin persona y sin esto, la escribió la IA).
- `2027_11_24_930103`: índice `leads_stage_since` de `leads` (negocio, etapa, desde cuándo está en ella).
- `2027_11_24_930104`: índice `payment_links_ws_status_created` de `payment_links` (negocio, estado, cuándo se creó). `reminded_at` lo escriben «Recordar» y la automatización que lo recuerda: a lo sumo una vez por día del negocio.
- `2027_11_24_930105`: `sales_quotes.waiting_since`, desde cuándo se espera la respuesta del cliente: lo último que hizo el negocio (`QuoteDesk`: mandarla, cambiarla, recordarla, darle otra fecha). Vacío si no espera nada o si el cliente preguntó algo y falta contestarle. Con su índice.
- `2027_11_24_930106`: `orders.needs_shipping`, si el pedido se le lleva al cliente (lo escribe `OrderProjector` con el método de envío; vacío si no se sabe, y entonces no espera nada), con el índice `orders_to_ship`. De los que ya estaban, solo los de los últimos 130 días que pagaron envío.
- `2027_11_24_930107`: `store_subscriptions` (prefijo `ssu`): las suscripciones de la tienda como están hoy, una fila por sitio y número (`external_id`): `contact_id`, `status`, `next_payment_at`, `dated_at` (desde cuándo se sabe esa fecha), `total`, `currency`, `billing_period`, `as_of` (la fecha del último evento
  aplicado: uno más viejo no la pisa) y `reminded_at` (el último recordatorio de ese cobro). La escribe `SubscriptionProjector` con los `subscription.*`; las de antes las llena `igr:subscriptions:fill` desde ClickHouse. Entra en la unión, la exportación y el borrado de una persona.
- Lo que una automatización le hace a un chat queda en `conversation_events` con el actor `flow` y cuál fue en `data.flow` (`fl_…`, `Inbox\Support\ChatActor`). El tipo `rule_move` (`{flow}`, `{via: late}` o `{via: says}`) no se muestra: es cada vez que una regla lo pasó de unas manos a otras, para
  contar las tres del día (`RuleMoves`).

### «Si el cliente dice…», muchos por lo mismo y avisos del momento (0.93.0)

`docs/diseno/reglas-y-ritmo.md` §3, §4 y §9. Ninguna guarda lo que escribió un cliente.

- `2027_11_24_930201`: `message_conditions` (prefijo `mco`), una fila por idea. **La idea vive donde se usa** (el disparador, la condición o la regla de reparto) y esta tabla se arma con ellas (`Says\PhraseList::sync`), nunca al revés: por eso no hay ideas huérfanas ni un `id` guardado en las automatizaciones. `phrase_key` es la
  huella de la frase sin tildes, mayúsculas ni signos; `blocked`, el tema delicado del que busca enterarse (`health`, `faith`, `politics`, `intimate`, `origin`, `union`): esa no se pregunta; `checked_at`, cuándo la revisó la IA. Una idea que se deja de usar conserva su fila con sus aciertos.
- `message_condition_reads` (misma migración), una fila por mensajes seguidos, con la llave del último que dice algo: `asked`, las ideas que se preguntaron; `said`, `{phrase_key: [mensaje, desde, largo]}`, en qué mensaje y en qué parte está la frase, **sin copiarla**; `failed`, por qué no se pudo leer (cuenta como «no» y esas ideas no quedan en
  `asked`, para poder preguntarlas otra vez). Es lo que hace que un mensaje se pregunte una sola vez. Se purga a los 90 días.
- `flow_runs.context.said` y los detalles del paso de la condición guardan esa misma ubicación, `[mensaje, desde, largo]`; la frase se lee del mensaje al mostrarla (`Flows\Says\SaidQuotes`).
- `2027_11_24_930202`: `agent_moments` (prefijo `amo`), los avisos del momento: `text` (280 letras), `ends_at` en UTC, `incident_id` si salió de un problema, `created_by`, `removed_at` y `removed_by`. Vale el que no se quitó y no ha vencido; no hay un trabajo que los apague. Se purga a los 90 días de vencer.
- `2027_11_24_930203`: `chat_incidents` (prefijo `inc`): `name` (el de la IA; vacío, se dice con `labels`), `words` (raíces con las que se reconoce al que escriba después), `usual` y `threshold` (lo normal y desde cuántas personas dejó de serlo), `round` (cuántas veces ha subido) y `known_by` (quién dijo «Ya lo sé»). Se purga a los 180 días de empezar,
  con sus chats. `chat_incident_chats` no tiene llave única por chat: al unir dos contactos, el chat que queda recibe lo de los dos. Al borrar a una persona se van sus chats y con ellos sus filas; la cifra del problema queda.
- `workspaces.settings`: `inbox.incidents` (`false` lo apaga; sin nada, está prendido) y, en cada regla de `inbox.rules`, `when.says` con la idea.

### Que el cliente apruebe una campaña (0.94.0)

`docs/diseno/para-la-agencia.md` §3 y §7. Las escribe solo `App\Domain\Approvals` (`RequestApproval`, `AnswerApproval`, `CancelApproval`, `ApprovalGate` y el reloj `igr:approvals:tick`). No guardan a ninguna persona de la lista de la campaña.

- `2027_11_25_940201`: `approval_requests` (prefijo `apq`), lo que se le pide a **una** persona. `channel`: por dónde le llega: `app` (alguien del equipo, en `approver_id`), `email` o `whatsapp` (alguien sin cuenta) o `panel` (la aprobó en la app quien puede hacerlo, sin que nadie se la pidiera: así
  también queda la prueba). `approver_name` y `approver_contact` (su correo, o su WhatsApp en E.164) van **cifrados**. `on_approve`: `send` (sale sola en su fecha) o `notify` (le avisa a quien la pidió). `link_hash`: la huella sha256 de la clave del enlace; la clave no se guarda. `expires_at`:
  cuándo deja de servir el enlace, con la última de sus campañas.
- La misma migración crea `approval_items` (prefijo `aqi`): cada campaña de ese pedido. `live`: la que manda en su campaña, una como mucho; al pedirla otra vez, al anularla o al quitarla deja de mandar y queda para la historia. `seen` (JSON): la copia de lo que esa persona vio, por partes (el mensaje
  ya armado con una persona de ejemplo, el asunto, las versiones, por dónde sale, a quién, a cuántas personas, cuándo, el costo y el cupón), y `fingerprint`, la huella de lo que aprueba. `due_at`: hasta cuándo se puede responder; `remind_at` y `reminded_at`, su único recordatorio.
  `answered_by` (si respondió con su cuenta: en la app, o en el enlace con su panel abierto en ese navegador), `answered_name` y `comment` (**cifrados**; lo que pidió cambiar) y `answered_from`, el aparato y la red recortada («celular · Android · Chrome · red 190.24.x.x»), nunca la dirección completa. `outcome`: qué pasó al aprobarla (`scheduled`, `waiting_meta`,
  `notified` o `held`, con el porqué en `outcome_note`; `replaced` en la que se cerró porque se pidió otra vez). `changed` (JSON): qué cambió si dejó de valer: `{parts: […]}` o `{grew: {people: [antes, ahora], cost: [antes, ahora]}}`. `previous_id`: lo último que esa misma persona vio de esa campaña,
  para mostrarle qué cambió.
- La regla «Toda campaña necesita aprobación» va en `workspaces.settings.campaign_approval` (JSON: `required`, `users`, `guest` **cifrado**, `since`, `changed_at` y `changed_by`); sin esa clave, apagada.

Duplicar una campaña no copia sus aprobaciones. Al borrar una campaña o el negocio se van con ella. Retención, en `cumplimiento.md` §10.

### Mejorar una vez y llevarlo a todos (0.94.0)

`docs/diseno/para-la-agencia.md` §2 y §7. Las escribe solo `Agency\Rollout` (`TemplateVersions`, `Installs` y `RolloutWorker`). No guardan datos de clientes finales. Se consultan siempre por `account_id` y solo de negocios que siguen
siendo de esa cuenta: un cliente que sale de la agencia deja de aparecer y se queda con sus piezas.

- `2027_11_25_940101`: `agency_template_versions` (única por `template_id` y `number`): `payload`, el paquete o el kit ya sin lo propio de ningún negocio; `parts`, la huella de cada parte (`{pieza: {parte: huella}}`), con la que se compara sin volver a leer el paquete;
  `hash`; `changes`, lo que cambió frente a la anterior, en palabras y con el antes y el después; `source_workspace_id`, de qué cliente se guardó (solo lo ve la agencia). Se conservan las 30 últimas y las que algún cliente todavía tiene. La 1 de las plantillas de antes se
  escribe la primera vez que se usan. Y en `agency_templates`, `version` y `source_piece_id`.
- `2027_11_25_940102`: `agency_installs` (prefijo `agi`, única por `template_id`, `workspace_id` y `unit`): esta pieza de este cliente vino de esta plantilla, en esta `version`. `unit` es la pieza dentro de un kit (`main` si no es un kit); `piece_id` queda nulo si la borraron.
  `delta` guarda lo que quedó distinto de esa versión **al llegar**: la huella sale de volver a exportar lo que quedó, no de lo que se mandó, y así lo que ajusta el importador no parece un cambio del cliente. `aliases`, los pasos que ahí llevan otro número; `names` (**cifrado**), cómo
  se llamaba el negocio ese día; `detached_at`, «Que siga por su lado»; `stamp`, `changed`, `uses` y `checked_at`, lo último que se comparó, para no repetirlo si nada se movió.
- `2027_11_25_940103`: `agency_rollouts` (prefijo `aro`), una fila por envío: `version`, `publish` («Publicarla en los que están igual»), `summary` y `created_by`. Y `agency_rollout_clients`, una por cliente y pieza (única por `rollout_id`, `workspace_id` y `unit`):
  - `action`: `update` (estaba igual), `merge` (se sumó a lo suyo), `replace` (se puso la nueva) o `add` (no la tenía). `status`: `pending`, `draft` (llegó y falta publicarla), `waiting` (espera a Meta), `live`, `failed`, `skipped` o `undone`.
  - `doing` (`apply`, `publish` o `undo`): lo que está en la cola; con más de cinco minutos sin moverse, `igr:agency:rollouts` lo retoma (tres intentos). `asked_by`: quién lo pidió, que es quien sale en el registro del cliente.
  - `kept` (lo que cambiaron los dos y quedó como lo tenía el cliente), `notes` y `error`, en palabras y sin nombrar a otro cliente; `ask`: qué hay que decidir antes de deshacer (`changed_since` o `turned_on`).
  - `before` y `after` (**cifrados**): cómo estaba, para deshacer, y lo que falta por publicar. `before` se borra a los siete días de haber llegado; si sigue por publicar, cuando se publica o se descarta.
- `2027_11_25_940104`: quita de `audit_logs` el nombre del cliente de origen y el del kit en lo que un cliente recibió de su agencia (`agency.strategy_received`, `agent.config_imported` y `agency.kit_applied`).

Al borrar un negocio se van las suyas (las que llevan `workspace_id`); al borrar una plantilla, sus versiones y sus enlaces, y los envíos quedan con su nombre.

### Cuánto costó cada cita y cuánto gana la agencia (0.94.0)

- `agency_client_prices` (nueva, por **cuenta** y no por negocio: el cliente va en `client_id`): `account_id`, `client_id`, `amount`, `currency`, `every` (`month`, `quarter`, `year`), `day` (1 a 31; en un mes más corto, el último), `month`? (un mes en que
  se cobra), `starts_on`, `ends_on`? (desde ese día ya no vale), `charged_month`? («Ya le cobré») y `told_on`? (el último cobro avisado). Un cambio de precio es otra fila. Sin datos de personas.
- Las citas por anuncio no guardan nada: se calculan. Índices nuevos: `appointments (workspace_id, created_at)` y `(workspace_id, updated_at)`, `audit_logs (subject_id, action)` y `leads (workspace_id, created_at)`.
- `account_user.notices` suma `charges`: por dónde quiere cada dueño «Cobros a tus clientes».

### Una web sin el plugin (0.95.0)

`docs/diseno/en-cualquier-web.md` §3, §5 y §7.

- `2027_11_26_950001`: `sites.install` (`plugin` o `script`), `sites.script_seen_at` y `sites.secret`, que ahora puede ir vacía: con la línea de código nada se firma, así que no hay una clave que cuidar. `sites.platform`
  suma `shopify`, `tiendanube`, `wix`, `webflow`, `squarespace` y `other`.
- `2027_11_26_950002`: `products.page_key` (índice con `site_id`): la huella de la dirección de cada producto. Con ella `ProductPage::find` sabe cuál está mirando una persona en una tienda sin nuestro plugin. La escribe quien lee el archivo de productos; en WooCommerce va vacía, porque el plugin ya dice el ID.
- Qué puede cada web lo dice solo `Sites\Support\SiteCapabilities` (`$site->can(…)`, `Site::whereCan(…)` y `SiteCapabilities::only()` para una consulta sin modelo). Nadie más mira `platform` ni `install`: WooCommerce conectado
  con la línea no manda pedidos.
- Si después instala el plugin, es la misma fila con su historial: pasa a `plugin`, recibe su clave y ya puede lo demás.
- `sites.script_seen_at` es la última **visita** en que se vio funcionar. Que esté **escrita** en la página se guarda aparte, en `web_installs` (`2027_11_26_950201`, prefijo `wln`), una fila por web con la línea:
  - `via`: pegada en la web (`code`) o con Google Tag Manager (`tag_manager`), donde no se puede ver en la página.
  - `html_seen_at` y `html_page`: cuándo y en qué página se vio escrita. `checked_at` y `last_check`: la última vez que se miró y qué pasó, en claves (`CheckWebLine`); nunca se guarda lo que dice la página.
  - `missing_since`, `misses` y `fails`: desde cuándo no está, en cuántas revisiones seguidas y cuántas no pudieron leerla. `next_check_at`: cuándo la mira `igr:sites:web-line` (vacía, no se mira sola).
  - `link_nonce`, `link_expires_at` y `link_created_by`: el enlace para quien maneja la web. La dirección no se guarda: se firma con el `link_nonce`, y borrarlo la anula.
- Las otras direcciones de una web con la línea usan `site_addresses`: `pending`, falta contestar «¿Es tuya?»; `allowed`, sí (y la que era la principal, que sigue funcionando); `current`, la principal si se cambió; `copy`, no es suya. Van con `no_auto`: aquí nada se decide solo ni se guarda aparte. Quitar una la borra, y si alguien abre la web desde ahí se pregunta otra vez. Como mucho 20 por web y tres sin contestar.

### Los productos del archivo de una tienda (0.95.0)

`docs/diseno/en-cualquier-web.md` §4, `Commerce\Feed`.

- `2027_11_26_950301`: `product_feeds` (`pfd_`): id, workspace_id, site_id, user_id?, status (`draft` mientras se mira la muestra, `active` en uso, `removed` se puede deshacer siete días), source (`url` o `file`), url? (cifrada: a veces trae una clave), filename?, format? (`google_xml`, `google_text`,
  `shopify`), answers? (la moneda y el signo de los centavos que dijo el dueño), look? (la muestra), task? y task_at? (`reading`, `saving` o `refreshing`), next_page? (Shopify, por páginas), etag?, last_modified?, file_hash?, products, data_at?, changed_at?, next_at?, offer_at? (cuándo empieza o termina la próxima
  oferta), failures, problem?, question?, alerted_at?, history? (las diez últimas), removed_at?. Cada web tiene como mucho uno en uso y un borrador.
- **De cuándo es el dato** está en `product_feeds.data_at`, no en cada producto: es la misma hora para todos, y si el archivo no cambió no hay que volver a escribir miles de filas para decirlo. Se mueve solo cuando la tienda confirma lo que está en uso.
- `products.product_feed_id?`: de cuál archivo salió; null si lo mandó el plugin. En esos productos:
  - `external_id` es el código que trae el archivo (hasta 64 caracteres, con letras y signos). Un producto con tallas es una fila `variable` con el código `g:` y el de su grupo, y cada talla una `variation` con su `parent_external_id`, su precio y su enlace.
  - `price` en 0 es «el archivo no lo dice» y `stock_status` en null, «sin dato»: ninguna pantalla los muestra como gratis ni como disponibles. `stock_qty` solo si el archivo trae la cantidad. `currency` es la de cada uno: un archivo puede traer dos.
  - `status` suma `withdrawn`: salió del catálogo porque alguien quitó el archivo o la web. Es lo que «Deshacer» devuelve; lo que ya había dejado de venir queda en `deleted`.
  - Las categorías nacen del nombre que trae el archivo, con un código propio: una «c» y su huella, 32 letras y números que sirven en `catalogo.categoria_<id>`.
- La conciliación nocturna con el plugin (`catalogHashes`) no los mira.
- Un negocio que se borra borra también sus archivos y lo que se guardó de ellos en el disco privado (`feeds/{negocio}/{archivo}/`).

### El correo que entra (0.96.0)

`docs/diseno/correo-que-entra.md` §8. Los modelos usan `BelongsToWorkspace`.

- `2027_11_27_960001`: en `conversations`, `thread_key` (vacío en todos los canales menos el correo: la huella del primer correo del hilo) y `subject` (**cifrado**). La llave única pasa a ser (`channel_account_id`, `contact_id`, `thread_key`):
  una persona tiene un solo chat por número, pero por correo puede tener varios temas a la vez.
- `2027_11_27_960002`: `inbound_mailboxes` (prefijo `imb`): cada dirección a la que un negocio reenvía sus correos. Es también una cuenta de la bandeja (`channel_accounts` con `channel = email` y `provider = mailbox`) que **recibe y no envía**:
  `ChannelAccount::sends()` la deja fuera de todo lo que busca por dónde mandar, y `holdsChats()` la suma a lo que conversa. `local_part` es lo de antes de la «@», única en toda la plataforma y nunca reutilizada; `public_address`, la del negocio
  (`ventas@…`), la que ve el cliente; `bank_notices`, si por ahí llegan avisos del banco; `verified_at` y `last_received_at`, para decir si funciona.
- La misma migración crea `inbound_emails` (prefijo `iem`): cada correo recibido y qué se hizo con él. `mail_key` (la huella de su `Message-ID`, única por buzón: el mismo correo dos veces no son dos), `state` (`received`, `chat`, `other` o `taken`: lo usó
  otra parte, como un aviso del banco), `kind` (`person`, `automatic`, `bulk` o `bounce`), `reason` (por qué no es un chat), `signed_by` (el dominio que lo firmó, si es el de quien dice que lo escribió), `writer` y `writer_bidx`, `subject`, `envelope`
  (`Message-ID`, `References`, para quién y con copia a quién) y `content` (lo que decía como venía, para «Ver el correo original»), todo **cifrado**. `stored` dice si el correo entero sigue en el disco privado (`mail/{espacio}/`): se borra en cuanto queda en
  un chat; el que no fue un chat, con su fila, a los 30 días.
- `2027_11_27_960003`: en `message_attachments`, `name` (**cifrado**: suele traer el nombre de la persona), `content_id` e `inline`: una imagen que va dentro del texto de un correo no se cuenta ni se muestra como un archivo aparte.
- `2027_11_27_960101`: en `inbound_mailboxes`, `provider` (dónde está el buzón que se reenvía: `gmail`, `workspace`, `outlook`, `m365` u `other`; de eso dependen los pasos y las causas cuando algo falla), `confirmation` (**cifrado**: el enlace y el
  código con los que Gmail pide confirmar el reenvío, y qué cuenta lo pidió) y `confirmation_at`. Se borra al usarlo o a los 7 días.
- `2027_11_27_960102`: `inbound_mail_senders` (prefijo `ims`): lo que alguien del equipo dijo de los correos de una dirección. `address` (**cifrada**) con `address_bidx` (única por negocio: una sola fila por dirección), `goes_to` (`chat` u `other`) y
  `said_by`. Vale para los que lleguen después y no se vence.
- `2027_11_27_960201`: `users.mail_signature` (**cifrada**: `{off?, name?, role?, phone?}`): la firma de cada persona al responder un correo, la misma en todos sus negocios. Vacía, se arma con su nombre y el del negocio donde responde.
- `2027_11_27_960202`: `ai_agent_settings.mail` (JSON, `AgentMail`): `mode` (`off` | `assist` | `auto`), `addresses` (las que hacen otra cosa que las demás, por su `cha_`), `tone`, `length`, `emojis`, `greeting`, `closing` y `examples` (hasta 6 `{id, mail, reply}`; lo que
  escribió el cliente, sin correos ni teléfonos). Null: no contesta. Entra en `draft` y en `ai_agent_versions`.
- Sin migración: `messages.payload.mail` lleva lo de cada correo (su `Message-ID`, a quién contesta, quién estaba, los archivos que no se guardaron y, en lo que sale, la copia y desde dónde), y `inbox_settings.response.mail_minutes`, cuánto puede esperar un correo (240).
- `2027_11_27_960301` a `960303`: los avisos del banco (§5 de ese documento).
  - `bank_notice_senders` (prefijo `bns`): un banco, que aquí es el `domain` que firma sus correos (único por negocio). `recipients` (**cifrado**): a qué correos del negocio le escribe, si el banco firma eso. `auto_confirm`, `auto_cap`, `auto_by` y
    `auto_at`: si los claros se confirman solos, hasta cuánto y quién lo prendió; `auto_off_reason` y `auto_off_at`, por qué se apagó; `streak_from`, desde cuándo se cuentan los confirmados bien.
  - `bank_notice_patterns`: cada tipo de aviso de ese banco. `kind` es `income` o `ignore` (no es plata que entra), `ways` (**cifrado**) dice qué rodea a cada dato y `style`, cómo separa los miles y los decimales.
  - `bank_payments` (prefijo `bpa`): cada aviso. `state` es `unread` (falta enseñarlo), `unproven` (sin la firma del banco: no guarda valor), `open`, `confirmed` o `dismissed`. `mail_key` es única por negocio: el mismo correo cuenta una vez.
    `payer` y `reference`, **cifrados**, con `reference_bidx` para encontrar la repetida. Al confirmarlo: `target_kind`, `target_id` y `target_label` (de qué es), `outcome` (`paid`, `part`, `already` o `noted`), `record_id` (el cobro anotado en
    `payment_links`, con `provider = bank`), `was_clear` (lo había propuesto la app), `auto` y quién lo hizo.
- En `platform_settings`, `inbound.*`: por dónde se recibe, el subdominio, la región y la dirección fija, que se cambian en la pantalla; y lo que anota la app sola: para qué dominio quedó listo (`ready_for`), el tema de avisos y el sitio de Amazon, y la
  clave y el secreto de la otra puerta (cifrados).

La exportación de una persona incluye los correos que no quedaron en un chat (`other_emails`) y lo que el equipo dijo de sus direcciones (`email_rules`). Al borrarla se van las dos cosas, con lo guardado en el disco. También incluye los pagos que avisó el banco y son suyos (`bank_payments`); al borrarla queda cada pago con su valor y su fecha, sin quién lo hizo. Fusionar contactos los pasa al que queda, y cada hilo sigue siendo un chat aparte.
