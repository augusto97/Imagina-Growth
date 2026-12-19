<?php

/*
 * Audiencias hacia anuncios (modulos.md M06, Fase 3): segmento → Meta Custom
 * Audiences, Google Customer Match (Data Manager API) y TikTok, cada 12 h.
 * Las credenciales son las del destino de Medición (ad_destinations).
 */
return [
    'google' => [
        'data_manager_url' => env('IGR_GOOGLE_DATA_MANAGER_URL', 'https://datamanager.googleapis.com/v1'), // [verificar]
    ],
    'tiktok' => [
        'api_url' => env('IGR_TIKTOK_API_URL', 'https://business-api.tiktok.com/open_api/v1.3'),
        // API de archivos de clientes (0.69.7): TikTok no crea ni cambia una audiencia de menos de 1.000 personas.
        'min_members' => 1000,
    ],
    // Miembros por petición [verificar los límites vigentes de Meta y Google]. TikTok: personas por archivo (dos hashes
    // de 64 caracteres por fila, ~6,5 MB con 50.000; el tope es 250 MB) para gastar pocos de sus 24 cambios al día.
    'batch_size' => ['meta' => 10000, 'google' => 10000, 'tiktok' => 50000],
    // Google Customer Match saca a cada persona a los 540 días (el máximo de `membershipLifeSpan`): quien sigue en el
    // grupo se vuelve a subir cuando su última subida tiene más de estos días (0.69.8).
    'refresh_days' => ['google' => 180],
    // Una audiencia por debajo de este tamaño casi no sirve: las plataformas piden ~100 personas que coincidan.
    'min_recommended_size' => 100,
];
