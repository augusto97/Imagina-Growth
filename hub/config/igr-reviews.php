<?php

/*
 * Reseñas, NPS y prueba social (modulos.md M15).
 */
return [
    // Origen de las páginas públicas (/r/{token}, /r/nps/{token}) y de los medios (/r/m/{key}).
    'public_url' => env('IGR_REVIEWS_URL', env('APP_URL')),

    // Disco privado de las fotos y videos (nunca uno público: se sirven por /r/m/ solo si la reseña está publicada).
    'disk' => env('IGR_REVIEWS_DISK', 'local'),

    'uploads' => [
        'max_files' => 5,
        'max_videos' => 1,
        'image_max_kb' => 10240,          // antes de reducirla
        'video_max_kb' => 20480,          // el post_max_size de producción es 21 MB
        'image_mimes' => ['image/jpeg', 'image/png', 'image/webp'],
        'video_mimes' => ['video/mp4', 'video/quicktime'],
        // Protección contra imágenes «bomba» (0.67.0, B15): GD usa unos 4 bytes por píxel al decodificar, así que una foto
        // de 50 MP pedía 200 MB. 25 MP deja pasar las de 24 MP de los iPhone recientes; las de 48 MP o más se rechazan.
        'max_pixels' => (int) env('IGR_REVIEWS_MAX_PIXELS', 25_000_000),
        // Píxeles de todas las fotos de un envío juntas, revisados antes de decodificar la primera.
        'max_total_pixels' => (int) env('IGR_REVIEWS_MAX_TOTAL_PIXELS', 60_000_000),
        // Fotos que se decodifican a la vez en cada servidor; las demás esperan unos segundos o piden reintentar.
        'decode_slots' => (int) env('IGR_REVIEWS_DECODE_SLOTS', 3),
        'decode_wait_seconds' => 5,
        'image_max_side' => 1600,
        'thumb_side' => 400,
        'jpeg_quality' => 82,
    ],

    // Envíos de solicitudes y encuestas por corrida del scheduler.
    'send_batch' => 500,

    // Una solicitud que no se pudo enviar en estos días vence.
    'request_expire_days' => 30,
];
