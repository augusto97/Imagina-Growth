<?php

/*
 * Planes de Imagina Growth (M21). Se sincronizan con la tabla `plans` con
 * `php artisan igr:plans:sync`. Tiendas: por pedidos al mes; servicios: por
 * contactos activos al mes. Precios de referencia [verificar con el equipo comercial].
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

    // Plan de una cuenta sin plan asignado (docs/auditoria-2026-11.md S3): el mínimo gratuito, nunca «todo».
    // `none` vuelve al comportamiento anterior (sin plan = todo permitido): solo para desarrollo y pruebas.
    'default_plan' => env('IGR_DEFAULT_PLAN', 'diagnostico'),
    // Plan con el que nacen las cuentas propias de quien administra la plataforma (superadmin): todo, sin topes.
    'platform_plan' => 'plataforma',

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

    'plans' => [
        // Gratis: analítica, segmentos, RFM y hallazgos, con IA mínima y sin envío de correo por la plataforma
        // (el cliente puede conectar su propio SMTP). Es el plan de toda cuenta sin plan asignado.
        'diagnostico' => [
            'name' => 'Diagnóstico', 'metric' => 'orders', 'included' => 0,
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
        // Plan de entrada (estrategia.md §6, 0.26.1): atender y vender por WhatsApp con IA. WhatsApp (los canales no son
        // módulos), bandeja con el equipo, agente con IA, clientes (personas; leads con `services`; agenda con
        // `bookings`) y el resumen de lo que vendió (Inicio y Resultados, de todo plan). Sin correo por la plataforma,
        // fidelización ni herramientas en el sitio: eso llega con los planes de crecimiento. Se mide por contactos activos
        // al mes, la medida de un negocio que vende conversando (tienda o servicios). Llega a las instalaciones
        // existentes con la migración `2026_12_21_400100_add_conversaciones_plan` (sin pisar un plan editado).
        'conversaciones' => [
            'name' => 'Conversaciones', 'metric' => 'contacts', 'included' => 1000,
            'modules' => ['inbox', 'ai', 'ai_agent', 'services', 'bookings'],
            'limits' => ['emails' => 0, 'ai_budget_usd' => 15, 'users' => 5, 'api_requests_per_minute' => 60, 'ai_agents' => 0],
            'price_usd' => 59, 'price_cop' => 239000,
        ],
        'tienda_inicio' => [
            'name' => 'Tienda · Inicio', 'metric' => 'orders', 'included' => 300,
            'modules' => ['onsite', 'reviews', 'ai'],
            'limits' => ['emails' => 5000, 'ai_budget_usd' => 5, 'users' => 3, 'api_requests_per_minute' => 60, 'ai_agents' => 0],
            'price_usd' => 49, 'price_cop' => 199000,
        ],
        'tienda_crece' => [
            'name' => 'Tienda · Crece', 'metric' => 'orders', 'included' => 1500,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'api'],
            'limits' => ['emails' => 25000, 'ai_budget_usd' => 25, 'users' => 10, 'api_requests_per_minute' => 120, 'ai_agents' => 2],
            'price_usd' => 149, 'price_cop' => 599000,
        ],
        'tienda_pro' => [
            'name' => 'Tienda · Pro', 'metric' => 'orders', 'included' => 6000,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api', 'mcp'],
            'limits' => ['emails' => 100000, 'ai_budget_usd' => 80, 'users' => 25, 'api_requests_per_minute' => 300, 'ai_agents' => 5],
            'price_usd' => 349, 'price_cop' => 1399000,
        ],
        'servicios_inicio' => [
            'name' => 'Servicios · Inicio', 'metric' => 'contacts', 'included' => 1000,
            'modules' => ['onsite', 'reviews', 'services', 'bookings', 'quotes', 'ai'],
            'limits' => ['emails' => 5000, 'ai_budget_usd' => 5, 'users' => 3, 'api_requests_per_minute' => 60, 'ai_agents' => 0],
            'price_usd' => 39, 'price_cop' => 159000,
        ],
        'servicios_pro' => [
            'name' => 'Servicios · Pro', 'metric' => 'contacts', 'included' => 5000,
            'modules' => ['onsite', 'reviews', 'services', 'bookings', 'quotes', 'inbox', 'ai', 'ai_agent', 'api', 'mcp'],
            'limits' => ['emails' => 25000, 'ai_budget_usd' => 25, 'users' => 10, 'api_requests_per_minute' => 120, 'ai_agents' => 3],
            'price_usd' => 129, 'price_cop' => 519000,
        ],
        'agencia' => [
            'name' => 'Agencia', 'metric' => 'orders', 'included' => 6000,
            'modules' => ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api', 'mcp', 'agency_reports', 'white_label'],
            'limits' => ['emails' => 100000, 'ai_budget_usd' => 80, 'users' => 50, 'api_requests_per_minute' => 300, 'ai_agents' => 10],
            'price_usd' => 299, 'price_cop' => 1199000, 'public' => false,
        ],
    ],

    // Paquetes adicionales que se facturan a mano (v1).
    'packs' => [
        'orders_500' => ['name' => '500 pedidos adicionales', 'price_usd' => 25],
        'contacts_1000' => ['name' => '1.000 contactos activos adicionales', 'price_usd' => 20],
        'emails_10000' => ['name' => '10.000 correos adicionales', 'price_usd' => 10],
    ],
];
