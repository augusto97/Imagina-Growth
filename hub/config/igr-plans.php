<?php

/*
 * Planes de Imagina Growth (M21). Se sincronizan con la tabla `plans` con
 * `php artisan igr:plans:sync`. Se miden por pedidos al mes (`orders`), por contactos activos al mes (`contacts`) o por
 * lo que corresponda al negocio (`either`). Precios de referencia: los vigentes son los de Plataforma → Planes.
 *
 * Módulos (Entitlements, Pennant): onsite, loyalty, referrals, reviews, inbox, ai,
 * ai_agent, services, bookings, quotes, api, mcp, agency_reports, white_label.
 * Límites: emails (correos incluidos al mes; 0 = sin envío de correo por la cuenta de SES de la plataforma),
 * ai_budget_usd, users, api_requests_per_minute y ai_agents (0.23.0: agentes con una función además del principal; sin
 * la clave, sin tope más allá de `igr-ai.agents.max`). El volumen principal (pedidos o contactos) es `included`
 * (0 = sin tope de volumen).
 *
 * Analítica, segmentos, RFM y hallazgos no son módulos: los tiene todo plan.
 */
return [
    'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api', 'mcp', 'agency_reports', 'white_label'],

    // Lo que rige en una cuenta sin plan asignado (docs/auditoria-2026-11.md S3): el mínimo, nunca «todo».
    // `none` vuelve al comportamiento anterior (sin plan = todo permitido): solo para desarrollo y pruebas.
    'default_plan' => env('IGR_DEFAULT_PLAN', 'diagnostico'),
    // Plan con el que nacen las cuentas propias de quien administra la plataforma (superadmin): todo, sin topes.
    'platform_plan' => 'plataforma',

    // Descuento por pagar el año completo, en % (0 = no se ofrece). Se edita en Plataforma → Ajustes → Facturación.
    'annual_discount_pct' => (int) env('IGR_ANNUAL_DISCOUNT_PCT', 20),

    // Umbrales de aviso de uso y días de gracia: sin cortes bruscos (M21).
    'alert_thresholds' => [80, 100],
    'grace_days' => 7,

    // Facturas v1 (manuales): numeración IGR-AAAA-NNNN, vencimiento y enlace de pago.
    'invoices' => [
        'number_prefix' => env('IGR_INVOICE_PREFIX', 'IGR'),
        'due_days' => 15,
        // manual: el enlace es la URL fija de abajo (con {number} y {total}) o ninguno; fake: pruebas.
        'payment_link_provider' => env('IGR_PAYMENT_LINK_PROVIDER', 'manual'),
        'manual_payment_url' => env('IGR_PAYMENT_MANUAL_URL'),
        // Correo al que llegan los pedidos de cambio de plan (además de los superadmins).
        'platform_email' => env('IGR_PLATFORM_BILLING_EMAIL'),
    ],

    // Pasarelas con las que la plataforma cobra sus planes (0.74.0, modulos.md M21): suscripciones y pago de facturas.
    // Se configuran en Plataforma → Ajustes → Cobros; el .env es el respaldo.
    'gateways' => [
        'mercadopago' => [
            'access_token' => env('IGR_BILLING_MP_ACCESS_TOKEN'),
            // Clave secreta de los webhooks de la aplicación (opcional: sin ella el pago igual se vuelve a consultar).
            'webhook_secret' => env('IGR_BILLING_MP_WEBHOOK_SECRET'),
        ],
        'paypal' => [
            'mode' => env('IGR_BILLING_PAYPAL_MODE', 'live'), // live | sandbox
            'client_id' => env('IGR_BILLING_PAYPAL_CLIENT_ID'),
            'client_secret' => env('IGR_BILLING_PAYPAL_CLIENT_SECRET'),
            // Lo crea el botón «Activar los avisos»; sin él no se procesa ningún aviso (la revisión de cada hora sí).
            'webhook_id' => env('IGR_BILLING_PAYPAL_WEBHOOK_ID'),
        ],
    ],

    'subscriptions' => [
        // Días para pagar la factura de un cobro automático que falló, antes de quedar vencida.
        'failed_due_days' => 7,
        // Una suscripción que nadie autorizó deja de esperarse después de estos días.
        'pending_days' => 3,
        // Un pago que quedó en proceso (PSE, efectivo) se vuelve a consultar durante estos días.
        'payment_check_days' => 15,
        // Días de espera antes de avisar que una suscripción activa no trajo el cobro que le tocaba.
        'missing_days' => 5,
        // Cuántos días antes de cada cobro automático se avisa por correo (0.87.0). En México la ley pide cinco como mínimo.
        'notice_days' => 7,
    ],

    'plans' => [
        // No es un plan que se ofrezca: la plataforma no regala nada (0.98.0). Es lo que rige en una cuenta sin plan, para que
        // quien no ha pagado o dejó de pagar siga entrando a ver sus datos: sin bandeja, con IA mínima y sin correo.
        'diagnostico' => [
            'name' => 'Sin plan', 'public' => false, 'metric' => 'orders', 'included' => 0,
            'modules' => ['ai'],
            'limits' => ['emails' => 0, 'ai_budget_usd' => 1, 'users' => 2, 'ai_agents' => 0],
            'price_usd' => 0, 'price_cop' => 0,
        ],
        // Uso interno de la plataforma (cuentas del superadmin): todos los módulos y sin topes. No se ofrece.
        'plataforma' => [
            'name' => 'Plataforma (uso interno)', 'metric' => 'orders', 'included' => 0,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api', 'mcp', 'agency_reports', 'white_label'],
            'limits' => [],
            'price_usd' => 0, 'public' => false,
        ],
        // Los planes de la 0.72.0 (estrategia.md §6): uno solo para tiendas y servicios, del más barato al más caro. Cada
        // plan trae todo lo del anterior. `metric = either`: una tienda conectada se mide por pedidos (`included`) y los
        // demás negocios por contactos activos (`included_contacts`).
        // Entrada: atender por WhatsApp (y los demás canales) con el equipo y el agente con IA.
        'inicio' => [
            'name' => 'Inicio', 'metric' => 'contacts', 'included' => 500,
            'modules' => ['inbox', 'ai', 'ai_agent'],
            'limits' => ['emails' => 0, 'ai_budget_usd' => 8, 'users' => 3, 'api_requests_per_minute' => 60, 'ai_agents' => 0],
            'price_usd' => 43, 'price_cop' => 149000,
        ],
        // Con el embudo de leads y la agenda (0.26.1). Sin correo por la plataforma, fidelización ni herramientas en el
        // sitio: eso llega con Crecimiento. Llega a las instalaciones existentes con `2026_12_21_400100`.
        'conversaciones' => [
            'name' => 'Conversaciones', 'metric' => 'contacts', 'included' => 1000,
            'modules' => ['inbox', 'ai', 'ai_agent', 'services', 'bookings'],
            'limits' => ['emails' => 0, 'ai_budget_usd' => 15, 'users' => 5, 'api_requests_per_minute' => 60, 'ai_agents' => 0],
            'price_usd' => 59, 'price_cop' => 239000,
        ],
        'crecimiento' => [
            'name' => 'Crecimiento', 'metric' => 'either', 'included' => 1500, 'included_contacts' => 5000,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api'],
            'limits' => ['emails' => 25000, 'ai_budget_usd' => 25, 'users' => 10, 'api_requests_per_minute' => 120, 'ai_agents' => 2],
            'price_usd' => 145, 'price_cop' => 499000,
        ],
        'pro' => [
            'name' => 'Pro', 'metric' => 'either', 'included' => 6000, 'included_contacts' => 20000,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api', 'mcp'],
            'limits' => ['emails' => 100000, 'ai_budget_usd' => 80, 'users' => 25, 'api_requests_per_minute' => 300, 'ai_agents' => 5],
            'price_usd' => 287, 'price_cop' => 990000,
        ],
        // Agencias: un precio con 3 clientes (`clients_included`) además del negocio de la agencia, y uno menor por cada
        // cliente más. El volumen y los topes
        // son de cada cliente. La IA no va en el precio (`ai_by_consumption`): se factura lo que gastó cada cliente con la
        // clave de la plataforma el mes anterior; con la clave propia del cliente no se factura nada. `ai_budget_usd` es
        // el tope de cada cliente, para que un mes no se dispare.
        'agencias' => [
            'name' => 'Agencia', 'metric' => 'either', 'included' => 1500, 'included_contacts' => 5000,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api', 'mcp', 'agency_reports', 'white_label'],
            'limits' => ['emails' => 25000, 'ai_budget_usd' => 25, 'users' => 10, 'api_requests_per_minute' => 120, 'ai_agents' => 2],
            'price_usd' => 112, 'price_cop' => 390000,
            'clients_included' => 3, 'extra_client_usd' => 29, 'extra_client_cop' => 99000, 'ai_by_consumption' => true,
        ],

        // Planes anteriores (hasta la 0.71): archivados. No se ofrecen ni se asignan, pero las cuentas que ya los tienen
        // siguen con su precio y sus módulos.
        'tienda_inicio' => [
            'name' => 'Tienda · Inicio', 'metric' => 'orders', 'included' => 300,
            'modules' => ['onsite', 'reviews', 'ai'],
            'limits' => ['emails' => 5000, 'ai_budget_usd' => 5, 'users' => 3, 'api_requests_per_minute' => 60, 'ai_agents' => 0],
            'price_usd' => 49, 'price_cop' => 199000, 'archived' => true,
        ],
        'tienda_crece' => [
            'name' => 'Tienda · Crece', 'metric' => 'orders', 'included' => 1500,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'api'],
            'limits' => ['emails' => 25000, 'ai_budget_usd' => 25, 'users' => 10, 'api_requests_per_minute' => 120, 'ai_agents' => 2],
            'price_usd' => 149, 'price_cop' => 599000, 'archived' => true,
        ],
        'tienda_pro' => [
            'name' => 'Tienda · Pro', 'metric' => 'orders', 'included' => 6000,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api', 'mcp'],
            'limits' => ['emails' => 100000, 'ai_budget_usd' => 80, 'users' => 25, 'api_requests_per_minute' => 300, 'ai_agents' => 5],
            'price_usd' => 349, 'price_cop' => 1399000, 'archived' => true,
        ],
        'servicios_inicio' => [
            'name' => 'Servicios · Inicio', 'metric' => 'contacts', 'included' => 1000,
            'modules' => ['onsite', 'reviews', 'services', 'bookings', 'quotes', 'ai'],
            'limits' => ['emails' => 5000, 'ai_budget_usd' => 5, 'users' => 3, 'api_requests_per_minute' => 60, 'ai_agents' => 0],
            'price_usd' => 39, 'price_cop' => 159000, 'archived' => true,
        ],
        'servicios_pro' => [
            'name' => 'Servicios · Pro', 'metric' => 'contacts', 'included' => 5000,
            'modules' => ['onsite', 'reviews', 'services', 'bookings', 'quotes', 'inbox', 'ai', 'ai_agent', 'api', 'mcp'],
            'limits' => ['emails' => 25000, 'ai_budget_usd' => 25, 'users' => 10, 'api_requests_per_minute' => 120, 'ai_agents' => 3],
            'price_usd' => 129, 'price_cop' => 519000, 'archived' => true,
        ],
        'agencia' => [
            'name' => 'Agencia', 'metric' => 'orders', 'included' => 6000,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api', 'mcp', 'agency_reports', 'white_label'],
            'limits' => ['emails' => 100000, 'ai_budget_usd' => 80, 'users' => 50, 'api_requests_per_minute' => 300, 'ai_agents' => 10],
            'price_usd' => 299, 'price_cop' => 1199000, 'public' => false, 'archived' => true,
        ],
    ],

    // Paquetes adicionales que se facturan a mano (v1).
    'packs' => [
        'orders_500' => ['name' => '500 pedidos adicionales', 'price_usd' => 25],
        'contacts_1000' => ['name' => '1.000 contactos activos adicionales', 'price_usd' => 20],
        'emails_10000' => ['name' => '10.000 correos adicionales', 'price_usd' => 10],
    ],
];
