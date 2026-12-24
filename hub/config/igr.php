<?php

/*
 * Configuración propia de Imagina Growth. Ver hub/CLAUDE.md y docs/api-connector.md.
 */
return [

    // URL pública del panel y de la ingesta (docs/api-connector.md §3.3).
    'urls' => [
        'app' => env('IGR_APP_URL', env('APP_URL', 'http://localhost:8000')),
        'ingest' => env('IGR_INGEST_URL', env('APP_URL', 'http://localhost:8000')),
    ],

    // Clave maestra del índice ciego (HMAC). Cada espacio de trabajo deriva la suya con HKDF.
    // Nunca se rota sin reindexar: cambiarla rompe las búsquedas por correo y teléfono.
    'blind_index_key' => env('IGR_BLIND_INDEX_KEY'),

    // 2FA obligatoria para owner, admin y agency_owner (modulos.md M01).
    'require_two_factor' => (bool) env('IGR_REQUIRE_2FA', true),

    'connect' => [
        'code_ttl_minutes' => 10,
        'allow_insecure_site_urls' => (bool) env('IGR_ALLOW_HTTP_SITES', env('APP_ENV') !== 'production'),
    ],

    // Firma entre el plugin y el hub (docs/api-connector.md §2). La v2 cubre el método, la ruta, la consulta y un
    // nonce; la v1 (plugins anteriores a la 0.1.4) solo el cuerpo y la hora. Cuando todos los sitios tengan la 0.1.4 o
    // más nueva (Plataforma → Instalación lo dice), se apaga en Plataforma → Ajustes → Registro y seguridad (F17; respaldo
    // IGR_SIGNATURE_ACCEPT_V1=false) y el hub deja de aceptar la v1.
    'signature' => [
        'tolerance_seconds' => 300,
        'previous_secret_grace_hours' => 24,
        'accept_v1' => (bool) env('IGR_SIGNATURE_ACCEPT_V1', true),
    ],

    // Registro abierto a cualquiera (true) o solo por invitación (false, por defecto; Plataforma → Ajustes, F17). Desde la 0.67.0
    // una instalación nueva no queda abierta: la primera persona la crea `igr:admin:create` (App\Support\Registration).
    'registration_open' => (bool) env('IGR_OPEN_REGISTRATION', false),

    // 0.67.0 (auditoría de seguridad A7/D4 y A16): cuentas directas que una persona crea por su cuenta con «Crear espacio de
    // trabajo» (sin contar las de la plataforma ni las de una agencia; 0 = sin tope) e invitaciones por día y por negocio.
    'self_service_accounts' => (int) env('IGR_SELF_SERVICE_ACCOUNTS', 2),
    'invitations_per_day' => (int) env('IGR_INVITATIONS_PER_DAY', 50),

    // Páginas legales de la plataforma (0.42.0, docs/guias-conexiones.md §5): /legal/privacidad, /legal/terminos y
    // /legal/borrado-de-datos, con estos datos de la empresa que opera la plataforma (Plataforma → Ajustes → Páginas
    // legales). Sin razón social se usa el nombre de la marca; sin correo, el de facturación o el remitente. Con
    // privacy_url o terms_url (las páginas propias de la empresa), las guías de Meta y Google muestran esas.
    'legal' => [
        'company_name' => env('IGR_LEGAL_COMPANY_NAME'),
        'contact_email' => env('IGR_LEGAL_EMAIL'),
        'address' => env('IGR_LEGAL_ADDRESS'),
        'country' => env('IGR_LEGAL_COUNTRY', 'CO'),
        'effective_date' => env('IGR_LEGAL_EFFECTIVE_DATE'),
        'privacy_url' => env('IGR_LEGAL_PRIVACY_URL'),
        'terms_url' => env('IGR_LEGAL_TERMS_URL'),
        // Dónde están los servidores y las copias de seguridad (LegalPages::hosting): **el** lugar del nombre del proveedor y
        // de su país. Lo dicen la política de privacidad (§8 y §9) y la guía de la política de los negocios. Si migras a otro
        // proveedor, cámbialo aquí, con IGR_LEGAL_HOSTING_PROVIDER/COUNTRY o en Plataforma → Ajustes → Páginas legales.
        'hosting_provider' => env('IGR_LEGAL_HOSTING_PROVIDER', 'netcup'),
        'hosting_country' => env('IGR_LEGAL_HOSTING_COUNTRY', 'Alemania'),
        // Días para cumplir un pedido de borrado (lo que dice la página de borrado y la respuesta a Meta).
        'deletion_days' => 30,
    ],

    'ingest' => [
        'shards' => (int) env('IGR_INGEST_SHARDS', 4),
        'stream_prefix' => 'ingest:',
        'consumer_group' => 'ingest-workers',
        // Tope por shard por si los workers se detienen; lo normal es que el worker recorte lo confirmado.
        'stream_maxlen' => (int) env('IGR_INGEST_STREAM_MAXLEN', 250_000),
        'trim_every_seconds' => 5,
        'max_failures' => 5,             // un evento que falla solo 5 veces con la base disponible va a ingest_rejections
        'max_event_bytes' => 32 * 1024,
        'server_batch_max_events' => 500,
        'server_batch_max_bytes' => 1024 * 1024,          // comprimido
        'server_batch_max_inflated_bytes' => 16 * 1024 * 1024,
        'browser_batch_max_events' => 20,
        'browser_batch_max_bytes' => 64 * 1024,
        'dedupe_ttl_seconds' => 4 * 24 * 3600,      // cubre los reintentos del plugin (~3 días)
        'clickhouse_flush_rows' => 5000,
        'clickhouse_flush_ms' => 1000,
        'worker_read_count' => 500,
        'worker_block_ms' => 1000,
        'rejection_retention_days' => 7,
        // Lo que llega desde otra dirección con las claves de una tienda (0.84.0, api-connector.md §4.3) espera la respuesta
        // del dueño estos días y hasta este tamaño por dirección (comprimido y cifrado). Más allá, el plugin lo conserva.
        'held_days' => 30,
        'held_max_bytes' => (int) env('IGR_INGEST_HELD_MAX_BYTES', 100 * 1024 * 1024),
        'schemas_path' => resource_path('schemas/events'),
    ],

    // Valores por defecto del sitio (docs/api-connector.md §5.1, eventos.md §5).
    'site_defaults' => [
        // Con los estados de los plugins de envío (0.75.0, `ShippingSettings::STATUSES`): un pedido despachado sigue pagado.
        // En contraentrega no cuentan: ahí mandan `cod_paid_statuses`.
        'paid_statuses' => ['processing', 'completed', 'shipped', 'partial-shipped', 'in-transit', 'out-for-delivery', 'delivered'],
        'cod_gateways' => ['cod'],
        'cod_paid_statuses' => ['completed'],
        'offline_gateways' => ['bacs', 'cheque', 'cod'],
        'excluded_roles' => ['administrator', 'shop_manager'],
        'backfill_months' => 24,
        'early_capture' => false,
    ],

    // Kit de marca del negocio (modulos.md M01, 0.30.0): al conectar un sitio el hub lee su portada en la cola y deja el
    // logo y los colores para confirmar. En las pruebas va apagado (la cola es `sync`); las del kit lo encienden.
    'brand_kit' => [
        'detect_on_connect' => (bool) env('IGR_BRAND_DETECT_ON_CONNECT', true),
    ],

    // Vista previa fiel de los widgets (W1, 0.30.0): los paquetes del navegador que pinta el editor. En el paquete de la
    // versión van en resources/widget-bundles (infra/release/build.sh); en desarrollo se leen de connector/assets.
    'widget_bundles' => env('IGR_WIDGET_BUNDLES'),

    'min_plugin_version' => '0.1.0',

    // Versión del plugin que trae este paquete del hub en public/downloads (infra/release/build.sh). Una prueba la
    // compara con la cabecera de connector/imagina-growth-connector.php: suben juntas.
    'plugin' => [
        'latest_version' => env('IGR_PLUGIN_LATEST_VERSION', '0.1.32'),
        'download_path' => '/downloads/imagina-growth-connector.zip',
    ],

    // Grupos (M04, 0.32.0 K8): calcularlos sin avisar a las automatizaciones al instalar la biblioteca y al terminar una
    // importación (`ComputeSegmentsQuietly`). Las pruebas lo apagan (phpunit.xml) salvo las suyas.
    'segments' => [
        'compute_after_setup' => (bool) env('IGR_SEGMENTS_COMPUTE_AFTER_SETUP', true),
    ],

    // Analítica (M05): caché de 5 min por consulta, que se invalida cuando llegan eventos nuevos.
    // Se apaga para medir el criterio de la Fase 1 sin caché.
    'analytics' => [
        'cache' => (bool) env('IGR_ANALYTICS_CACHE', true),
    ],

    'clickhouse' => [
        'url' => env('CLICKHOUSE_URL', 'http://127.0.0.1:8123'),
        'database' => env('CLICKHOUSE_DATABASE', 'igr'),
        'username' => env('CLICKHOUSE_USERNAME', 'default'),
        'password' => env('CLICKHOUSE_PASSWORD', ''),
        'timeout' => (int) env('CLICKHOUSE_TIMEOUT', 30),
    ],

    // API pública y servidor MCP (M19): peticiones por minuto si el plan no fija `api_requests_per_minute`.
    'api' => [
        'per_minute' => (int) env('IGR_API_PER_MINUTE', 120),
        // Conectar los productos de Imagina sin copiar el token (0.34.0, A14; docs/api-publica.md §8.1): a qué dominios
        // puede volver la autorización (el mismo o un subdominio, solo https; separados por comas) y cuánto vive el
        // código. Una URL de vuelta fuera de esta lista no se usa nunca.
        'ecosystem' => [
            // Dominios de los productos (0.67.0, auditoría C6): vale el dominio mismo y `<producto>.<dominio>`, no
            // cualquier subdominio. Con las URL exactas de un producto (abajo), solo esas.
            'redirect_hosts' => explode(',', (string) env('IGR_ECOSYSTEM_REDIRECT_HOSTS', 'imagina.cloud,imaginalaweb.com')),
            // URL de vuelta exactas de cada producto, separadas por comas (opcional; con ellas no sirve ninguna otra).
            'redirect_uris' => [
                'crm' => env('IGR_ECOSYSTEM_CRM_REDIRECT_URIS'),
                'base' => env('IGR_ECOSYSTEM_BASE_REDIRECT_URIS'),
                'proposals' => env('IGR_ECOSYSTEM_PROPOSALS_REDIRECT_URIS'),
                'reports' => env('IGR_ECOSYSTEM_REPORTS_REDIRECT_URIS'),
                'search' => env('IGR_ECOSYSTEM_SEARCH_REDIRECT_URIS'),
                'turbo' => env('IGR_ECOSYSTEM_TURBO_REDIRECT_URIS'),
            ],
            'code_minutes' => 10,
            // Dónde empieza «Conectar» en cada producto (opcional, https): con ella, el botón del hub lleva al producto,
            // que pide la autorización; sin ella, la tarjeta solo sale si el producto tiene otro camino (0.80.0,
            // `EcosystemPresets::WAYS`).
            'connect_urls' => [
                'crm' => env('IGR_ECOSYSTEM_CRM_CONNECT_URL'),
                'base' => env('IGR_ECOSYSTEM_BASE_CONNECT_URL'),
                'proposals' => env('IGR_ECOSYSTEM_PROPOSALS_CONNECT_URL'),
                'reports' => env('IGR_ECOSYSTEM_REPORTS_CONNECT_URL'),
                'search' => env('IGR_ECOSYSTEM_SEARCH_CONNECT_URL'),
                'turbo' => env('IGR_ECOSYSTEM_TURBO_CONNECT_URL'),
            ],
        ],
    ],

    // Webhooks salientes (M19). Un corte no los apaga (0.80.0, TrackWebhookHealth): tras N fallos seguidos se guarda lo
    // que toca enviar y se prueba cada tanto; pasada una hora se avisa a los dueños, y solo tras tres días sin una sola
    // respuesta buena se pausan. Las URLs privadas (localhost, redes internas) solo se aceptan en local y pruebas,
    // salvo que se diga otra cosa.
    'webhooks' => [
        'hold_after_failures' => (int) env('IGR_WEBHOOKS_HOLD_AFTER_FAILURES', 15),
        'warn_after_minutes' => (int) env('IGR_WEBHOOKS_WARN_AFTER_MINUTES', 60),
        'pause_after_hours' => (int) env('IGR_WEBHOOKS_PAUSE_AFTER_HOURS', 72),
        'allow_private_urls' => env('IGR_WEBHOOKS_ALLOW_PRIVATE_URLS') !== null
            ? (bool) env('IGR_WEBHOOKS_ALLOW_PRIVATE_URLS')
            : in_array(env('APP_ENV', 'production'), ['local', 'testing'], true),
    ],

    // Lo más que se baja de una URL de salida (0.67.0, seguridad E4): `SafeHttp` corta la descarga al pasar este tope
    // aunque el servidor no diga el tamaño (Transfer-Encoding: chunked) o mienta en Content-Length. Cada uso puede pedir
    // uno menor (la base de conocimiento, el tono de marca, las acciones propias, los archivos de la bandeja).
    'outbound' => [
        'max_response_mb' => (int) env('IGR_OUTBOUND_MAX_RESPONSE_MB', 20),
    ],

    // La Content-Security-Policy del panel (0.67.0, seguridad F24; App\Support\Html\PanelCsp): la SPA solo corre guiones
    // del propio hub, los del HTML con el nonce de la petición y el SDK de Meta. Orígenes extra separados por comas, con
    // https (por ejemplo `https://challenges.cloudflare.com` si se agrega un captcha); lo que no sea un origen https se ignora.
    'csp' => [
        'script_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('IGR_CSP_SCRIPT_HOSTS', ''))))),
    ],

    // Tasas de cambio diarias (F11, igr:fx:update): unidades de cada moneda por 1 USD para mostrar el costo estimado
    // de los mensajes en la moneda del espacio de trabajo. La fuente por defecto es el acceso libre de ExchangeRate-API
    // (https://www.exchangerate-api.com/docs/free): sin llave, se actualiza una vez al día, se puede guardar y pide
    // mostrar «Rates By Exchange Rate API» con su enlace donde se usan las tasas. Si falla, rige la última tasa conocida;
    // el superadmin puede fijar una tasa a mano por moneda (Plataforma → Tasas de cambio), por ejemplo la oficial del
    // BCV para VES, que no tiene API.
    'fx' => [
        'url' => env('IGR_FX_URL', 'https://open.er-api.com/v6/latest/USD'),
        'source' => 'open.er-api.com',
        'attribution_url' => 'https://www.exchangerate-api.com',
        'currencies' => ['COP', 'MXN', 'VES', 'PEN', 'CLP', 'ARS', 'EUR'],
        // Más viejo que esto (sin tasa manual), Plataforma e igr:doctor avisan.
        'stale_after_days' => 3,
    ],

    // Purga por retención (R14, igr:retention:purge cada noche), en días. ingest_rejections usa
    // ingest.rejection_retention_days; webhook_deliveries, igr:webhooks:prune (30); conversion_deliveries, el TTL de
    // ClickHouse (90).
    'retention' => [
        'failed_jobs' => (int) env('IGR_RETENTION_FAILED_JOBS_DAYS', 30),
        'job_batches' => 7,
        'connect_codes' => 7,
        'invitations' => 30,
        'password_resets' => 1,
        'flow_run_steps' => (int) env('IGR_RETENTION_FLOW_STEPS_DAYS', 180),
        'ai_agent_turns' => (int) env('IGR_RETENTION_AGENT_TURNS_DAYS', 180),
        // Aprobar una campaña con un enlace (0.94.0): el correo o el WhatsApp de quien aprueba, desde que vence su enlace. La prueba (quién,
        // cuándo y qué vio) dura lo que los mensajes.
        'approval_contacts' => 90,
        // Mensajes (cumplimiento.md §10: 24 meses y después archivo agregado en `message_archive_daily`). Nunca baja
        // de 90 días ni de la ventana de atribución más larga más 60 días (RetentionPurgeCommand).
        'messages' => (int) env('IGR_RETENTION_MESSAGES_DAYS', 730),
    ],

    // Eventos del hub hacia ClickHouse (R4): auto = por la cola dentro de una petición web y en el momento en consola
    // (con la cola de respaldo si ClickHouse falla); queue = siempre por la cola; direct = siempre en el momento.
    'hub_events' => [
        'write' => env('IGR_HUB_EVENTS_WRITE', 'auto'),
    ],

    // GET /health y /health/ready (S16): en público solo dicen ok o fallo; el detalle de dependencias sale desde la
    // propia máquina (127.0.0.1, sin pasar por Caddy) o con este token en `X-IGR-Health-Token` o `Authorization: Bearer`.
    'health' => [
        'token' => env('IGR_HEALTH_TOKEN'),
        // En público (sin el token ni desde la máquina): consultas por minuto por IP y segundos que se reutiliza la
        // respuesta (0.67.0, F15/B20: cada consulta tocaba MariaDB, ClickHouse y Redis).
        'public_per_minute' => (int) env('IGR_HEALTH_PUBLIC_PER_MINUTE', 60),
        'public_cache_seconds' => (int) env('IGR_HEALTH_PUBLIC_CACHE_SECONDS', 5),
    ],

    // Dominios propios de las agencias (M22): el CNAME al que deben apuntar el panel, los enlaces y la página de reservas.
    'custom_domains' => [
        // A dónde apuntan con CNAME los dominios propios de las agencias: por defecto, el dominio del panel.
        'cname_target' => env('IGR_CUSTOM_DOMAINS_CNAME', parse_url((string) env('APP_URL', ''), PHP_URL_HOST) ?: 'growth.imagina.cloud'),
        // Dominios propios por cuenta (0.67.0, F25): cada uno verificado pide certificados a Let's Encrypt con la cuenta
        // del servidor (300 pedidos cada 3 horas para todos).
        'max_per_account' => (int) env('IGR_CUSTOM_DOMAINS_MAX_PER_ACCOUNT', 100),
    ],

    // «Ask» de Caddy antes de un certificado bajo demanda (0.67.0, F4, App\Support\Net\TlsAsk): cuántos «no» por minuto
    // se recuerdan (un minuto cada uno). Más allá, se consulta la base sin guardar nada.
    'tls_ask' => [
        'miss_cache_per_minute' => (int) env('IGR_TLS_ASK_MISS_CACHE_PER_MINUTE', 600),
    ],

    // Imagina Base (0.64.0, modulos.md M19): la dirección de Base y el ritmo de la API. Base deja 300 peticiones por
    // minuto por llave y 1.200 por empresa; nos quedamos por debajo para no chocar con otras integraciones del cliente.
    'imagina_base' => [
        'url' => env('IGR_IMAGINA_BASE_URL', 'https://base.imagina.cloud'),
        'per_minute' => (int) env('IGR_IMAGINA_BASE_PER_MINUTE', 240),
        'timeout' => (int) env('IGR_IMAGINA_BASE_TIMEOUT', 25),
    ],

    'roles' => [
        'workspace' => ['owner', 'admin', 'marketing', 'agent', 'viewer'],
        'account' => ['agency_owner', 'agency_member'],
    ],
];
