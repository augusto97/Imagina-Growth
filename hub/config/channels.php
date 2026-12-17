<?php

/*
 * Listas de la agrupación de canales (docs/inteligencia.md §2).
 * En la Fase 1 se podrán sobrescribir desde el panel de plataforma (caché).
 */
return [
    'paid_mediums' => ['cpc', 'paid', 'ads', 'paid_social', 'paidsocial', 'ppc', 'cpm', 'display', 'paid-social'],
    'other_paid_mediums' => ['cpc', 'ppc', 'paid', 'display', 'cpm'],
    'meta_sources' => ['facebook', 'instagram', 'meta', 'fb', 'ig'],
    // 0.66.0: anuncios de LinkedIn (con `li_fat_id` o con esta fuente y un medio pagado).
    'linkedin_sources' => ['linkedin', 'linkedin.com', 'lnkd', 'li'],
    'webmail' => ['mail.google.com', 'outlook.live.com', 'outlook.office.com', 'mail.yahoo.com', 'mail.zoho.com'],
    'whatsapp' => ['l.wl.co', 'wa.me', 'whatsapp.com', 'web.whatsapp.com', 'api.whatsapp.com'],
    'ai_sources' => ['chatgpt', 'chatgpt.com', 'openai', 'perplexity', 'claude', 'claude.ai', 'gemini', 'copilot', 'meta.ai'],
    'ai_assistants' => ['chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'claude.ai', 'gemini.google.com', 'copilot.microsoft.com', 'meta.ai'],
    'search_engines' => ['google', 'bing', 'duckduckgo', 'yahoo', 'ecosia', 'search.brave'],
    'social' => ['facebook.com', 'l.facebook.com', 'lm.facebook.com', 'm.facebook.com', 'instagram.com', 'l.instagram.com', 't.co', 'x.com', 'twitter.com', 'tiktok.com', 'linkedin.com', 'lnkd.in', 'pinterest.com', 'youtube.com', 'm.youtube.com'],
    'social_sources' => ['facebook', 'instagram', 'tiktok', 'linkedin', 'pinterest', 'youtube', 'twitter', 'x'],
];
