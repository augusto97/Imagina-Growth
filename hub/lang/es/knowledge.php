<?php

/*
 * Base de conocimiento del agente (M11 «Lo que sabe»): por qué no se pudo leer una fuente, en palabras
 * (`KnowledgeFailure::REASONS`).
 */

return [
    'errors' => [
        'empty' => 'No encontramos texto en esta fuente. Revisa que tenga contenido escrito (no solo imágenes).',
        'unsupported_type' => 'Este tipo de archivo no se puede leer. Sube un PDF, un Word (.docx) o un texto (.txt o .md).',
        'too_large' => 'La fuente es demasiado grande. Pártela en partes más pequeñas.',
        'file_missing' => 'No encontramos el archivo guardado. Vuelve a subirlo.',
        'pdf_no_text' => 'El PDF no tiene texto que se pueda leer (parece una imagen escaneada). Súbelo como Word o pega el texto.',
        'pdf_protected' => 'El PDF está protegido con contraseña. Guárdalo sin contraseña y vuelve a subirlo.',
        'unreadable' => 'No pudimos leer esta fuente. Ábrela, guárdala de nuevo y vuelve a intentarlo.',
        'invalid_url' => 'La dirección no es válida. Copia la URL completa, con https://.',
        'unsafe_url' => 'Esa dirección no es una página pública de internet.',
        'http_error' => 'La página no respondió bien (puede que ya no exista o pida iniciar sesión).',
        'not_html' => 'Esa dirección no es una página web. Si es un PDF, súbelo como archivo.',
        'timeout' => 'La página tardó demasiado en responder. Intenta de nuevo en un rato.',
        'shrunk' => 'La página vino casi vacía (¿estaba en mantenimiento?). El agente sigue con lo que leyó antes. Si el cambio es correcto, toca «Volver a leer».',
        'word_limit' => 'Con esta fuente pasarías el tope de palabras de tu plan. Borra fuentes que no uses o mejora tu plan.',
    ],
];
