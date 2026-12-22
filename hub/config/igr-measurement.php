<?php

/*
 * Medición: conversiones desde el servidor y gasto en anuncios (modulos.md M06,
 * hub/CLAUDE.md §11). Las versiones de API se cambian aquí sin desplegar código.
 */
return [

    // Reintentos de una entrega (segundos) y tope: las plataformas descartan conversiones viejas.
    'retry_delays' => [60, 300, 1800, 7200],
    'give_up_after_hours' => 24,

    // Catálogo de Imagina Growth → evento estándar de cada plataforma.
    // page.viewed solo se envía si el destino lo activa.
    'events' => [
        'page.viewed' => ['meta' => 'PageView', 'google' => 'page_view', 'tiktok' => 'Pageview', 'default' => false],
        // LinkedIn (0.66.0): la clave de la regla de conversión del destino (`conversion_rule_{clave}`); sin regla elegida
        // ese evento no va a LinkedIn. El tipo de cada regla está en LinkedInConversionRules::TYPES.
        'product.viewed' => ['meta' => 'ViewContent', 'google' => 'view_item', 'tiktok' => 'ViewContent', 'linkedin' => 'view_content', 'default' => true],
        'cart.item_added' => ['meta' => 'AddToCart', 'google' => 'add_to_cart', 'tiktok' => 'AddToCart', 'linkedin' => 'add_to_cart', 'default' => true],
        'checkout.started' => ['meta' => 'InitiateCheckout', 'google' => 'begin_checkout', 'tiktok' => 'InitiateCheckout', 'linkedin' => 'start_checkout', 'default' => true],
        'order.paid' => ['meta' => 'Purchase', 'google' => 'purchase', 'tiktok' => 'CompletePayment', 'linkedin' => 'purchase', 'default' => true],
        'form.submitted' => ['meta' => 'Lead', 'google' => 'generate_lead', 'tiktok' => 'SubmitForm', 'linkedin' => 'lead', 'default' => true],
        'customer.registered' => ['meta' => 'CompleteRegistration', 'google' => 'sign_up', 'tiktok' => 'CompleteRegistration', 'linkedin' => 'sign_up', 'default' => true],
        // Clics que valen (rediseño v2 §11.3): tocar WhatsApp, llamar o escribir un correo en el sitio. Apagado por
        // defecto: cada espacio de trabajo lo enciende en su destino. Solo esos tipos de clic (`kinds`), no descargas ni
        // `data-igr-cta`. Meta y TikTok tienen el evento estándar `Contact`; en GA4 es un evento propio y en Google Ads
        // va a la acción de conversión `conversion_action_contact` del destino (Data Manager). [verificar] nombres.
        'cta.clicked' => ['meta' => 'Contact', 'google' => 'contact', 'tiktok' => 'Contact', 'linkedin' => 'contact', 'default' => false, 'kinds' => ['whatsapp', 'phone', 'email']],
        // Conversión offline de un lead ganado (M18): la envía SendLeadConversion, no el
        // ConversionRouter (es un evento del hub). Meta con action_source system_generated y
        // Google Ads por Data Manager (acción «lead ganado», eventSource OTHER). [verificar] nombres.
        // En LinkedIn, a la regla `lead_won` con el li_fat_id o la respuesta del formulario de LinkedIn.
        'lead.won' => ['meta' => 'Purchase', 'google' => 'close_convert_lead', 'linkedin' => 'lead_won', 'default' => true, 'offline' => true, 'meta_action_source' => 'system_generated', 'google_event_source' => 'OTHER'],
        // Lead calificado (0.46.0): la envía SendQualifiedLead cuando el lead entra a la etapa calificada del embudo. A
        // Meta (`QualifiedLead`), por el chat del anuncio de clic a WhatsApp (business_messaging), por el formulario de un
        // anuncio (integración de leads de un CRM) o por el fbclid. [verificar] nombres y requisitos con Meta. Desde la
        // 0.80.0 también a Google Ads y a LinkedIn, igual que el lead ganado y solo con su acción o su regla elegida.
        'lead.qualified' => ['meta' => 'QualifiedLead', 'google' => 'qualify_lead', 'linkedin' => 'lead_qualified', 'default' => true, 'offline' => true, 'meta_action_source' => 'system_generated', 'google_event_source' => 'OTHER'],
    ],

    // Conversions API for Business Messaging solo acepta estos nombres [verificar con la lista vigente de Meta].
    'meta_business_messaging_events' => ['Purchase', 'LeadSubmitted', 'InitiateCheckout', 'AddToCart', 'ViewContent', 'QualifiedLead'],

    'meta' => [
        'graph_url' => env('IGR_META_GRAPH_URL', 'https://graph.facebook.com'),
        // Graph y Marketing API v27.0 (4 nov 2026): la v24.0 de la Marketing API venció el 6 oct 2026.
        // https://developers.facebook.com/docs/graph-api/changelog
        'graph_version' => env('IGR_META_GRAPH_VERSION', 'v27.0'),
    ],

    'google' => [
        'ga4_url' => 'https://www.google-analytics.com/mp/collect',
        'ga4_debug_url' => 'https://www.google-analytics.com/debug/mp/collect',
        // Se cambian solo en pruebas de punta a punta (simuladores locales).
        'data_manager_url' => env('IGR_GOOGLE_DATA_MANAGER_EVENTS_URL', 'https://datamanager.googleapis.com/v1/events:ingest'),
        'oauth_token_url' => env('IGR_GOOGLE_OAUTH_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
        'ads_url' => 'https://googleads.googleapis.com',
        // Google Ads API v26 (14 oct 2026, vence en nov 2027); la v21 ya no existe.
        // https://developers.google.com/google-ads/api/docs/sunset-dates
        'ads_version' => env('IGR_GOOGLE_ADS_VERSION', 'v26'),
        // Desde el 9 sep 2026 Google ya no exige el developer token (el nivel de acceso va en el proyecto de
        // Google Cloud): si se manda, se ignora. https://developers.google.com/google-ads/api/docs/api-policy/developer-token
        'ads_developer_token' => env('IGR_GOOGLE_ADS_DEVELOPER_TOKEN'),
    ],

    'tiktok' => [
        'events_url' => 'https://business-api.tiktok.com/open_api/v1.3/event/track/',
        'report_url' => 'https://business-api.tiktok.com/open_api/v1.3/report/integrated/get/',
    ],
];
