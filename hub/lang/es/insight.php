<?php

/* Textos de los hallazgos (App\Domain\Intelligence\Insights). */
return [
    'metric' => [
        'cart' => 'del carrito',
        'checkout' => 'del checkout',
        'payment' => 'del pago',
    ],
    // Los valores de los datos del detalle (`InsightFacts`).
    'step' => [
        'cart' => 'carrito',
        'checkout' => 'checkout',
        'payment' => 'pago',
    ],
    'dimension' => [
        'all' => 'todo el sitio',
        'device' => 'dispositivo',
        'browser' => 'navegador',
        'payment' => 'forma de pago',
    ],
    'flow' => [
        'missing' => 'no la tienes',
        'draft' => 'en borrador',
        'paused' => 'en pausa',
        'active' => 'activa',
    ],
    'stock' => [
        'instock' => 'disponible',
        'outofstock' => 'agotado',
        'onbackorder' => 'se puede reservar',
    ],
    'site_change' => [
        'plugin_activated' => 'se activó un plugin',
        'plugin_deactivated' => 'se desactivó un plugin',
        'plugin_updated' => 'se actualizó un plugin',
        'theme_switched' => 'cambió el tema',
        'theme_updated' => 'se actualizó el tema',
        'wp_updated' => 'se actualizó WordPress',
        'wc_updated' => 'se actualizó WooCommerce',
    ],
    'device' => [
        'mobile' => 'celular',
        'desktop' => 'computador',
        'tablet' => 'tableta',
    ],
    'channel' => [
        'organic_search' => 'búsqueda orgánica',
        'paid_google' => 'Google Ads',
        'paid_meta' => 'Meta Ads',
        'paid_tiktok' => 'TikTok Ads',
        'paid_linkedin' => 'LinkedIn Ads',
        'paid_other' => 'otros anuncios',
        'organic_social' => 'redes sociales',
        'ai_assistants' => 'asistentes de IA',
        'referral' => 'sitios que te enlazan',
        'email' => 'correo',
        'whatsapp' => 'WhatsApp',
        'sms' => 'SMS',
        'igr_email' => 'tu correo',
        'igr_whatsapp' => 'tu WhatsApp',
        'igr_sms' => 'tu SMS',
        'affiliates' => 'afiliados',
        'ctwa' => 'anuncios a WhatsApp',
        'direct' => 'tráfico directo',
    ],
    'quality' => [
        'YELLOW' => 'amarillo (media)',
        'MEDIUM' => 'media',
        'RED' => 'rojo (baja)',
        'LOW' => 'baja',
        'FLAGGED' => 'marcado por Meta',
    ],
    'platform' => [
        'meta' => 'Meta',
        'google' => 'Google',
        'tiktok' => 'TikTok',
        'linkedin' => 'LinkedIn',
        'ga4' => 'Google Analytics',
    ],
];
