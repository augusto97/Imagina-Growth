<?php

/*
 * Lo público (0.67.0, auditoría de seguridad B): topes de la ingesta del navegador, el chat de la web, los formularios y
 * las páginas del hub. Las claves por red usan `App\Support\Net\ClientIp` (IPv4 tal cual, IPv6 por su /64): son
 * generosas porque en LATAM muchas personas comparten una IPv4 (CGNAT de los operadores móviles) y se suman a topes por
 * sitio, visitante, conversación, correo o teléfono. Un tope que se pasa responde 429 con `Retry-After`.
 */
return [

    // Una clave pública que no existe se recuerda estos segundos sin consultar la base otra vez (B19).
    'unknown_key_cache_seconds' => 30,
    // Todas las peticiones a /p/* de una misma red por minuto (B19): un techo alto, por encima de los topes de cada
    // ruta, que también cuenta las claves inventadas y los Origin falsos.
    'per_network_per_minute' => (int) env('IGR_PUBLIC_PER_NETWORK', 3000),

    // POST /v1/b (B4, B19, F1).
    'ingest' => [
        'per_network_per_minute' => (int) env('IGR_INGEST_BROWSER_PER_NETWORK', 600),
        'per_site_per_minute' => (int) env('IGR_INGEST_BROWSER_PER_SITE', 20000),
        // Contrapresión: con el stream del navegador de un shard por encima de esto, /v1/b responde 429 sin escribir.
        'browser_backlog' => (int) env('IGR_INGEST_BROWSER_BACKLOG', 200_000),
        // Y con el de los eventos firmados por encima de esto, /v1/s responde 503: el plugin reintenta (nada se pierde).
        'server_backlog' => (int) env('IGR_INGEST_SERVER_BACKLOG', 2_000_000),
        // El user agent viaja al worker solo para el dispositivo: más que esto no es de un navegador (F1).
        'user_agent_max' => 512,
        // Dedupe de los eventos del navegador: el tracker reintenta en la misma visita; los días de reintentos son del plugin.
        'browser_dedupe_ttl_seconds' => (int) env('IGR_INGEST_BROWSER_DEDUPE_TTL', 6 * 3600),
    ],

    // Chat de la web (B2). Los topes del sitio no bloquean a nadie: el chat entra sin la IA y lo atiende el equipo.
    'webchat' => [
        // Conversaciones nuevas por red y sitio (0.84.0: 100; los operadores móviles y las oficinas comparten la dirección).
        // Pasado, quien confirma con un toque que es una persona sigue entrando, hasta `verified_per_network_per_day`.
        'new_per_network_per_day' => (int) env('IGR_WEBCHAT_NEW_PER_NETWORK_DAY', 100),
        'verified_per_network_per_day' => (int) env('IGR_WEBCHAT_VERIFIED_PER_NETWORK_DAY', 300),
        'new_per_site_per_hour' => (int) env('IGR_WEBCHAT_NEW_PER_SITE_HOUR', 60),
        'new_per_site_per_day' => (int) env('IGR_WEBCHAT_NEW_PER_SITE_DAY', 300),
        // Mensajes del visitante.
        'messages_per_network_per_minute' => 20,
        'messages_per_network_per_hour' => 300,
        'messages_per_network_per_day' => 1000,
        'messages_per_conversation_per_minute' => 12,
        'messages_per_conversation_per_hour' => 120,
        'messages_per_site_per_minute' => (int) env('IGR_WEBCHAT_MESSAGES_PER_SITE_MINUTE', 600),
        // La IA del chat de la web: respuestas por conversación y por sitio al día. Aparte del tope mensual del negocio,
        // así un robot no gasta la IA que atiende WhatsApp.
        'ai_turns_per_conversation_per_day' => (int) env('IGR_WEBCHAT_AI_PER_CONVERSATION_DAY', 40),
        'ai_turns_per_site_per_day' => (int) env('IGR_WEBCHAT_AI_PER_SITE_DAY', 500),
        // La conexión abierta del navegador (0.72.0, docs/diseno/chat-web.md §9): el hub Mercure de FrankenPHP en
        // growth-app. Apagada, el chat funciona por consultas.
        'live' => [
            'enabled' => (bool) env('IGR_WEBCHAT_LIVE', false),
            'url' => env('IGR_WEBCHAT_LIVE_URL', 'http://127.0.0.1:8080/.well-known/mercure'),
        ],
    ],

    // Comprobar quién es en el chat de la web, con un código (0.90.0, docs/diseno/conexiones-abiertas.md §6). Los topes cuentan
    // igual si ese correo es de un cliente o de nadie: así no se puede averiguar.
    'chat_check' => [
        'minutes' => 10,          // lo que sirve un código
        'attempts' => 5,          // intentos por código
        'resend_seconds' => 30,   // entre un código y el siguiente del mismo chat
        'per_chat_per_hour' => 3,
        'per_address_per_hour' => 3,
        'per_address_per_day' => 5,
        'per_network_per_hour' => (int) env('IGR_CHAT_CHECK_PER_NETWORK_HOUR', 20),
        'per_workspace_per_hour' => (int) env('IGR_CHAT_CHECK_PER_WORKSPACE_HOUR', 200),
        'tries_per_network_per_hour' => (int) env('IGR_CHAT_CHECK_TRIES_PER_NETWORK_HOUR', 60),
        'card_minutes' => 60,     // la tarjeta abierta sin usar
        'valid_hours' => 24,      // lo que vale en ese navegador
        'visit_gap_minutes' => 30, // una pausa más larga es otra visita: puede ser otra persona en el mismo computador
    ],

    // Formularios públicos (B6, B7, B10, B14): widgets, «avísame», reservas, cotizador, página de captura y chat.
    'forms' => [
        // Un mismo correo o teléfono por formulario: más que esto en un día es alguien usando el dato de otra persona.
        'per_destination_per_day' => 5,
        // Mensajes a un número o correo que dejó un formulario (WhatsApp, correo de confirmación): por destino al día.
        'messages_per_destination_per_day' => 3,
        // Cupones únicos de un widget por día y del sitio por minuto (cada uno escribe en la tienda).
        'coupons_per_widget_per_day' => (int) env('IGR_FORMS_COUPONS_PER_WIDGET_DAY', 300),
        'coupons_per_site_per_minute' => 30,
        // Pasado el tope (0.84.0) no se le dice que no a la persona: el cupón se crea después, a este ritmo, y le llega por el
        // canal que dejó. Por widget al día, para que un robot no llene la cola; y los mensajes que eso manda, por negocio a la hora.
        'coupons_late_per_widget_per_day' => (int) env('IGR_FORMS_COUPONS_LATE_PER_WIDGET_DAY', 1000),
        'coupons_late_per_site_per_minute' => 20,
        'coupon_messages_per_workspace_per_hour' => 120,
        // Cuántas veces puede preguntar el navegador si ya está su cupón, por red y minuto.
        'coupon_checks_per_network_per_minute' => 60,
        // Reservas: citas por venir de una misma persona (su teléfono o su correo; una mamá puede reservar para sus hijos)
        // y citas nuevas de una misma red al día en un negocio.
        'bookings_per_destination' => (int) env('IGR_BOOKINGS_PER_DESTINATION', 3),
        'bookings_per_network_per_day' => (int) env('IGR_BOOKINGS_PER_NETWORK_DAY', 10),
        // Horas que se pagan antes (0.79.0), contra quien quiera llenar la agenda sin pagar: horas apartadas a la vez desde una
        // red, y cuántas pueden vencer sin pago en 24 horas (de la red o de la persona) antes de pedir que escriban.
        'booking_holds_per_network' => (int) env('IGR_BOOKING_HOLDS_PER_NETWORK', 2),
        'booking_unpaid_per_day' => (int) env('IGR_BOOKING_UNPAID_PER_DAY', 3),
        // Paquetes de sesiones (0.83.0): compras empezadas desde una red al día en un negocio (cada una crea un enlace en su pasarela) y
        // cuántas puede dejar sin pagar una misma persona en 24 horas antes de pedir que escriba.
        'packages_per_network_per_day' => (int) env('IGR_PACKAGES_PER_NETWORK_DAY', 10),
        'packages_unpaid_per_day' => (int) env('IGR_PACKAGES_UNPAID_PER_DAY', 3),
        // «Pide tu enlace para agendar» (0.79.0): pedidos de una red al día y correos a una misma persona al día.
        'booking_links_per_network_per_day' => (int) env('IGR_BOOKING_LINKS_PER_NETWORK_DAY', 20),
        'booking_links_per_person_per_day' => 3,
        // Aviso al vendedor de un lead nuevo: por espacio de trabajo y hora.
        'seller_alerts_per_hour' => (int) env('IGR_FORMS_SELLER_ALERTS_PER_HOUR', 20),
        // Página de captura: envíos válidos de una misma red por página y hora (el tope de la página es de igr-capture).
        'landing_per_network_per_hour' => 60,
        // Confirmación del doble opt-in (GET y POST) por red y minuto (B22).
        'confirm_per_network_per_minute' => 30,
        // Un formulario de una página del hub enviado antes de esto (segundos) es de un robot.
        'min_seconds' => 2,
    ],

    // El enlace para aprobar una campaña (0.94.0): por red y por minuto. Cada página con correos pide además uno por versión.
    'approvals' => [
        'views_per_network_per_minute' => (int) env('IGR_APPROVALS_VIEWS_PER_NETWORK', 90),
        'answers_per_network_per_minute' => (int) env('IGR_APPROVALS_ANSWERS_PER_NETWORK', 20),
        'mails_per_network_per_minute' => (int) env('IGR_APPROVALS_MAILS_PER_NETWORK', 240),
    ],

    // Peticiones, quejas y reclamos (0.91.0, docs/diseno/casos-pqr-ayuda.md §4 y §5). Pasado un tope no se pierde lo escrito: la página dice
    // por dónde más escribir.
    'cases' => [
        // Casos nuevos de un formulario al día: de una red, de una misma persona (su correo o su teléfono) y del negocio.
        'per_network_per_day' => (int) env('IGR_CASES_PER_NETWORK_DAY', 20),
        'per_person_per_day' => (int) env('IGR_CASES_PER_PERSON_DAY', 5),
        'per_workspace_per_day' => (int) env('IGR_CASES_PER_WORKSPACE_DAY', 500),
        // Los que abre otro sistema por la API (0.94.0), que cuentan aparte: de una misma persona y del negocio.
        'api_per_person_per_day' => (int) env('IGR_CASES_API_PER_PERSON_DAY', 20),
        'api_per_workspace_per_day' => (int) env('IGR_CASES_API_PER_WORKSPACE_DAY', 1000),
        // Lo que se sube al día, se mande o no: archivos de una red y megas del negocio. Lo que no se manda se borra a las `uploads_hours`.
        'uploads_per_network_per_day' => (int) env('IGR_CASES_UPLOADS_PER_NETWORK_DAY', 80),
        'uploads_mb_per_workspace_per_day' => (int) env('IGR_CASES_UPLOADS_MB_PER_WORKSPACE_DAY', 3000),
        'uploads_hours' => 6,
        // Lo que se puede hacer en la página de un caso al día (agregar, reabrir, calificar).
        'actions_per_case_per_day' => 40,
        // «Perdí mi enlace»: pedidos de una red y enlaces de un mismo caso al día.
        'links_per_network_per_day' => (int) env('IGR_CASES_LINKS_PER_NETWORK_DAY', 20),
        'links_per_case_per_day' => 3,
        // Mensajes de WhatsApp con una clave que no es de ningún caso, por chat al día: pasado esto no se miran más.
        'claims_per_chat_per_day' => 10,
    ],
];
